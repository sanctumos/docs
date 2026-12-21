<?php
// Sanctum Docs - shared admin page shell: head, top nav, rail + folder tree, mobile bottom bar + Menu sheet,
// the #cmdk-modal shell, companion bubble (flagged), toasts, auth guard and flash messages.
// Contract: docs/VISUAL-SPEC.md §1 (routes), §2 (attributes, overlay, context, nav), §3 (geometry), §4.2 (rail),
// §4.5 (bottom bar), §9 (Settings tabs), §10 (toasts, confirm modals) and §12 (companion flag).
// Ported from Sanctum Notes' layout.php (notes* -> docs*, --note-* -> --doc-*, data-note-* -> data-doc-*).

require_once __DIR__ . '/security_headers.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/skin.php';

const DOCS_UI_ASSET_VERSION = '2';
const DOCS_BOOTSTRAP_CSS_HREF = '/assets/vendor/bootstrap/5.3.3/bootstrap.min.css';
const DOCS_BOOTSTRAP_JS_SRC = '/assets/vendor/bootstrap/5.3.3/bootstrap.bundle.min.js';

/** `page` values allowed in data-companion-context (§2.3). */
const DOCS_CONTEXT_PAGES = ['docs', 'doc', 'history', 'proposals', 'agents', 'settings', 'companion'];
/** `mode` values allowed in data-companion-context (§2.3). */
const DOCS_CONTEXT_MODES = ['view', 'write', 'split', 'preview'];
/** body[data-doc-mode] values (§2.2). */
const DOCS_BODY_MODES = ['view', 'edit', 'none'];

/** Thrown instead of header()+exit when docsTestMode() is on. */
class DocsPageRedirect extends RuntimeException
{
    public function __construct(public string $location, public int $status = 302)
    {
        parent::__construct('Redirect ' . $status . ' ' . $location);
    }
}

function docsE(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function docsRedirect(string $location, int $status = 302): void
{
    if (docsTestMode()) {
        throw new DocsPageRedirect($location, $status);
    }
    header('Location: ' . $location, true, $status);
    exit();
}

/** HTTP status for the current page (recorded for tests, where http_response_code() is a no-op). */
function docsPageStatus(int $status): void
{
    $GLOBALS['__docs_page_status'] = $status;
    if (!docsTestMode() && !headers_sent()) {
        http_response_code($status);
    }
}

/** Only same-origin absolute paths are allowed as post-login destinations (no open redirects). */
function docsSafeNextPath(mixed $next, string $fallback = '/admin/index.php'): string
{
    if (!is_string($next) || $next === '' || $next[0] !== '/' || str_starts_with($next, '//')
        || preg_match('/[\\\\\x00-\x1f\x7f]/', $next) === 1) {
        return $fallback;
    }
    return $next;
}

/** Security headers for HTML admin pages (never cached). */
function docsSendPageHeaders(): void
{
    if (docsTestMode() || headers_sent()) {
        return;
    }
    docsSendSecurityHeaders(true);
    header('Content-Type: text/html; charset=utf-8');
}

/**
 * Require a signed-in human session for an /admin/* page. Unauthenticated (or agent) sessions go to
 * /admin/login.php?next=<current path>; accounts flagged must_change_password go to the change-password step.
 */
function docsRequirePage(?PDO $db = null): array
{
    docsSendPageHeaders();
    $user = docsCurrentUser($db);
    if ($user === null || $user['account_type'] !== 'human') {
        $next = docsSafeNextPath($_SERVER['REQUEST_URI'] ?? null);
        docsRedirect('/admin/login.php?next=' . rawurlencode($next));
    }
    if (!empty($user['must_change_password'])) {
        docsRedirect('/admin/login.php?step=change-password&next=' . rawurlencode(docsSafeNextPath($_SERVER['REQUEST_URI'] ?? null)));
    }
    return $user;
}

/** Was the request a POST? */
function docsIsPost(): bool
{
    return strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
}

/** CSRF check for an HTML form post. */
function docsPostCsrfOk(): bool
{
    $token = $_POST['csrf_token'] ?? null;
    return docsVerifyCsrf(is_string($token) ? $token : null);
}

// ------------------------------------------------------------ flash messages / toasts (§10)

/**
 * Queue a message for the next page view. `success`/`info` render as a toast (bottom-left, 8s, one at a time);
 * `danger`/`warning` render as an inline alert. $undo = ['action' => url, 'fields' => [name => value]] adds an
 * `Undo` button (a CSRF-protected POST) to the toast.
 */
function docsFlash(string $type, string $message, ?array $undo = null): void
{
    docsStartSession();
    $_SESSION['docs_flash'][] = ['type' => $type, 'message' => $message, 'undo' => $undo];
}

/** @return list<array{type:string,message:string,undo:?array}> */
function docsTakeFlashes(): array
{
    docsStartSession();
    $out = [];
    foreach (is_array($_SESSION['docs_flash'] ?? null) ? $_SESSION['docs_flash'] : [] as $f) {
        if (is_array($f) && isset($f['message'])) {
            $out[] = ['type' => (string)($f['type'] ?? 'info'), 'message' => (string)$f['message'], 'undo' => is_array($f['undo'] ?? null) ? $f['undo'] : null];
        }
    }
    unset($_SESSION['docs_flash']);
    return $out;
}

function docsCsrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . docsE(docsCsrfToken()) . '">';
}

// ------------------------------------------------------------ companion (§12) - flagged, name from config only

function docsCompanionEnabled(): bool
{
    return (bool)($GLOBALS['__docs_companion_enabled'] ?? DOCS_COMPANION_ENABLED);
}

/** Bare companion name from DOCS_COMPANION_NAME; a configured `Ask X` is reduced to `X`. */
function docsCompanionName(?string $configured = null): string
{
    $name = trim($configured ?? (string)($GLOBALS['__docs_companion_name'] ?? DOCS_COMPANION_NAME));
    return trim((string)preg_replace('/^ask\s+/i', '', $name));
}

/** Visible label / aria-label: `Ask {name}`. */
function docsCompanionLabel(?string $configured = null): string
{
    return trim('Ask ' . docsCompanionName($configured));
}

// ------------------------------------------------------------ nav + context (§2.3, §2.4)

/** @return list<array{key:string,label:string,href:string}> Exactly 3 items + Settings, in order (§2.4). */
function docsNavItems(): array
{
    return [
        ['key' => 'docs', 'label' => 'Docs', 'href' => '/admin/index.php'],
        ['key' => 'proposals', 'label' => 'Proposals', 'href' => '/admin/proposals.php'],
        ['key' => 'agents', 'label' => 'Agents', 'href' => '/admin/agents.php'],
        ['key' => 'settings', 'label' => 'Settings', 'href' => '/admin/settings.php'],
    ];
}

/** `Docs` is active on index.php, doc.php and history.php (§2.4). */
function docsNavKeyForPage(string $page): ?string
{
    return match ($page) {
        'docs', 'doc', 'history' => 'docs',
        'proposals' => 'proposals',
        'agents' => 'agents',
        'settings' => 'settings',
        default => null,
    };
}

