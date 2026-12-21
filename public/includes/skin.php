<?php
// Sanctum Docs - skin catalog, resolver, share accent and WCAG contrast audit.
// Contract: docs/VISUAL-SPEC.md §2.1 (resolution chain), §9 (Appearance, share accent) and §13 (--doc-* tokens,
// contrast). Same slugs/labels as Notes, Calendar, Tasks, CRM and Invoicing.
//
// One WCAG 2.x formula: docsContrastRatio() in sharing.php. The /share.php accent guard, the Settings accent
// validator and tools/contrast-check.php all go through it.

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/sharing.php';

const DOCS_DEFAULT_SKIN = 'hey';
const DOCS_MIN_TEXT_CONTRAST = 4.5;
const DOCS_MIN_UI_CONTRAST = 3.0;
const DOCS_SKIN_ASSET_VERSION = '1';

/**
 * Skin catalog keyed by slug (display order). Fonts are self-hosted (assets/fonts/<slug>.css); admin-only.
 *
 * @return array<string, array{slug:string,label:string,description:string,theme:string,navbar:string,fonts_href:string}>
 */
function docsSkinCatalog(): array
{
    $fonts = static fn(string $slug): string => '/assets/fonts/' . $slug . '.css?v=' . DOCS_SKIN_ASSET_VERSION;
    return [
        'hey' => [
            'slug' => 'hey',
            'label' => 'HEY Bold',
            'description' => 'High contrast, stamp-framed cards, electric blue accent.',
            'theme' => 'light',
            'navbar' => 'navbar-light',
            'fonts_href' => $fonts('hey'),
        ],
        'ledger' => [
            'slug' => 'ledger',
            'label' => 'Ledger & Ink',
            'description' => 'Cream paper, editorial serif, muted inks.',
            'theme' => 'light',
            'navbar' => 'navbar-light',
            'fonts_href' => $fonts('ledger'),
        ],
        'brutalist' => [
            'slug' => 'brutalist',
            'label' => 'Brutalist Signal',
            'description' => 'Concrete gray, zero radius, monospace prose, big headings.',
            'theme' => 'light',
            'navbar' => 'navbar-light',
            'fonts_href' => $fonts('brutalist'),
        ],
        'obsidian' => [
            'slug' => 'obsidian',
            'label' => 'Obsidian Focus',
            'description' => 'OLED dark, warm cream type, gold accent.',
            'theme' => 'dark',
            'navbar' => '',
            'fonts_href' => $fonts('obsidian'),
        ],
    ];
}

/** @return list<string> */
function docsSkinSlugs(): array
{
    return array_keys(docsSkinCatalog());
}

/** Lower-cased known slug, or null for anything unknown/empty. */
function docsSkinNormalizeSlug(mixed $slug): ?string
{
    if (!is_string($slug)) {
        return null;
    }
    $s = strtolower(trim($slug));
    return in_array($s, docsSkinSlugs(), true) ? $s : null;
}

/** Catalog entry for a slug (unknown slugs give the default skin's entry). */
function docsSkinMeta(mixed $slug): array
{
    return docsSkinCatalog()[docsSkinNormalizeSlug($slug) ?? DOCS_DEFAULT_SKIN];
}

function docsSkinLabel(mixed $slug): string
{
    return docsSkinMeta($slug)['label'];
}

/** `dark` for obsidian, `light` for the other three (§2.1). */
function docsSkinBootstrapTheme(mixed $slug): string
{
    return docsSkinMeta($slug)['theme'];
}

/** Active human admin (the only accounts that may use `?preview_skin=` or set the site default). */
function docsUserIsAdmin(?array $user): bool
{
    return $user !== null
        && ($user['role'] ?? '') === 'admin'
        && ($user['account_type'] ?? '') === 'human'
        && ($user['status'] ?? 'active') === 'active';
}

/**
 * Resolution chain (§2.1): `?preview_skin=` (admins only, never persisted) -> users.skin_slug
 * -> app_settings['default_skin_slug'] -> `hey`. Unknown slugs fall through to the next step.
 *
 * @param array<string,mixed>|null $query defaults to $_GET
 */
function docsResolveSkin(?array $user = null, ?array $query = null, ?PDO $db = null): string
{
    $query = $query ?? $_GET;
    if (docsUserIsAdmin($user)) {
        $preview = docsSkinNormalizeSlug($query['preview_skin'] ?? null);
        if ($preview !== null) {
            return $preview;
        }
    }
    $own = docsSkinNormalizeSlug($user['skin_slug'] ?? null);
    if ($own !== null) {
        return $own;
    }
    return docsGetDefaultSkin($db);
}

