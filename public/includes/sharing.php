<?php
// Sanctum Docs - public share tokens. One token per document (documents.share_token / share_expires_at).
// A document is shared while the token is set, it is not trashed and the expiry is unset or in the future.
// Comments are never part of a share payload.
//
// The second half of this file is the public read-only page (/share.php, VISUAL-SPEC §11.2). It is built as a
// pure request -> response function (docsShareHandleRequest) so every branch is unit-testable; share.php only
// emits the result.

require_once __DIR__ . '/documents.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/attachments.php';
require_once __DIR__ . '/markdown_render.php';
require_once __DIR__ . '/rate_limit.php';

function docsShareUrl(string $token): string
{
    return '/share.php?token=' . $token;
}

/** ISO-8601 timestamp to canonical UTC (Y-m-d\TH:i:s\Z). */
function docsNormalizeUtc(mixed $value, string $field): string
{
    if (!is_string($value) || trim($value) === '') {
        throw new DocsValidationException("$field must be an ISO-8601 timestamp.", 'validation.invalid_' . $field);
    }
    try {
        $dt = new DateTimeImmutable(trim($value), new DateTimeZone('UTC'));
    } catch (Throwable) {
        throw new DocsValidationException("$field must be an ISO-8601 timestamp.", 'validation.invalid_' . $field);
    }
    return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
}

/** @return array<string,mixed> */
function docsShareShape(array $r): array
{
    return [
        'document_id' => (int)$r['id'],
        'title' => $r['title'],
        'share_token' => $r['share_token'],
        'share_url' => docsShareUrl((string)$r['share_token']),
        'share_expires_at' => $r['share_expires_at'],
    ];
}

/** Humans with folder write; agents need allow_public_share (folder beats global) and a level above read_only. */
function docsCanShare(array $actor, int $folderId, ?PDO $db = null): bool
{
    if (($actor['account_type'] ?? 'human') !== 'agent') {
        return true;
    }
    $uid = (int)$actor['id'];
    return docsResolveAgentPolicyLevel($uid, $folderId, $db) !== 'read_only'
        && docsResolveAgentAllowPublicShare($uid, $folderId, $db);
}

/** Document row for share changes: 404 unknown, 409 trashed (when $rejectTrashed), 403 share denied. */
function docsRequireShareableDocument(PDO $db, array $actor, int $documentId, bool $rejectTrashed): array
{
    $row = docsFetchDocumentRow($documentId, $db);
    if ($row === null) {
        throw new DocsNotFoundException('Document not found.', 'document.not_found');
    }
    if ($rejectTrashed && $row['trashed_at'] !== null) {
        throw new DocsConflictException('Trashed documents cannot be shared.', 'document.trashed');
    }
    if (!docsCanShare($actor, (int)$row['folder_id'], $db)) {
        throw new DocsForbiddenException('Your agent policy does not allow public sharing.', 'policy.share_denied');
    }
    return $row;
}

/**
 * Enable or rotate the share link. Opts: expires_at (ISO-8601) | expires_in_hours (1..8760); none = never.
 *
 * @return array<string,mixed>
 */
function docsEnableShare(PDO $db, array $actor, int $documentId, array $opts = []): array
{
    $row = docsRequireShareableDocument($db, $actor, $documentId, true);
    $expires = null;
    if (isset($opts['expires_at']) && $opts['expires_at'] !== '') {
        $expires = docsNormalizeUtc($opts['expires_at'], 'expires_at');
    } elseif (isset($opts['expires_in_hours']) && $opts['expires_in_hours'] !== '') {
        $h = $opts['expires_in_hours'];
        if (!is_numeric($h) || (int)$h != $h || (int)$h < 1 || (int)$h > 8760) {
            throw new DocsValidationException('expires_in_hours must be an integer between 1 and 8760.', 'validation.invalid_expires_in_hours');
        }
        $expires = docsUtcPlus((int)$h * 3600);
    }
    if ($expires !== null && $expires <= docsUtcNow()) {
        throw new DocsValidationException('Expiry must be in the future.', 'validation.invalid_expires_at');
    }
    $token = bin2hex(random_bytes(16));
    $db->prepare('UPDATE documents SET share_token = :tok, share_expires_at = :exp WHERE id = :id')
        ->execute([':tok' => $token, ':exp' => $expires, ':id' => $documentId]);
    docsAuditLog((int)$actor['id'], 'document.share_enable', 'document', $documentId, [
        'expires_at' => $expires, 'token_prefix' => substr($token, 0, 6), 'rotated' => $row['share_token'] !== null,
    ], null, $db);
    return docsShareShape(['share_token' => $token, 'share_expires_at' => $expires] + $row);
}