/**
 * Companion context with exactly the §2.3 keys (absent concepts are null, never omitted). Never document content.
 *
 * @param array<string,mixed> $ctx
 * @return array{page:?string,doc_id:?int,doc_version:?int,folder_path:?string,mode:?string,focused_proposal_id:?int}
 */
function docsCompanionContext(array $ctx): array
{
    $id = static fn($v) => (is_int($v) && $v > 0) || (is_string($v) && preg_match('/^[1-9]\d*$/', $v) === 1) ? (int)$v : null;
    $path = $ctx['folder_path'] ?? null;
    return [
        'page' => in_array($ctx['page'] ?? null, DOCS_CONTEXT_PAGES, true) ? $ctx['page'] : null,
        'doc_id' => $id($ctx['doc_id'] ?? null),
        'doc_version' => $id($ctx['doc_version'] ?? null),
        'folder_path' => is_string($path) && preg_match('#^/[^\x00-\x1f]*$#', $path) === 1 ? $path : null,
        'mode' => in_array($ctx['mode'] ?? null, DOCS_CONTEXT_MODES, true) ? $ctx['mode'] : null,
        'focused_proposal_id' => $id($ctx['focused_proposal_id'] ?? null),
    ];
}

/** The attribute-safe JSON for `main#doc-main[data-companion-context]` (§2.3). */
function docsCompanionContextAttr(array $ctx): string
{
    return htmlspecialchars((string)json_encode(docsCompanionContext($ctx), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
}

/** Pending proposal count for the nav badge; 0 when the table is unreadable. */
function docsPendingProposalCount(?PDO $db = null): int
{
    try {
        $db = $db ?? docsGetDb();
        return (int)$db->query("SELECT COUNT(*) FROM proposals WHERE status = 'pending'")->fetchColumn();
    } catch (Throwable) {
        return 0;
    }
}

// ------------------------------------------------------------ small formatting helpers

/** `just now` · `12 min ago` · `3 h ago` · `4 d ago` · `Mar 4, 2026`. */
function docsRelativeTime(?string $iso, ?int $now = null): string
{
    if ($iso === null || $iso === '') {
        return '—';
    }
    $ts = strtotime($iso);
    if ($ts === false) {
        return $iso;
    }
    $diff = max(0, ($now ?? time()) - $ts);
    return match (true) {
        $diff < 60 => 'just now',
        $diff < 3600 => intdiv($diff, 60) . ' min ago',
        $diff < 86400 => intdiv($diff, 3600) . ' h ago',
        $diff < 7 * 86400 => intdiv($diff, 86400) . ' d ago',
        default => gmdate('M j, Y', $ts),
    };
}

function docsShortDate(?string $iso): string
{
    $ts = $iso === null || $iso === '' ? false : strtotime($iso);
    return $ts === false ? '—' : gmdate('M j, Y', $ts);
}

/** `<time>` with the relative label and the exact UTC timestamp in `title`. */
function docsTimeTag(?string $iso): string
{
    if ($iso === null || $iso === '') {
        return '—';
    }
    return '<time datetime="' . docsE($iso) . '" title="' . docsE($iso) . '">' . docsE(docsRelativeTime($iso)) . '</time>';
}

/** The `Agent` chip (§10): the only provenance mark in Docs. */
function docsAgentChip(): string
{
    return '<span class="doc-agent-chip">Agent</span>';
}

// ------------------------------------------------------------ render: head + navbar

/**
 * Emit the document head, the top navbar and open `<main id="doc-main">`.
 *
 * Options: skin (forced slug), context (array, §2.3), db (PDO), query (array, defaults to $_GET),
 * show_nav (bool, default true when there is a user), body_class (string), doc_mode (view|edit|none),
 * pending (int; default from the DB), bottom_bar (bool), back_href / back_disabled / new_href (bottom bar).
 */
function docsRenderHeader(string $pageTitle, string $page, array $user, array $options = []): void
{
    $db = $options['db'] ?? null;
    $hasUser = isset($user['id']);
    $skin = docsSkinNormalizeSlug($options['skin'] ?? null)
        ?? docsResolveSkin($hasUser ? $user : null, $options['query'] ?? null, $db);
    $meta = docsSkinMeta($skin);
    $showNav = ($options['show_nav'] ?? true) && $hasUser;
    $bottomBar = ($options['bottom_bar'] ?? true) && $showNav && $page !== 'companion';
    $ctx = docsCompanionContext(($options['context'] ?? []) + ['page' => $page]);
    $pending = $showNav ? max(0, (int)($options['pending'] ?? docsPendingProposalCount($db))) : 0;
    $docMode = in_array($options['doc_mode'] ?? 'none', DOCS_BODY_MODES, true) ? (string)($options['doc_mode'] ?? 'none') : 'none';
    $title = trim($pageTitle) === '' ? 'Sanctum Docs' : $pageTitle . ' · Docs';
    $bodyClass = trim('doc-app ' . ($bottomBar ? '' : 'doc-app--no-bottom-bar ') . (string)($options['body_class'] ?? ''));

    $GLOBALS['__docs_layout'] = [
        'page' => $page, 'title' => $pageTitle, 'user' => $hasUser ? $user : null, 'skin' => $skin,
        'context' => $ctx, 'pending' => $pending, 'show_nav' => $showNav, 'bottom_bar' => $bottomBar,
        'back_href' => (string)($options['back_href'] ?? '/admin/index.php'),
        'back_disabled' => (bool)($options['back_disabled'] ?? false),
        'new_href' => (string)($options['new_href'] ?? '/admin/doc.php?new=1'),
        'drawer' => is_array($options['drawer'] ?? null) ? $options['drawer'] : [],
        'scope_folder_id' => docsScopeFolderId($page, $options),
    ];

    echo "<!DOCTYPE html>\n";
    echo '<html lang="en" data-bs-theme="' . docsE($meta['theme']) . '" data-skin-comp="' . docsE($skin) . "\">\n<head>\n";
    echo "<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1, viewport-fit=cover\">\n";
    echo '<meta name="csrf-token" content="' . docsE(docsCsrfToken()) . "\">\n";
    echo '<title>' . docsE($title) . "</title>\n";
    echo "<link rel=\"icon\" href=\"data:,\">\n";
    echo '<link rel="stylesheet" href="' . DOCS_BOOTSTRAP_CSS_HREF . "\">\n";
    // Self-hosted fonts load only for the active skin, plus IBM Plex Mono for --doc-mono (§13.5).
    echo '<link rel="stylesheet" href="' . docsE($meta['fonts_href']) . "\">\n";
    echo '<link rel="stylesheet" href="/assets/css/docs.css?v=' . DOCS_UI_ASSET_VERSION . "\">\n";
    echo '<link rel="stylesheet" href="' . docsE(docsSkinStylesheetHref($skin)) . "\">\n";
    if (docsCompanionEnabled() && $showNav) {
        echo '<link rel="stylesheet" href="/assets/vendor/sanctum-companion-shell/css/companion.css?v=' . DOCS_UI_ASSET_VERSION . "\">\n";
    }
    echo "</head>\n";
    echo '<body class="' . docsE($bodyClass) . '" data-doc-overlay="closed" data-doc-mode="' . docsE($docMode) . '" data-doc-page="' . docsE($page) . "\">\n";
    echo "<a class=\"visually-hidden-focusable doc-skip-link\" href=\"#doc-main\">Skip to content</a>\n";

    if ($showNav) {
        docsRenderNavbar($page, $pageTitle, $user, $skin, $pending);
    }
    echo '<main id="doc-main" class="doc-main" data-companion-context=\'' . docsCompanionContextAttr($ctx) . "'>\n";
    docsRenderFlashAlerts();
}

/**
 * Folder for the `This folder | All docs` search chip (§5.10): the `folder_id` option (doc pages), else
 * `?folder=` on a folder page. Null on the home and every other page.
 */
function docsScopeFolderId(string $page, array $options): ?int
{
    if (isset($options['folder_id']) && (int)$options['folder_id'] > 0) {
        return (int)$options['folder_id'];
    }
    $q = is_array($options['query'] ?? null) ? $options['query'] : $_GET;
    if ($page === 'docs' && isset($q['folder']) && ctype_digit((string)$q['folder']) && (int)$q['folder'] > 0) {
        return (int)$q['folder'];
    }
    return null;
}

/** Proposals pending badge: hidden at 0 and never renders "0" (§2.4). */
function docsProposalsBadge(int $pending): string
{
    $pending = max(0, $pending);
    return '<span class="badge rounded-pill doc-nav-badge" data-proposals-badge'
        . ($pending > 0 ? ' aria-label="' . $pending . ' pending"' : ' hidden') . '>'
        . ($pending > 0 ? $pending : '') . '</span>';
}

/**
 * `[◆ Docs]   Docs · Proposals (n) · Agents   [ Search ⌘K ]   ⚙ Settings` (§2.4).
 * Below 768px only the brand glyph and page title show (48px); navigation moves to the bottom bar's Menu.
 */
function docsRenderNavbar(string $page, string $pageTitle, array $user, string $skin, int $pending): void
{
    $active = docsNavKeyForPage($page);
    $navTone = docsSkinMeta($skin)['navbar'];
    $items = docsNavItems();
    $settings = array_pop($items);
    $link = static function (array $item, string $prefix = '', string $suffix = '') use ($active): string {
        $on = $item['key'] === $active;
        return '<a class="nav-link' . ($on ? ' active' : '') . '" href="' . $item['href'] . '"'
            . ($on ? ' aria-current="page"' : '') . ' data-nav="' . $item['key'] . '">'
            . $prefix . docsE($item['label']) . $suffix . '</a>';
    };

    echo '<nav class="navbar navbar-expand ' . trim($navTone . ' doc-navbar') . '" aria-label="Main">' . "\n";
    echo "<div class=\"container-fluid\">\n";
    echo "<a class=\"navbar-brand doc-brand\" href=\"/admin/index.php\"><span class=\"doc-brand__mark\" aria-hidden=\"true\">◆</span><span class=\"doc-brand__name\"> Docs</span></a>\n";
    echo '<span class="doc-navbar__title" aria-hidden="true">' . docsE($pageTitle) . "</span>\n";
    echo "<div class=\"doc-navbar__nav\">\n<ul class=\"navbar-nav\">\n";
    foreach ($items as $item) {
        $badge = $item['key'] === 'proposals' ? ' ' . docsProposalsBadge($pending) : '';
        echo '<li class="nav-item">' . $link($item, '', $badge) . "</li>\n";
    }
    echo "</ul>\n";
    echo "<button type=\"button\" class=\"btn btn-outline-secondary btn-sm doc-search-btn\" id=\"doc-search-btn\" data-bs-toggle=\"modal\" data-bs-target=\"#cmdk-modal\" aria-keyshortcuts=\"Meta+K Control+K\">"
        . "Search <kbd class=\"doc-kbd\">⌘K</kbd></button>\n";
    echo "<ul class=\"navbar-nav align-items-center\">\n";
    echo '<li class="nav-item">' . $link($settings, '<span aria-hidden="true">⚙</span> ') . "</li>\n";
    echo "<li class=\"nav-item dropdown\">\n";
    echo '<button type="button" class="nav-link dropdown-toggle doc-user-menu doc-ellipsis" data-bs-toggle="dropdown" aria-expanded="false">'
        . docsE($user['display_name'] ?? $user['username'] ?? 'Account') . "</button>\n";
    echo "<ul class=\"dropdown-menu dropdown-menu-end\">\n";
    echo '<li><span class="dropdown-item-text doc-user-menu__meta">' . docsE($user['email'] ?? '') . "</span></li>\n";
    echo '<li><a class="dropdown-item" href="/admin/settings.php?tab=appearance">Skin: ' . docsE(docsSkinLabel($skin)) . "</a></li>\n";
    echo "<li><hr class=\"dropdown-divider\"></li>\n";
    echo '<li><form method="post" action="/admin/logout.php" class="m-0" data-doc-signout>' . docsCsrfField()
        . "<button type=\"submit\" class=\"dropdown-item\">Sign out</button></form></li>\n";
    echo "</ul>\n</li>\n</ul>\n</div>\n</div>\n</nav>\n";
}

/** `danger` / `warning` flashes as inline alerts at the top of <main>; the rest wait for the toast stack. */
function docsRenderFlashAlerts(): void
{
    $flashes = docsTakeFlashes();
    $toasts = [];
    $alerts = '';
    foreach ($flashes as $f) {
        if (in_array($f['type'], ['danger', 'warning'], true)) {
            $alerts .= '<div class="alert alert-' . $f['type'] . ' doc-alert" role="alert">' . docsE($f['message']) . "</div>\n";
        } else {
            $toasts[] = $f;
        }
    }
    $GLOBALS['__docs_layout']['toasts'] = $toasts;
    if ($alerts !== '') {
        echo "<div class=\"doc-page doc-flashes\">\n" . $alerts . "</div>\n";
    }
}

// ------------------------------------------------------------ Settings tabs (§9)

/** @return list<array{key:string,label:string,href:string}> Real links; no Import/Export tab. */
function docsSettingsTabs(): array
{
    return [
        ['key' => 'appearance', 'label' => 'Appearance', 'href' => '/admin/settings.php?tab=appearance'],
        ['key' => 'share', 'label' => 'Share Links', 'href' => '/admin/settings.php?tab=share'],
        ['key' => 'webhooks', 'label' => 'Webhooks', 'href' => '/admin/settings.php?tab=webhooks'],
    ];
}

function docsRenderSettingsTabs(string $active): void
{
    echo "<nav aria-label=\"Settings\"><ul class=\"nav nav-tabs doc-settings-tabs\">\n";
    foreach (docsSettingsTabs() as $tab) {
        $on = $tab['key'] === $active;
        echo '<li class="nav-item"><a class="nav-link' . ($on ? ' active' : '') . '" href="' . docsE($tab['href']) . '"'
            . ($on ? ' aria-current="page"' : '') . ' data-tab="' . docsE($tab['key']) . '">' . docsE($tab['label']) . "</a></li>\n";
    }
    echo "</ul></nav>\n";
}

// ------------------------------------------------------------ rail: one nested tree (§4.2)

/**
 * Folders + live documents as an adjacency map. Folders A–Z by name, documents A–Z by title.
 *
 * @return array{folders: array<int, array{id:int,parent_id:?int,name:string,directory_path:string}>,
 *               children: array<int, list<int>>, docs: array<int, list<array{id:int,title:string}>>}
 *         `children[0]` holds the top-level folders.
 */
function docsFolderTree(?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $folders = [];
    $children = [0 => []];
    foreach ($db->query('SELECT id, parent_id, name, directory_path FROM folders ORDER BY name COLLATE NOCASE, id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $f = ['id' => (int)$r['id'], 'parent_id' => $r['parent_id'] === null ? null : (int)$r['parent_id'], 'name' => (string)$r['name'], 'directory_path' => (string)$r['directory_path']];
        $folders[$f['id']] = $f;
        $children[$f['parent_id'] ?? 0][] = $f['id'];
    }
    $docs = [];
    foreach ($db->query('SELECT id, folder_id, title FROM documents WHERE trashed_at IS NULL ORDER BY title COLLATE NOCASE, id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $docs[(int)$r['folder_id']][] = ['id' => (int)$r['id'], 'title' => (string)$r['title']];
    }
    return ['folders' => $folders, 'children' => $children, 'docs' => $docs];
}

/** Ids of $folderId and all its ancestors (for expanding the tree around the open item). @return list<int> */
function docsFolderAncestry(array $tree, ?int $folderId): array
{
    $out = [];
    while ($folderId !== null && isset($tree['folders'][$folderId]) && !in_array($folderId, $out, true)) {
        $out[] = $folderId;
        $folderId = $tree['folders'][$folderId]['parent_id'];
    }
    return $out;
}

/**
 * `nav#doc-rail`: `Docs` home link + one nested tree. No Trash, Recent, counts, lease, comment or proposal state.
 * The open document's ancestors are always expanded; other open folders come from localStorage['doc.tree.open'].
 */
function docsRenderRail(array $tree, ?int $currentFolderId = null, ?int $currentDocId = null): string
{
    $open = docsFolderAncestry($tree, $currentFolderId);
    $homeCurrent = $currentFolderId === null && $currentDocId === null;
    $html = '<nav id="doc-rail" aria-label="Folders">' . "\n"
        . '<a class="doc-rail__home" href="/admin/index.php" data-nav="home"' . ($homeCurrent ? ' aria-current="page"' : '') . '>'
        . '<span class="doc-rail__icon" aria-hidden="true">◆</span><span class="doc-rail__label">Docs</span></a>' . "\n"
        . docsRenderTreeLevel($tree, 0, $open, $currentFolderId, $currentDocId, 0)
        . "</nav>\n";
    return $html;
}

function docsRenderTreeLevel(array $tree, int $parentKey, array $open, ?int $curFolder, ?int $curDoc, int $depth): string
{
    $folderIds = $tree['children'][$parentKey] ?? [];
    $docs = $parentKey === 0 ? [] : ($tree['docs'][$parentKey] ?? []);
    if ($folderIds === [] && $docs === []) {
        return '';
    }
    $html = '<ul class="doc-tree">' . "\n";
    foreach ($folderIds as $fid) {
        $f = $tree['folders'][$fid];
        $hasKids = ($tree['children'][$fid] ?? []) !== [] || ($tree['docs'][$fid] ?? []) !== [];
        $isOpen = $hasKids && in_array($fid, $open, true);
        $current = $fid === $curFolder && $curDoc === null;
        $html .= '<li class="doc-tree__item" style="--doc-tree-depth:' . $depth . "\">\n"
            . '<div class="doc-tree__row' . ($current ? ' is-current' : '') . '">';
        $html .= $hasKids
            ? '<button type="button" class="doc-tree-toggle" aria-expanded="' . ($isOpen ? 'true' : 'false') . '" aria-controls="doc-tree-f' . $fid . '"'
                . ' aria-label="Toggle ' . docsE($f['name']) . '" data-toggle-folder="' . $fid . '"' . ($isOpen ? ' data-pinned="1"' : '') . '><span aria-hidden="true">▸</span></button>'
            : '<span class="doc-tree-toggle doc-tree-toggle--empty" aria-hidden="true"></span>';
        $html .= '<a class="doc-tree-folder" href="/admin/index.php?folder=' . $fid . '" data-folder-id="' . $fid . '" aria-expanded="' . ($isOpen ? 'true' : 'false') . '"'
            . ($current ? ' aria-current="page"' : '') . '><span class="doc-rail__icon" aria-hidden="true">▤</span><span class="doc-rail__label">' . docsE($f['name']) . "</span></a></div>\n";
        if ($hasKids) {
            $html .= '<div id="doc-tree-f' . $fid . '" class="doc-tree__children"' . ($isOpen ? '' : ' hidden') . ">\n"
                . docsRenderTreeLevel($tree, $fid, $open, $curFolder, $curDoc, $depth + 1) . "</div>\n";
        }
        $html .= "</li>\n";
    }
    foreach ($docs as $d) {
        $current = $d['id'] === $curDoc;
        $html .= '<li class="doc-tree__item" style="--doc-tree-depth:' . $depth . '"><div class="doc-tree__row' . ($current ? ' is-current' : '') . '">'
            . '<span class="doc-tree-toggle doc-tree-toggle--empty" aria-hidden="true"></span>'
            . '<a class="doc-tree-doc" href="/admin/doc.php?id=' . $d['id'] . '" data-doc-id="' . $d['id'] . '"' . ($current ? ' aria-current="page"' : '') . '>'
            . '<span class="doc-rail__icon" aria-hidden="true">▫</span><span class="doc-rail__label">' . docsE($d['title'] !== '' ? $d['title'] : 'Untitled') . "</span></a></div></li>\n";
    }
    return $html . "</ul>\n";
}

/**
 * Open the workspace grid (§3): rail | document pane. The rail is an `offcanvas-xl` sheet: inline 260px at ≥ 1200px,
 * an overlay below (full-screen under 768px). 992–1199px shows a 44px strip that expands it as an overlay.
 */
function docsRenderWorkspaceOpen(array $tree, ?int $currentFolderId = null, ?int $currentDocId = null): void
{
    echo "<div class=\"doc-workspace\" id=\"doc-workspace\" data-rail=\"expanded\">\n";
    echo "<div class=\"doc-strip\" aria-hidden=\"false\">\n"
        . "<button type=\"button\" class=\"doc-strip__btn\" data-rail-strip aria-controls=\"doc-rail-sheet\" aria-label=\"Show folders\" title=\"Folders ([)\"><span aria-hidden=\"true\">☰</span></button>\n"
        . "<a class=\"doc-strip__btn\" href=\"/admin/index.php\" aria-label=\"Docs home\" title=\"Docs home\"><span aria-hidden=\"true\">◆</span></a>\n"
        . "</div>\n";
    echo "<aside class=\"offcanvas-xl offcanvas-start doc-rail-sheet\" tabindex=\"-1\" id=\"doc-rail-sheet\" aria-labelledby=\"doc-rail-sheet-title\">\n";
    echo "<div class=\"offcanvas-header\"><h2 class=\"offcanvas-title h6\" id=\"doc-rail-sheet-title\">Folders</h2>"
        . "<button type=\"button\" class=\"btn-close\" data-bs-dismiss=\"offcanvas\" data-bs-target=\"#doc-rail-sheet\" aria-label=\"Close\"></button></div>\n";
    echo "<div class=\"offcanvas-body\">\n" . docsRenderRail($tree, $currentFolderId, $currentDocId) . "</div>\n</aside>\n";
    echo "<div class=\"doc-pane\">\n";
    echo "<button type=\"button\" class=\"btn btn-sm btn-outline-secondary doc-rail-toggle\" data-bs-toggle=\"offcanvas\" data-bs-target=\"#doc-rail-sheet\" aria-controls=\"doc-rail-sheet\">"
        . "<span aria-hidden=\"true\">☰</span> Folders</button>\n";
}

function docsRenderWorkspaceClose(): void
{
    echo "</div>\n</div>\n";
}

// ------------------------------------------------------------ mobile bottom bar + Menu sheet (§4.5)

/** `‹ Back · ⌕ Search · ＋ New · ☰ Menu`; hidden ≥ 768px by CSS. */
function docsRenderBottomBar(int $pending, string $backHref = '/admin/index.php', bool $backDisabled = false, string $newHref = '/admin/doc.php?new=1'): void
{
    $item = static fn(string $icon, string $label): string => '<span class="doc-bb__icon" aria-hidden="true">' . $icon
        . '</span><span class="doc-bb__label">' . $label . '</span>';
    echo "<nav id=\"doc-bottom-bar\" aria-label=\"Quick actions\">\n";
    echo $backDisabled
        ? '<a data-bb="back" role="link" aria-disabled="true">' . $item('‹', 'Back') . "</a>\n"
        : '<a data-bb="back" href="' . docsE($backHref) . '">' . $item('‹', 'Back') . "</a>\n";
    echo '<button type="button" data-bb="search" data-bs-toggle="modal" data-bs-target="#cmdk-modal">' . $item('⌕', 'Search') . "</button>\n";
    echo '<a data-bb="new" href="' . docsE($newHref) . '">' . $item('＋', 'New') . "</a>\n";
    echo '<button type="button" data-bb="menu" data-bs-toggle="offcanvas" data-bs-target="#doc-menu-sheet" aria-controls="doc-menu-sheet"'
        . ' data-pending-dot="' . ($pending > 0 ? '1' : '0') . '"' . ($pending > 0 ? ' aria-label="Menu, ' . $pending . ' proposals pending"' : '') . '>'
        . $item('☰', 'Menu') . "</button>\n";
    echo "</nav>\n";
}

/** The Menu sheet: `Folders` · `Docs · Proposals (n) · Agents · Settings` · skin name · Sign out. */
function docsRenderMenuSheet(string $page, int $pending, string $skin): void
{
    $active = docsNavKeyForPage($page);
    echo "<div class=\"offcanvas offcanvas-bottom\" tabindex=\"-1\" id=\"doc-menu-sheet\" aria-labelledby=\"doc-menu-sheet-title\">\n";
    echo "<div class=\"offcanvas-header\"><h2 class=\"offcanvas-title h6\" id=\"doc-menu-sheet-title\">Menu</h2>"
        . "<button type=\"button\" class=\"btn-close\" data-bs-dismiss=\"offcanvas\" aria-label=\"Close\"></button></div>\n";
    echo "<div class=\"offcanvas-body pt-0\">\n<ul class=\"nav flex-column\">\n";
    echo "<li class=\"nav-item\"><a class=\"nav-link\" href=\"/admin/index.php\" data-menu-nav=\"folders\" data-open-rail>Folders</a></li>\n";
    foreach (docsNavItems() as $item) {
        $on = $item['key'] === $active;
        $badge = $item['key'] === 'proposals' ? ' ' . docsProposalsBadge($pending) : '';
        echo '<li class="nav-item"><a class="nav-link" href="' . $item['href'] . '"' . ($on ? ' aria-current="page"' : '')
            . ' data-menu-nav="' . $item['key'] . '">' . docsE($item['label']) . $badge . "</a></li>\n";
    }
    echo "</ul>\n<hr>\n";
    echo '<p class="doc-muted mb-2" data-menu-skin>Skin: <a href="/admin/settings.php?tab=appearance">' . docsE(docsSkinLabel($skin)) . "</a></p>\n";
    echo '<form method="post" action="/admin/logout.php" class="m-0" data-doc-signout>' . docsCsrfField()
        . "<button type=\"submit\" class=\"btn btn-outline-secondary w-100\">Sign out</button></form>\n";
    echo "</div>\n</div>\n";
}

/**
 * `#cmdk-modal` (§5.10): one Bootstrap modal (sets overlay state), full-screen below 768px,
 * `width: min(640px, calc(100vw - 32px))`. FTS results (Documents) then Actions; `listbox` / `option` ARIA with
 * `aria-activedescendant`. Opened from a folder page or a document, a `This folder | All docs` chip appears
 * (default All docs). shell.js fills the results from GET /api/search.php (debounced 120ms).
 */
function docsRenderCmdk(?int $scopeFolderId = null, string $newFolderQuery = ''): void
{
    echo "<div class=\"modal fade\" id=\"cmdk-modal\" tabindex=\"-1\" aria-labelledby=\"cmdk-title\" aria-hidden=\"true\""
        . ($scopeFolderId !== null ? ' data-scope-folder="' . $scopeFolderId . '"' : '')
        . ' data-new-href="' . docsE($newFolderQuery) . "\">\n"
        . "<div class=\"modal-dialog modal-fullscreen-md-down\"><div class=\"modal-content\">\n"
        . "<div class=\"modal-header\"><h2 class=\"modal-title visually-hidden\" id=\"cmdk-title\">Search</h2>\n"
        . "<input type=\"search\" class=\"form-control\" id=\"cmdk-input\" placeholder=\"Search documents…\" autocomplete=\"off\" role=\"combobox\" aria-expanded=\"false\" aria-controls=\"cmdk-results\" aria-autocomplete=\"list\" aria-label=\"Search documents\">\n"
        . "<button type=\"button\" class=\"btn-close ms-2\" data-bs-dismiss=\"modal\" aria-label=\"Close\"></button></div>\n"
        . "<div class=\"modal-body\">\n";
    if ($scopeFolderId !== null) {
        echo "<div class=\"btn-group doc-segmented cmdk-scope mb-2\" role=\"group\" aria-label=\"Search scope\">"
            . "<input type=\"radio\" class=\"btn-check\" name=\"cmdk-scope\" id=\"cmdk-scope-folder\" value=\"folder\"><label class=\"btn btn-outline-secondary btn-sm\" for=\"cmdk-scope-folder\">This folder</label>"
            . "<input type=\"radio\" class=\"btn-check\" name=\"cmdk-scope\" id=\"cmdk-scope-all\" value=\"all\" checked><label class=\"btn btn-outline-secondary btn-sm\" for=\"cmdk-scope-all\">All docs</label>"
            . "</div>\n";
    }
    echo "<div id=\"cmdk-results\" role=\"listbox\" aria-label=\"Results\"></div>\n"
        . "<p class=\"doc-muted mb-0\" id=\"cmdk-hint\">Type to search titles, text and folders. ↑/↓ move · Enter opens · ⌘/Ctrl+Enter creates.</p></div>\n"
        . "</div></div>\n</div>\n";
}

/** Shared confirm modal (§10): forms with `data-confirm` open it before submitting. */
function docsRenderConfirmModal(): void
{
    echo "<div class=\"modal fade\" id=\"doc-confirm-modal\" tabindex=\"-1\" aria-labelledby=\"doc-confirm-title\" aria-hidden=\"true\">\n"
        . "<div class=\"modal-dialog modal-dialog-centered\"><div class=\"modal-content\">\n"
        . "<div class=\"modal-header\"><h2 class=\"modal-title h5\" id=\"doc-confirm-title\">Are you sure?</h2>\n"
        . "<button type=\"button\" class=\"btn-close\" data-bs-dismiss=\"modal\" aria-label=\"Close\"></button></div>\n"
        . "<div class=\"modal-body\"><p class=\"mb-0\" id=\"doc-confirm-text\"></p></div>\n"
        . "<div class=\"modal-footer\"><button type=\"button\" class=\"btn btn-outline-secondary\" data-bs-dismiss=\"modal\">Cancel</button>\n"
        . "<button type=\"button\" class=\"btn btn-danger\" id=\"doc-confirm-go\">Confirm</button></div>\n"
        . "</div></div>\n</div>\n";
}

/** Companion bubble (§12): only when DOCS_COMPANION_ENABLED; the label comes from DOCS_COMPANION_NAME. */
function docsRenderCompanionBubble(): string
{
    if (!docsCompanionEnabled()) {
        return '';
    }
    $label = docsCompanionLabel();
    return '<a class="doc-companion-bubble" role="button" href="/admin/companion.php" aria-label="' . docsE($label) . '" title="' . docsE($label) . '"'
        . ' data-attention="0" data-companion-expand><span aria-hidden="true">✦</span></a>' . "\n";
}

/** Toast stack (§10): bottom-left, one at a time, 8s, aria-live polite. */
function docsRenderToasts(array $toasts): void
{
    echo "<div id=\"doc-toasts\" class=\"doc-toast-stack\" aria-live=\"polite\" aria-atomic=\"true\">\n";
    $t = $toasts === [] ? null : end($toasts);
    if ($t !== null) {
        echo '<div class="doc-toast" role="status" data-toast>' . '<span class="doc-toast__msg">' . docsE($t['message']) . '</span>';
        if (is_array($t['undo']) && isset($t['undo']['action'])) {
            echo '<form method="post" action="' . docsE((string)$t['undo']['action']) . '" class="d-inline m-0">' . docsCsrfField();
            foreach ((array)($t['undo']['fields'] ?? []) as $name => $value) {
                echo '<input type="hidden" name="' . docsE((string)$name) . '" value="' . docsE((string)$value) . '">';
            }
            echo '<button type="submit" class="btn btn-link btn-sm doc-toast__undo">Undo</button></form>';
        }
        echo '<button type="button" class="btn-close btn-sm ms-1" aria-label="Dismiss" data-toast-close></button>' . "</div>\n";
    }
    echo "</div>\n";
}

/**
 * Close `<main>`, then render toasts, the bottom bar + Menu sheet, the #cmdk-modal shell, the confirm modal,
 * the companion bubble (flagged) and the scripts.
 *
 * Options: chrome (bool, default true), scripts (list of module URLs).
 */
function docsRenderFooter(array $options = []): void
{
    $state = $GLOBALS['__docs_layout'] ?? [];
    $chrome = ($options['chrome'] ?? true) && !empty($state['show_nav']);
    $pending = (int)($state['pending'] ?? 0);
    $page = (string)($state['page'] ?? '');
    echo "</main>\n";
    docsRenderToasts(is_array($state['toasts'] ?? null) ? $state['toasts'] : []);
    if ($chrome) {
        if (!empty($state['bottom_bar'])) {
            docsRenderBottomBar($pending, (string)$state['back_href'], (bool)$state['back_disabled'], (string)$state['new_href']);
        }
        docsRenderMenuSheet($page, $pending, (string)($state['skin'] ?? DOCS_DEFAULT_SKIN));
        $scope = $state['scope_folder_id'] ?? null;
        docsRenderCmdk(is_int($scope) ? $scope : null, (string)($state['new_href'] ?? '/admin/doc.php?new=1'));
        // Exactly one shared drawer (§7) on every signed-in page; without a document it opens on the companion tab.
        require_once __DIR__ . '/workspace.php';
        echo docsRenderDrawer(is_array($state['drawer'] ?? null) ? $state['drawer'] : []);
        echo docsRenderKeyboardHelp();
        if ($page !== 'companion') {
            echo docsRenderCompanionBubble();
        }
    }
    docsRenderConfirmModal();
    echo '<script src="' . DOCS_BOOTSTRAP_JS_SRC . "\"></script>\n";
    echo "<script>\n" . docsShellScript() . "</script>\n";
    $scripts = (array)($options['scripts'] ?? []);
    if ($chrome) {
        array_unshift($scripts, '/assets/js/shell.js?v=' . DOCS_UI_ASSET_VERSION);
        if (docsCompanionEnabled()) {
            $scripts[] = '/assets/js/companion.js?v=' . DOCS_UI_ASSET_VERSION;
        }
    }
    foreach ($scripts as $src) {
        echo '<script type="module" src="' . docsE((string)$src) . "\"></script>\n";
    }
    echo "</body>\n</html>\n";
}

/**
 * Shell behaviour (vanilla JS, no build step):
 * - overlay state: an open-count over Bootstrap show/hidden offcanvas+modal events toggles
 *   body[data-doc-overlay] (§2.2). The rail sheet counts only while it is an overlay (< 1200px);
 * - ⌘/Ctrl+K opens #cmdk-modal (works in inputs); `[` toggles the rail; the folder tree remembers open folders
 *   in localStorage['doc.tree.open'] and the collapsed rail in localStorage['doc.rail'];
 * - Proposals badge + Menu dot polled every 60s from GET /api/list-proposals.php?status=pending (§2.4);
 * - confirm modals for `form[data-confirm]`, copy-link buttons, autosubmit switches, inline `+ Folder` row,
 *   toasts dismiss after 8s, Sign out clears local drafts (§5.6), the bottom bar hides while the keyboard is up.
 */
function docsShellScript(): string
{
    return <<<'JS'
(function () {
  'use strict';
  var body = document.body;
  var openCount = 0;
  function setOverlay() { body.setAttribute('data-doc-overlay', openCount > 0 ? 'open' : 'closed'); }
  function isOverlay(el) {
    return !(el && el.id === 'doc-rail-sheet' && window.matchMedia('(min-width: 1200px)').matches);
  }
  ['show.bs.offcanvas', 'show.bs.modal'].forEach(function (ev) {
    document.addEventListener(ev, function (e) { if (isOverlay(e.target)) { e.target.__docCounted = true; openCount++; setOverlay(); } });
  });
  ['hidden.bs.offcanvas', 'hidden.bs.modal'].forEach(function (ev) {
    document.addEventListener(ev, function (e) {
      if (e.target.__docCounted) { e.target.__docCounted = false; openCount = Math.max(0, openCount - 1); setOverlay(); }
    });
  });
  window.DocsShell = {
    overlayCount: function () { return openCount; },
    context: function () {
      var main = document.getElementById('doc-main');
      try { return JSON.parse(main ? main.getAttribute('data-companion-context') : '{}') || {}; } catch (e) { return {}; }
    },
    setContext: function (patch) {
      var main = document.getElementById('doc-main');
      if (main) { main.setAttribute('data-companion-context', JSON.stringify(Object.assign(window.DocsShell.context(), patch || {}))); }
    }
  };
  function bs() { return window.bootstrap; }
  function typing(el) { return el && (/^(TEXTAREA|INPUT|SELECT)$/.test(el.tagName) || el.isContentEditable); }

  var cmdk = document.getElementById('cmdk-modal');
  if (cmdk) {
    cmdk.addEventListener('shown.bs.modal', function () { var i = document.getElementById('cmdk-input'); if (i) { i.focus(); } });
  }
  var railSheet = document.getElementById('doc-rail-sheet');
  var workspace = document.getElementById('doc-workspace');
  try { if (workspace && localStorage.getItem('doc.rail') === 'collapsed') { workspace.setAttribute('data-rail', 'collapsed'); } } catch (e) {}
  function toggleRail() {
    if (!railSheet) { return; }
    if (workspace && window.matchMedia('(min-width: 1200px)').matches) {
      var next = workspace.getAttribute('data-rail') === 'collapsed' ? 'expanded' : 'collapsed';
      workspace.setAttribute('data-rail', next);
      try { localStorage.setItem('doc.rail', next); } catch (err) {}
    } else if (bs()) { bs().Offcanvas.getOrCreateInstance(railSheet).toggle(); }
  }
  document.querySelectorAll('[data-rail-strip]').forEach(function (b) { b.addEventListener('click', toggleRail); });
  document.addEventListener('keydown', function (e) {
    if ((e.metaKey || e.ctrlKey) && (e.key === 'k' || e.key === 'K')) {
      if (cmdk && bs()) { e.preventDefault(); bs().Modal.getOrCreateInstance(cmdk).show(); }
      return;
    }
    if (e.key === '[' && !e.metaKey && !e.ctrlKey && !e.altKey && !typing(document.activeElement)) { toggleRail(); }
  });

  // Folder tree: chevron toggles, open set persisted; the open item's ancestors stay expanded (server-rendered).
  var openSet = [];
  try { openSet = JSON.parse(localStorage.getItem('doc.tree.open') || '[]') || []; } catch (e) { openSet = []; }
  function setFolder(btn, open) {
    var id = btn.getAttribute('data-toggle-folder');
    var panel = document.getElementById(btn.getAttribute('aria-controls'));
    var li = btn.closest('.doc-tree__item');
    var link = li ? li.querySelector('.doc-tree-folder') : null;
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (link) { link.setAttribute('aria-expanded', open ? 'true' : 'false'); }
    if (panel) { panel.hidden = !open; }
    var i = openSet.indexOf(id);
    if (open && i < 0) { openSet.push(id); }
    if (!open && i >= 0) { openSet.splice(i, 1); }
  }
  document.querySelectorAll('[data-toggle-folder]').forEach(function (btn) {
    if (btn.getAttribute('data-pinned') !== '1' && openSet.indexOf(btn.getAttribute('data-toggle-folder')) >= 0) { setFolder(btn, true); }
    btn.addEventListener('click', function () {
      setFolder(btn, btn.getAttribute('aria-expanded') !== 'true');
      try { localStorage.setItem('doc.tree.open', JSON.stringify(openSet)); } catch (e) {}
    });
  });
  document.querySelectorAll('[data-open-rail]').forEach(function (a) {
    a.addEventListener('click', function (e) {
      if (!railSheet || !bs()) { return; }
      e.preventDefault();
      var menu = document.getElementById('doc-menu-sheet');
      var showRail = function () { bs().Offcanvas.getOrCreateInstance(railSheet).show(); };
      if (menu && menu.classList.contains('show')) {
        menu.addEventListener('hidden.bs.offcanvas', function once() { menu.removeEventListener('hidden.bs.offcanvas', once); showRail(); });
        bs().Offcanvas.getOrCreateInstance(menu).hide();
      } else { showRail(); }
    });
  });

  // Confirm modals (§10).
  var pending = null;
  var confirmModal = document.getElementById('doc-confirm-modal');
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (form.matches('[data-doc-signout]')) {
      try { Object.keys(localStorage).forEach(function (k) { if (k.indexOf('doc.draft.') === 0) { localStorage.removeItem(k); } }); } catch (err) {}
    }
    if (!form.hasAttribute('data-confirm') || form.dataset.confirmed === '1' || !confirmModal || !bs()) { return; }
    e.preventDefault();
    pending = form;
    document.getElementById('doc-confirm-text').textContent = form.getAttribute('data-confirm');
    document.getElementById('doc-confirm-go').textContent = form.getAttribute('data-confirm-label') || 'Confirm';
    bs().Modal.getOrCreateInstance(confirmModal).show();
  });
  var go = document.getElementById('doc-confirm-go');
  if (go) { go.addEventListener('click', function () { if (pending) { pending.dataset.confirmed = '1'; pending.submit(); } }); }

  document.querySelectorAll('[data-autosubmit]').forEach(function (el) {
    el.addEventListener('change', function () { el.form.submit(); });
  });
  document.querySelectorAll('[data-copy-link]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var url = window.location.origin + btn.getAttribute('data-copy-link');
      var label = btn.textContent;
      var done = function () { btn.textContent = 'Copied'; setTimeout(function () { btn.textContent = label; }, 1500); };
      if (navigator.clipboard) { navigator.clipboard.writeText(url).then(done, function () { window.prompt('Copy link', url); }); }
      else { window.prompt('Copy link', url); }
    });
  });

  // Inline `+ Folder` row (§4.3): Enter saves (native submit), Esc cancels.
  var newRow = document.getElementById('doc-new-folder-row');
  document.querySelectorAll('[data-new-folder]').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      if (!newRow) { return; }
      e.preventDefault();
      newRow.hidden = false;
      var input = newRow.querySelector('input[name="name"]');
      if (input) { input.focus(); }
    });
  });
  if (newRow) {
    newRow.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { e.preventDefault(); newRow.hidden = true; var i = newRow.querySelector('input[name="name"]'); if (i) { i.value = ''; } }
    });
  }

  // Toasts: one at a time, 8s.
  document.querySelectorAll('[data-toast]').forEach(function (t) {
    var close = function () { if (t.parentNode) { t.parentNode.removeChild(t); } };
    var timer = setTimeout(close, 8000);
    t.addEventListener('focusin', function () { clearTimeout(timer); });
    var x = t.querySelector('[data-toast-close]');
    if (x) { x.addEventListener('click', close); }
  });

  // Proposals badge + Menu dot (§2.4), polled every 60s. Hidden at 0, never "0".
  function applyCount(n) {
    n = Math.max(0, parseInt(n, 10) || 0);
    document.querySelectorAll('[data-proposals-badge]').forEach(function (b) {
      b.textContent = n > 0 ? String(n) : '';
      b.hidden = n === 0;
      if (n > 0) { b.setAttribute('aria-label', n + ' pending'); } else { b.removeAttribute('aria-label'); }
    });
    document.querySelectorAll('[data-bb="menu"]').forEach(function (m) { m.setAttribute('data-pending-dot', n > 0 ? '1' : '0'); });
  }
  function poll() {
    if (!document.querySelector('[data-proposals-badge]') || !window.fetch) { return; }
    fetch('/api/list-proposals.php?status=pending&limit=500', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) { if (j && j.meta && typeof j.meta.count !== 'undefined') { applyCount(j.meta.count); } })
      .catch(function () {});
  }
  setInterval(poll, 60000);

  // Companion bubble: ⤢ carries the context (§12).
  document.querySelectorAll('[data-companion-expand]').forEach(function (a) {
    a.addEventListener('click', function () { a.href = '/admin/companion.php?ctx=' + encodeURIComponent(JSON.stringify(window.DocsShell.context())); });
  });

  // Bottom bar hides while the on-screen keyboard is up (§4.5).
  var bar = document.getElementById('doc-bottom-bar');
  if (bar && window.visualViewport) {
    window.visualViewport.addEventListener('resize', function () {
      bar.setAttribute('data-keyboard', typing(document.activeElement) && window.visualViewport.height < window.innerHeight * 0.75 ? '1' : '0');
    });
  }
})();
JS;
}