/** The site default skin; `hey` when unset, unknown or the DB is unreadable. */
function docsGetDefaultSkin(?PDO $db = null): string
{
    try {
        $stored = docsGetSetting('default_skin_slug', null, $db);
    } catch (Throwable) {
        $stored = null;
    }
    return docsSkinNormalizeSlug($stored) ?? DOCS_DEFAULT_SKIN;
}

/** @throws InvalidArgumentException for an unknown slug */
function docsSetDefaultSkin(string $slug, ?PDO $db = null): string
{
    $normalized = docsSkinNormalizeSlug($slug);
    if ($normalized === null) {
        throw new InvalidArgumentException('Unknown skin.');
    }
    docsSetSetting('default_skin_slug', $normalized, $db);
    return $normalized;
}

/**
 * Save a user's own skin (users.skin_slug). Empty/null clears it (falls back to the site default).
 *
 * @throws InvalidArgumentException for an unknown slug or missing user
 */
function docsSaveUserSkin(int $userId, ?string $slug, ?PDO $db = null): ?string
{
    $normalized = null;
    if ($slug !== null && trim($slug) !== '') {
        $normalized = docsSkinNormalizeSlug($slug);
        if ($normalized === null) {
            throw new InvalidArgumentException('Unknown skin.');
        }
    }
    if (docsUpdateUser($userId, ['skin_slug' => $normalized], $db) === null) {
        throw new InvalidArgumentException('User not found.');
    }
    return $normalized;
}

function docsSkinStylesheetHref(mixed $slug): string
{
    return '/assets/skins/' . docsSkinMeta($slug)['slug'] . '.css?v=' . DOCS_SKIN_ASSET_VERSION;
}

function docsSkinCssPath(mixed $slug, ?string $skinDir = null): string
{
    return ($skinDir ?? dirname(__DIR__) . '/assets/skins') . '/' . docsSkinMeta($slug)['slug'] . '.css';
}

/**
 * `--doc-*` custom properties declared in a skin stylesheet (first declaration wins). The skin file is the single
 * source of truth, so Settings previews and the contrast audit never drift from what the browser renders.
 *
 * @return array<string,string> token name (without leading dashes) => value
 */
function docsSkinTokens(mixed $slug, ?string $skinDir = null): array
{
    $path = docsSkinCssPath($slug, $skinDir);
    $css = is_file($path) ? (string)file_get_contents($path) : '';
    return docsParseCssTokens($css, 'doc');
}

/** @return array<string,string> */
function docsParseCssTokens(string $css, string $prefix = 'doc'): array
{
    $css = (string)preg_replace('#/\*.*?\*/#s', '', $css);
    preg_match_all('/--(' . preg_quote($prefix, '/') . '-[a-z0-9-]+)\s*:\s*([^;}]+)/i', $css, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as $hit) {
        $name = strtolower($hit[1]);
        if (!isset($out[$name])) {
            $out[$name] = trim($hit[2]);
        }
    }
    return $out;
}

// ------------------------------------------------------------ colour maths (WCAG 2.x, §13.4)

/** `#abc` / `#aabbcc` (any case, optional #) -> `#aabbcc`; null when invalid. */
function docsNormalizeHex(string $hex): ?string
{
    $h = ltrim(strtolower(trim($hex)), '#');
    if (preg_match('/^[0-9a-f]{3}$/', $h) === 1) {
        $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
    }
    return preg_match('/^[0-9a-f]{6}$/', $h) === 1 ? '#' . $h : null;
}

/**
 * WCAG contrast ratio (1..21) between two hex colours, via docsContrastRatio(). Order does not matter.
 *
 * @throws InvalidArgumentException for invalid hex
 */
function docsHexContrastRatio(string $hexA, string $hexB): float
{
    $a = docsNormalizeHex($hexA);
    $b = docsNormalizeHex($hexB);
    if ($a === null || $b === null) {
        throw new InvalidArgumentException('Invalid hex colour: ' . ($a === null ? $hexA : $hexB));
    }
    return docsContrastRatio($a, $b);
}

/**
 * Composite a CSS colour (`#hex` or `rgba(r,g,b,a)`) over an opaque hex background; returns `#rrggbb`.
 *
 * @throws InvalidArgumentException for unsupported colours
 */