/** @return array{document_id:int,revoked:bool} */
function docsRevokeShare(PDO $db, array $actor, int $documentId): array
{
    $row = docsRequireShareableDocument($db, $actor, $documentId, false);
    $db->prepare('UPDATE documents SET share_token = NULL, share_expires_at = NULL WHERE id = :id')->execute([':id' => $documentId]);
    docsAuditLog((int)$actor['id'], 'document.share_revoke', 'document', $documentId, ['was_shared' => $row['share_token'] !== null], null, $db);
    return ['document_id' => $documentId, 'revoked' => $row['share_token'] !== null];
}

/** Active shares (token set, not trashed, expiry unset or future). @return list<array<string,mixed>> */
function docsListShares(PDO $db): array
{
    $stmt = $db->prepare(
        'SELECT id, title, folder_id, share_token, share_expires_at FROM documents
         WHERE share_token IS NOT NULL AND trashed_at IS NULL
           AND (share_expires_at IS NULL OR share_expires_at > :now)
         ORDER BY updated_at DESC, id DESC'
    );
    $stmt->execute([':now' => docsUtcNow()]);
    return array_map(static fn(array $r): array => docsShareShape($r) + ['folder_id' => (int)$r['folder_id']], $stmt->fetchAll(PDO::FETCH_ASSOC));
}

// =============================================================================================
// Public share page (/share.php) — VISUAL-SPEC §11.2
// =============================================================================================

const DOCS_SHARE_DEFAULT_ACCENT = '#0047ff';
const DOCS_SHARE_UNAVAILABLE = "This link isn't available. It may have expired or been turned off.";
const DOCS_SHARE_HTML_RATE = 120;   // per IP per minute (page + &format=md)
const DOCS_SHARE_ASSET_RATE = 300;  // per IP per minute (&asset=)
const DOCS_SHARE_RATE_WINDOW = 60;
const DOCS_SHARE_ASSET_VERSION = '1';
const DOCS_SHARE_VENDOR = [
    'bootstrap_css' => '/assets/vendor/bootstrap/5.3.3/bootstrap.min.css',
    'katex_css' => '/assets/vendor/katex/0.19.1/katex.min.css',
    'katex_js' => '/assets/vendor/katex/0.19.1/katex.min.js',
    'mermaid_js' => '/assets/vendor/mermaid/13.0.0/mermaid.min.js',
];

/** Share tokens are opaque URL-safe strings (docsEnableShare mints 32 hex chars). */
function docsShareTokenLooksValid(string $token): bool
{
    return preg_match('/^[A-Za-z0-9_-]{16,128}$/', $token) === 1;
}

/**
 * Live share for $token: the document row when the token matches, the document is not trashed and the expiry
 * is unset or in the future; null otherwise (unknown, malformed, turned off, expired and trashed all look alike).
 *
 * @return array<string,mixed>|null raw documents row
 */
