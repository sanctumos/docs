<?php
// Sanctum Docs - public share tokens. One token per document (documents.share_token / share_expires_at).
// A document is shared while the token is set, it is not trashed and the expiry is unset or in the future.
// Comments are never part of a share payload.

require_once __DIR__ . '/documents.php';
require_once __DIR__ . '/audit.php';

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