function docsCompositeOver(string $color, string $bgHex): string
{
    $color = trim($color);
    if (preg_match('/^rgba?\(\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)\s*(?:,\s*([\d.]+)\s*)?\)$/i', $color, $m) === 1) {
        $alpha = isset($m[4]) && $m[4] !== '' ? max(0.0, min(1.0, (float)$m[4])) : 1.0;
        $bg = docsNormalizeHex($bgHex) ?? throw new InvalidArgumentException('Invalid background: ' . $bgHex);
        $out = '#';
        for ($i = 0; $i < 3; $i++) {
            $b = (int)hexdec(substr($bg, 1 + 2 * $i, 2));
            $out .= sprintf('%02x', max(0, min(255, (int)round((float)$m[$i + 1] * $alpha + $b * (1 - $alpha)))));
        }
        return $out;
    }
    return docsNormalizeHex($color) ?? throw new InvalidArgumentException('Unsupported colour: ' . $color);
}

/** The colour of a focus declaration (`0 0 0 2px #e8a838`, `3px solid #000000`): its last hex, or null. */
function docsFocusRingColor(string $ring): ?string
{
    if (preg_match_all('/#[0-9a-f]{3,6}\b/i', $ring, $m) === 0) {
        return null;
    }
    return docsNormalizeHex((string)end($m[0]));
}

/**
 * Recompute every §13.4 row for one skin from its stylesheet tokens. Translucent tokens are composited over
 * `--doc-bg-surface` first.
 *
 * @param array<string,string> $t tokens from docsSkinTokens()
 * @return list<array{kind:string,pair:string,fg:string,bg:string,ratio:float,min:float,ok:bool}>
 * @throws InvalidArgumentException when a required token is missing or not a colour
 */
function docsSkinContrastRows(array $t): array
{
    $tok = static function (string $name) use ($t): string {
        if (!isset($t["doc-$name"]) || $t["doc-$name"] === '') {
            throw new InvalidArgumentException('missing --doc-' . $name);
        }
        return $t["doc-$name"];
    };
    $surface = docsCompositeOver($tok('bg-surface'), '#ffffff');
    $c = static fn(string $name): string => docsCompositeOver($tok($name), $surface);
    $rows = [];
    $add = static function (string $kind, string $pair, string $fg, string $bg, float $min) use (&$rows): void {
        $ratio = docsHexContrastRatio($fg, $bg);
        $rows[] = ['kind' => $kind, 'pair' => $pair, 'fg' => $fg, 'bg' => $bg, 'ratio' => round($ratio, 2), 'min' => $min, 'ok' => $ratio >= $min];
    };
    $T = DOCS_MIN_TEXT_CONTRAST;
    $U = DOCS_MIN_UI_CONTRAST;
    $text = static function (string $fg, string $bg) use ($add, $c, $T): void {
        $add('text', "$fg / $bg", $c($fg), $c($bg), $T);
    };
    $ui = static function (string $fg, string $bg) use ($add, $c, $U): void {
        $add('ui', "$fg / $bg", $c($fg), $c($bg), $U);
    };

    // Text (>= 4.5:1), in §13.4 table order.
    foreach (['bg-surface', 'bg-app', 'bg-soft', 'bg-elevated', 'bg-input', 'code-bg', 'row-selected-bg', 'mark-bg'] as $bg) {
        $text('text-primary', $bg);
    }
    foreach (['bg-surface', 'bg-soft', 'code-bg'] as $bg) {
        $text('text-secondary', $bg);
    }
    foreach (['bg-surface', 'bg-app', 'bg-soft', 'bg-elevated', 'code-bg'] as $bg) {
        $text('text-muted', $bg);
    }
    $text('link', 'bg-surface');
    $text('link', 'bg-elevated');
    $text('on-accent', 'accent');
    $text('ok', 'bg-surface');
    $text('warn', 'bg-surface');
    $text('warn', 'bg-soft');
    $text('danger', 'bg-surface');
    $text('on-accent', 'danger');
    $text('diff-add-fg', 'diff-add-bg');
    $text('diff-del-fg', 'diff-del-bg');

    // UI components (>= 3:1).
    foreach (['bg-surface', 'bg-input', 'bg-soft', 'bg-elevated'] as $bg) {
        $ui('control-border', $bg);
    }
    $outline = $t['doc-focus-outline'] ?? '';
    $ring = docsFocusRingColor($outline !== '' && $outline !== 'none' ? $outline : ($t['doc-focus-ring'] ?? ''));
    if ($ring === null) {
        throw new InvalidArgumentException('--doc-focus-ring / --doc-focus-outline has no colour');
    }
    $add('ui', 'focus-ring / bg-surface', $ring, $surface, $U);
    $ui('accent', 'bg-surface');
    $ui('accent', 'bg-elevated');
    $ui('proposal-rail', 'bg-surface');
    $ui('diff-add-fg', 'bg-surface');
    $ui('diff-del-fg', 'bg-surface');
    return $rows;
}