function docsResolveShareToken(PDO $db, string $token): ?array
{
    if (!docsShareTokenLooksValid($token)) {
        return null;
    }
    $stmt = $db->prepare(
        'SELECT * FROM documents WHERE share_token = :t AND trashed_at IS NULL
           AND (share_expires_at IS NULL OR share_expires_at > :now) LIMIT 1'
    );
    $stmt->execute([':t' => $token, ':now' => docsUtcNow()]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return ($row === false || !hash_equals((string)$row['share_token'], $token)) ? null : $row;
}

/**
 * Attachment ids the Markdown body references, via /api/get-asset.php?id=N or /share.php?token=…&asset=N.
 *
 * @return list<int>
 */
function docsShareReferencedAttachmentIds(string $bodyMd): array
{
    $ids = [];
    if (preg_match_all('~/api/get-asset\.php\?id=(\d{1,18})(?!\d)~', $bodyMd, $m) > 0) {
        foreach ($m[1] as $id) {
            $ids[(int)$id] = true;
        }
    }
    if (preg_match_all('~/share\.php\?token=[A-Za-z0-9_-]{1,128}&(?:amp;)?asset=(\d{1,18})(?!\d)~', $bodyMd, $m) > 0) {
        foreach ($m[1] as $id) {
            $ids[(int)$id] = true;
        }
    }
    unset($ids[0]);
    $out = array_keys($ids);
    sort($out);
    return $out;
}

/**
 * Attachment bytes for a live share: only when the attachment belongs to the shared document AND the current
 * body references it. Returns null for anything else (other documents' files never leak).
 *
 * @return array<string,mixed>|null shaped attachment + path
 */
function docsShareAttachment(PDO $db, array $docRow, int $attachmentId): ?array
{
    if ($attachmentId < 1 || !in_array($attachmentId, docsShareReferencedAttachmentIds((string)$docRow['body_md']), true)) {
        return null;
    }
    $row = docsFetchAttachmentRow($attachmentId, $db);
    if ($row === null || (int)$row['document_id'] !== (int)$docRow['id']) {
        return null;
    }
    try {
        return docsGetAttachmentForDownload($db, $attachmentId);
    } catch (DocsNotFoundException) {
        return null; // row exists but the stored file is gone
    }
}

/** WCAG 2.x contrast ratio between two #rrggbb colours. */
function docsContrastRatio(string $a, string $b): float
{
    $lum = static function (string $hex): float {
        $c = array_map(static function (string $h): float {
            $v = hexdec($h) / 255;
            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($hex, '#'), 2));
        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    };
    $l1 = $lum($a);
    $l2 = $lum($b);
    return (max($l1, $l2) + 0.05) / (min($l1, $l2) + 0.05);
}

/** A share accent is #rrggbb (or #rgb) with >= 4.5:1 against #ffffff; returns the normalized value or null. */
function docsNormalizeShareAccent(?string $value): ?string
{
    $v = strtolower(trim((string)$value));
    if (preg_match('/^#([0-9a-f]{3})$/', $v, $m) === 1) {
        $v = '#' . $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2];
    }
    if (preg_match('/^#[0-9a-f]{6}$/', $v) !== 1) {
        return null;
    }
    return docsContrastRatio($v, '#ffffff') >= 4.5 ? $v : null;
}

/** app_settings.share_accent when valid and accessible, else the default #0047ff. */
function docsShareAccent(?PDO $db = null): string
{
    try {
        return docsNormalizeShareAccent(docsGetSetting('share_accent', null, $db)) ?? DOCS_SHARE_DEFAULT_ACCENT;
    } catch (Throwable) {
        return DOCS_SHARE_DEFAULT_ACCENT;
    }
}

/** Headers on every /share.php response (HTML, Markdown, images and errors). @return array<string,string> */
function docsShareBaseHeaders(): array
{
    return [
        'X-Robots-Tag' => 'noindex, nofollow',
        'Referrer-Policy' => 'no-referrer',
        'Cache-Control' => 'private, no-store',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        // Same-origin only. Inline *styles* are required by the accent on <html>, KaTeX layout and Mermaid SVG
        // <style>; inline *scripts* are never allowed.
        'Content-Security-Policy' => "default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
            . "img-src 'self' data:; font-src 'self'; connect-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
    ];
}

function docsShareEsc(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** "December 18, 2026" from a stored UTC timestamp ('' when unparsable). */
function docsShareHumanDate(?string $utc): string
{
    if ($utc === null || trim($utc) === '') {
        return '';
    }
    try {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->format('F j, Y');
    } catch (Throwable) {
        return '';
    }
}

/** "{slug}.md", ASCII-only. */
function docsShareFileName(array $docRow): string
{
    $slug = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '-', (string)($docRow['slug'] ?? '')), '-.');
    return ($slug === '' ? 'document' : $slug) . '.md';
}