// ------------------------------------------------------------ Docs home / folder page data (§4.3, §4.4)

/** Display names + account types for a set of user ids. @return array<int, array{name:string,agent:bool}> */
function docsUserLabels(array $ids, PDO $db): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
    if ($ids === []) {
        return [];
    }
    $stmt = $db->prepare('SELECT id, display_name, username, account_type FROM users WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $stmt->execute($ids);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['id']] = ['name' => (string)($r['display_name'] !== '' ? $r['display_name'] : $r['username']), 'agent' => $r['account_type'] === 'agent'];
    }
    return $out;
}

/** Open (unresolved) comment counts per live document. @return array<int,int> */
function docsOpenCommentCounts(array $docIds, PDO $db): array
{
    $docIds = array_values(array_unique(array_map('intval', $docIds)));
    if ($docIds === []) {
        return [];
    }
    $stmt = $db->prepare('SELECT document_id, COUNT(*) AS n FROM document_comments WHERE resolved_at IS NULL AND document_id IN ('
        . implode(',', array_fill(0, count($docIds), '?')) . ') GROUP BY document_id');
    $stmt->execute($docIds);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['document_id']] = (int)$r['n'];
    }
    return $out;
}

/** Trashed documents, newest trash first. @return list<array<string,mixed>> */
function docsListTrash(PDO $db): array
{
    return $db->query(
        'SELECT d.id, d.title, d.slug, d.trashed_at, f.directory_path AS folder_path FROM documents d
         JOIN folders f ON f.id = d.folder_id WHERE d.trashed_at IS NOT NULL ORDER BY d.trashed_at DESC, d.id DESC'
    )->fetchAll(PDO::FETCH_ASSOC);
}