/**
 * The §13.4 `/share.php` rows, from `--share-*` tokens in share.css (first declaration wins, so print overrides
 * further down never count).
 *
 * @param array<string,string> $s tokens from docsParseCssTokens($css, 'share')
 * @return list<array{kind:string,pair:string,fg:string,bg:string,ratio:float,min:float,ok:bool}>
 */
function docsShareContrastRows(array $s): array
{
    $pairs = [
        ['share-text', 'share-surface'], ['share-text', 'share-bg'], ['share-text', 'share-code-bg'],
        ['share-muted', 'share-surface'], ['share-muted', 'share-bg'], ['share-muted', 'share-code-bg'],
        ['share-accent', 'share-surface'], ['share-accent', 'share-bg'],
    ];
    $rows = [];
    foreach ($pairs as [$fg, $bg]) {
        $a = docsNormalizeHex($s[$fg] ?? '');
        $b = docsNormalizeHex($s[$bg] ?? '');
        $ratio = $a !== null && $b !== null ? docsContrastRatio($a, $b) : 0.0;
        $rows[] = ['kind' => 'text', 'pair' => "--$fg / --$bg", 'fg' => (string)$a, 'bg' => (string)$b,
            'ratio' => round($ratio, 2), 'min' => DOCS_MIN_TEXT_CONTRAST, 'ok' => $ratio >= DOCS_MIN_TEXT_CONTRAST];
    }
    return $rows;
}

/**
 * Full §13.4 audit: every row for the four skins plus `/share.php`.
 *
 * @return array<string, list<array{kind:string,pair:string,fg:string,bg:string,ratio:float,min:float,ok:bool}>>
 *         keyed by skin slug and `share`; a skin whose tokens cannot be read gets a single failing `tokens` row.
 */
function docsContrastAudit(?string $skinDir = null, ?string $shareCss = null): array
{
    $out = [];
    foreach (docsSkinSlugs() as $slug) {
        try {
            $out[$slug] = docsSkinContrastRows(docsSkinTokens($slug, $skinDir));
        } catch (InvalidArgumentException $e) {
            $out[$slug] = [['kind' => 'tokens', 'pair' => 'tokens: ' . $e->getMessage(), 'fg' => '', 'bg' => '',
                'ratio' => 0.0, 'min' => DOCS_MIN_TEXT_CONTRAST, 'ok' => false]];
        }
    }
    $shareCss = $shareCss ?? dirname(__DIR__) . '/assets/share.css';
    $css = is_file($shareCss) ? (string)file_get_contents($shareCss) : '';
    $out['share'] = docsShareContrastRows(docsParseCssTokens($css, 'share'));
    return $out;
}

/** @return list<array{skin:string,pair:string,ratio:float,min:float}> failing rows only (empty = pass). */
function docsContrastAuditFailures(?string $skinDir = null, ?string $shareCss = null): array
{
    $fails = [];
    foreach (docsContrastAudit($skinDir, $shareCss) as $skin => $rows) {
        foreach ($rows as $r) {
            if (!$r['ok']) {
                $fails[] = ['skin' => $skin, 'pair' => $r['pair'], 'ratio' => $r['ratio'], 'min' => $r['min']];
            }
        }
    }
    return $fails;
}

// ------------------------------------------------------------ public share accent (§9, §11)

/**
 * Validate a `--share-accent` candidate with the same rule /share.php applies (docsNormalizeShareAccent).
 *
 * @throws InvalidArgumentException for invalid hex or contrast below 4.5:1 against #ffffff
 */
function docsValidateShareAccent(string $hex): string
{
    $normalized = docsNormalizeHex($hex);
    if ($normalized === null) {
        throw new InvalidArgumentException('Accent must be a hex colour like #0047ff.');
    }
    if (docsNormalizeShareAccent($normalized) === null) {
        throw new InvalidArgumentException(sprintf(
            'Accent %s has %.2f:1 contrast against white; at least 4.5:1 is required.',
            $normalized,
            floor(docsContrastRatio($normalized, '#ffffff') * 100) / 100
        ));
    }
    return $normalized;
}

/** @throws InvalidArgumentException see docsValidateShareAccent() */
function docsSetShareAccent(string $hex, ?PDO $db = null): string
{
    $normalized = docsValidateShareAccent($hex);
    docsSetSetting('share_accent', $normalized, $db);
    return $normalized;
}