/**
 * The neutral page shell (never the admin skin). Vendored KaTeX / Mermaid load only when the body needs them.
 *
 * @param array{math?:bool,mermaid?:bool} $needs
 */
function docsShareShell(string $accent, string $title, string $main, array $needs = []): string
{
    $v = DOCS_SHARE_ASSET_VERSION;
    $head = '<meta charset="utf-8">' . "\n"
        . '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
        . '<meta name="robots" content="noindex">' . "\n"
        . '<meta name="referrer" content="no-referrer">' . "\n"
        . '<link rel="icon" href="data:,">' . "\n"
        . '<title>' . docsShareEsc($title) . "</title>\n"
        . '<link rel="stylesheet" href="' . DOCS_SHARE_VENDOR['bootstrap_css'] . '">' . "\n"
        . '<link rel="stylesheet" href="/assets/share.css?v=' . $v . '">' . "\n";
    if (!empty($needs['math'])) {
        $head .= '<link rel="stylesheet" href="' . DOCS_SHARE_VENDOR['katex_css'] . '">' . "\n"
            . '<script src="' . DOCS_SHARE_VENDOR['katex_js'] . '" defer></script>' . "\n";
    }
    if (!empty($needs['mermaid'])) {
        $head .= '<script src="' . DOCS_SHARE_VENDOR['mermaid_js'] . '" defer></script>' . "\n";
    }
    if (!empty($needs['math']) || !empty($needs['mermaid'])) {
        $head .= '<script src="/assets/js/share.js?v=' . $v . '" defer></script>' . "\n";
    }
    return "<!doctype html>\n"
        . '<html lang="en" data-bs-theme="light" style="--share-accent:' . docsShareEsc($accent) . '">' . "\n"
        . "<head>\n" . $head . "</head>\n"
        . '<body class="share-page">' . "\n"
        . '<main class="share-shell">' . "\n" . $main . "\n</main>\n"
        . "</body>\n</html>\n";
}

/** Message card (404 / 405 / 429 / 503). */
function docsShareMessageHtml(string $accent, string $heading, string $message): string
{
    return docsShareShell($accent, $heading, '<article class="share-card share-card--message">' . "\n"
        . '<h1 class="share-title">' . docsShareEsc($heading) . "</h1>\n"
        . '<p class="share-message">' . docsShareEsc($message) . "</p>\n</article>");
}

/** The single 404 body for every unavailable token or asset. */
function docsShareUnavailableHtml(string $accent): string
{
    return docsShareMessageHtml($accent, 'Link unavailable', DOCS_SHARE_UNAVAILABLE);
}

/** Rendered page for a live share: title, Updated, Contents (>= 3 headings), body, footer. */
function docsSharePageHtml(array $docRow, string $token, string $accent): string
{
    $md = (string)$docRow['body_md'];
    $title = trim((string)$docRow['title']) !== '' ? (string)$docRow['title'] : 'Untitled';
    $body = docsRenderMarkdown($md, ['mode' => 'public', 'share_token' => $token]);
    $toc = docsExtractMarkdownToc($md);
    $href = '/share.php?token=' . rawurlencode($token);
    $updated = docsShareHumanDate($docRow['updated_at'] ?? null);

    $contents = '';
    if (count($toc) >= 3) {
        $min = min(array_column($toc, 'level'));
        $items = '';
        foreach ($toc as $h) {
            $items .= '<li class="share-toc-l' . (int)($h['level'] - $min + 1) . '"><a href="#' . docsShareEsc($h['id']) . '">'
                . docsShareEsc($h['text']) . '</a></li>';
        }
        $contents = '<details class="share-toc"><summary>Contents</summary><ol>' . $items . "</ol></details>\n";
    }

    $article = '<article class="share-card">' . "\n"
        . '<header class="share-header">' . "\n"
        . '<h1 class="share-title">' . docsShareEsc($title) . "</h1>\n"
        . ($updated !== ''
            ? '<p class="share-updated"><time datetime="' . docsShareEsc((string)$docRow['updated_at']) . '">Updated ' . docsShareEsc($updated) . "</time></p>\n"
            : '')
        . "</header>\n"
        . $contents
        . '<div class="share-prose doc-body">' . "\n" . $body . "\n</div>\n"
        . '<footer class="share-footer">'
        . '<a class="share-download" href="' . docsShareEsc($href . '&format=md') . '" download>Download .md</a>'
        . '<span class="share-credit">Shared with Sanctum Docs</span>'
        . "</footer>\n"
        . '</article>';

    return docsShareShell($accent, $title, $article, [
        'math' => str_contains($body, 'class="doc-math'),
        'mermaid' => str_contains($body, 'class="doc-mermaid"'),
    ]);
}