/** Subfolders + documents (trashed included) that block a folder delete (§4.1). */
function docsFolderBlockers(int $folderId, PDO $db): array
{
    $c = $db->prepare('SELECT COUNT(*) FROM folders WHERE parent_id = :id');
    $c->execute([':id' => $folderId]);
    $d = $db->prepare('SELECT COUNT(*) FROM documents WHERE folder_id = :id');
    $d->execute([':id' => $folderId]);
    return ['folders' => (int)$c->fetchColumn(), 'documents' => (int)$d->fetchColumn()];
}

/** `Docs / Handbook / Ops` breadcrumb for a folder (the last crumb is the current page). */
function docsRenderBreadcrumb(array $tree, ?int $folderId, ?string $tail = null): string
{
    $chain = array_reverse(docsFolderAncestry($tree, $folderId));
    $items = ['<li class="breadcrumb-item"><a href="/admin/index.php">Docs</a></li>'];
    foreach ($chain as $i => $fid) {
        $last = $tail === null && $i === count($chain) - 1;
        $name = docsE($tree['folders'][$fid]['name']);
        $items[] = $last
            ? '<li class="breadcrumb-item active" aria-current="page">' . $name . '</li>'
            : '<li class="breadcrumb-item"><a href="/admin/index.php?folder=' . $fid . '">' . $name . '</a></li>';
    }
    if ($tail !== null) {
        $items[] = '<li class="breadcrumb-item active" aria-current="page">' . docsE($tail) . '</li>';
    }
    return '<nav aria-label="Breadcrumb"><ol class="breadcrumb doc-breadcrumb">' . implode('', $items) . "</ol></nav>\n";
}

/** Render a 404 inside the shell (signed-in pages) and stop. */
function docsRenderNotFoundPage(array $user, string $page, string $message = 'That page does not exist.'): void
{
    docsPageStatus(404);
    docsRenderHeader('Not found', $page, $user, ['context' => ['page' => in_array($page, DOCS_CONTEXT_PAGES, true) ? $page : null]]);
    echo "<div class=\"doc-page\"><div class=\"page-header\"><div><h1 class=\"page-header__title\">Not found</h1>\n"
        . '<p class="page-header__subtitle">' . docsE($message) . "</p></div></div>\n"
        . "<p><a href=\"/admin/index.php\">Back to Docs</a></p></div>\n";
    docsRenderFooter();
}