/**
 * Handle one /share.php request.
 *
 * @param array<string,mixed> $query $_GET
 * @return array{status:int,headers:array<string,string>,body:string,file:?string}
 */
function docsShareHandleRequest(?PDO $db, array $query, string $method, string $ip): array
{
    $accent = $db === null ? DOCS_SHARE_DEFAULT_ACCENT : docsShareAccent($db);
    $base = docsShareBaseHeaders();
    $html = static fn(int $status, string $body, array $extra = []): array => [
        'status' => $status,
        'headers' => $base + $extra + ['Content-Type' => 'text/html; charset=utf-8'],
        'body' => $body,
        'file' => null,
    ];

    $method = strtoupper($method);
    if ($method !== 'GET' && $method !== 'HEAD') {
        return $html(405, docsShareMessageHtml($accent, 'Method not allowed', 'This page can only be read.'), ['Allow' => 'GET, HEAD']);
    }
    if ($db === null) {
        return $html(503, docsShareMessageHtml($accent, 'Temporarily unavailable', 'Please try again in a moment.'));
    }

    $str = static fn(string $k): string => isset($query[$k]) && is_string($query[$k]) ? $query[$k] : '';
    $token = $str('token');
    $assetParam = $str('asset');
    $format = strtolower($str('format'));
    $isAsset = array_key_exists('asset', $query);

    try {
        $bucket = $isAsset ? 'share_asset' : 'share_html';
        $max = docsRateLimitMax($bucket, $isAsset ? DOCS_SHARE_ASSET_RATE : DOCS_SHARE_HTML_RATE);
        docsRequireRateLimit($db, $bucket . ':' . ($ip !== '' ? $ip : 'unknown'), $max, DOCS_SHARE_RATE_WINDOW);
        $doc = $token === '' ? null : docsResolveShareToken($db, $token);
        $asset = null;
        if ($doc !== null && $isAsset) {
            $asset = preg_match('/^[1-9]\d{0,17}$/', $assetParam) === 1 ? docsShareAttachment($db, $doc, (int)$assetParam) : null;
        }
    } catch (DocsRateLimitExceededException $e) {
        return $html(429, docsShareMessageHtml($accent, 'Too many requests', 'Please wait a moment and try again.'), ['Retry-After' => (string)$e->retryAfter]);
    } catch (Throwable) {
        return $html(503, docsShareMessageHtml($accent, 'Temporarily unavailable', 'Please try again in a moment.'));
    }

    $unavailable = $html(404, docsShareUnavailableHtml($accent));
    if ($doc === null || ($isAsset && $asset === null) || ($format !== '' && $format !== 'md')) {
        return $unavailable;
    }

    if ($asset !== null) {
        $fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string)$asset['file_name']) ?: 'image';
        return [
            'status' => 200,
            'headers' => [
                'Content-Type' => (string)$asset['mime_type'],
                'Content-Disposition' => 'inline; filename="' . $fallback . '"',
                'Content-Length' => (string)filesize($asset['path']),
                'Content-Security-Policy' => "default-src 'none'; sandbox",
            ] + $base,
            'body' => '',
            'file' => (string)$asset['path'],
        ];
    }

    if ($format === 'md') {
        $md = (string)$doc['body_md'];
        return [
            'status' => 200,
            'headers' => $base + [
                'Content-Type' => 'text/markdown; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="' . docsShareFileName($doc) . '"',
                'Content-Length' => (string)strlen($md),
            ],
            'body' => $md,
            'file' => null,
        ];
    }

    return $html(200, docsSharePageHtml($doc, $token, $accent));
}
