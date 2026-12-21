<?php
// Sanctum Docs - document workspace HTML (P5-2): View, Edit, Contents, helper row, the shared drawer's Comments and
// History panels, the `.doc-diff` component, the Share / Move modals, the View `⋯` menu, the History compare page
// data and the /admin/export.php download route. Contract: docs/VISUAL-SPEC.md §5, §6.6, §7, §11.1, §14.
//
// Everything here is server-rendered HTML; the vanilla ES modules under /assets/js/ only fetch fragments
// (doc.php?partial=…) and call the JSON API. There is one Markdown renderer (docsRenderMarkdown) and no client parser.

require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/revisions.php';
require_once __DIR__ . '/comments.php';
require_once __DIR__ . '/markdown_render.php';
require_once __DIR__ . '/sharing.php';
require_once __DIR__ . '/export.php';
require_once __DIR__ . '/rate_limit.php';

/** Edit modes (§5.3). `split` exists only at ≥ 1200px; the client rewrites it to `write` below. */
const DOCS_EDIT_MODES = ['write', 'split', 'preview'];
/** Split stops auto-rendering above this many UTF-8 bytes (§5.3 rule 5). */
const DOCS_SPLIT_MAX_BYTES = 204800;
/** Unchanged runs longer than this collapse in `.doc-diff` (§6.6). */
const DOCS_DIFF_COLLAPSE = 3;
/** Heading ids in View and Preview share this prefix (render-markdown.php uses the same). */
const DOCS_VIEW_ID_PREFIX = 'h-';
/** Change note max length (§5.6). */
const DOCS_CHANGE_NOTE_MAX = 200;

/**
 * The helper row (§5.4, L5): exactly 7 insert-only buttons, in this order. [data-insert, label, aria-label, title].
 * MUST NOT gain an eighth button, a dropdown, an overflow menu or a second row.
 */
const DOCS_HELPER_BUTTONS = [
    ['heading', 'H', 'Heading', 'Heading (## at line start)'],
    ['bold', 'B', 'Bold', 'Bold (⌘/Ctrl+B)'],
    ['italic', 'I', 'Italic', 'Italic (⌘/Ctrl+I)'],
    ['link', 'Link', 'Link', 'Link'],
    ['image', 'Image', 'Image', 'Image (upload, paste or drop)'],
    ['code', 'Code', 'Code', 'Code'],
    ['table', 'Table', 'Table', 'Table'],
];

/** `write|split|preview` or null. */
function docsNormalizeEditMode(mixed $mode): ?string
{
    return is_string($mode) && in_array($mode, DOCS_EDIT_MODES, true) ? $mode : null;
}

// ------------------------------------------------------------------ small data helpers

/** Display name of a user for a viewer: `You` for the viewer, else display name / username, plus the agent flag. */
function docsPersonLabel(int $userId, int $viewerId, PDO $db): array
{
    $l = docsUserLabels([$userId], $db)[$userId] ?? ['name' => '—', 'agent' => false];
    if ($userId === $viewerId) {
        $l['name'] = 'You';
    }
    return $l;
}

/** Name of another user holding an unexpired lease, or null (own or lapsed leases show nothing, §5.7). */
function docsLeaseHolderName(array $doc, int $viewerId, PDO $db): ?string
{
    $lease = $doc['lease'] ?? [];
    if (empty($lease['active']) || !isset($lease['locked_by']) || (int)$lease['locked_by'] === $viewerId) {
        return null;
    }
    return docsUserLabels([(int)$lease['locked_by']], $db)[(int)$lease['locked_by']]['name'] ?? 'Someone';
}

/** Pending proposals for one document (the View banner, §6.5). */
function docsPendingProposalCountForDoc(int $docId, PDO $db): int
{
    try {
        $stmt = $db->prepare("SELECT COUNT(*) FROM proposals WHERE status = 'pending' AND document_id = :d");
        $stmt->execute([':d' => $docId]);
        return (int)$stmt->fetchColumn();
    } catch (Throwable) {
        return 0;
    }
}

/** Active share link state for a document row (token set and unexpired), or null. */
function docsActiveShare(array $row): ?array
{
    $token = $row['share_token'] ?? null;
    if (!is_string($token) || $token === '') {
        return null;
    }
    $exp = $row['share_expires_at'] ?? null;
    if ($exp !== null && (string)$exp <= docsUtcNow()) {
        return null;
    }
    return ['url' => docsShareUrl($token), 'expires_at' => $exp];
}

/** Open comment count for one document. */
function docsOpenCommentCount(int $docId, PDO $db): int
{
    return docsOpenCommentCounts([$docId], $db)[$docId] ?? 0;
}

// ------------------------------------------------------------------ Contents (§5.2, L6)

/**
 * Body headings h1–h3 (the title is not a heading) with the ids the renderer assigns.
 *
 * @return list<array{level:int,text:string,id:string}>
 */
function docsContentsEntries(string $bodyMd): array
{
    return array_values(array_filter(
        docsExtractMarkdownToc($bodyMd, ['mode' => 'admin', 'id_prefix' => DOCS_VIEW_ID_PREFIX]),
        static fn(array $h): bool => $h['level'] <= 3
    ));
}

/** Contents shows only for ≥ 3 headings. */
function docsShowContents(array $entries): bool
{
    return count($entries) >= 3;
}

/** The one list both surfaces use: `a[data-heading-id]`; h2 indents 12px, h3 24px (CSS). */
function docsRenderContentsList(array $entries): string
{
    $html = '<ol class="doc-contents__list">';
    foreach ($entries as $h) {
        $html .= '<li class="doc-contents__l' . (int)$h['level'] . '"><a href="#' . docsE($h['id']) . '" data-heading-id="' . docsE($h['id']) . '"'
            . ' data-heading-index="' . docsE((string)($h['index'] ?? '')) . '">' . docsE($h['text']) . '</a></li>';
    }
    return $html . '</ol>';
}

/** Sticky `nav#doc-contents` column (≥ 1400px in View / Preview; hidden by CSS elsewhere). */
function docsRenderContentsColumn(array $entries, bool $show = true): string
{
    return '<nav id="doc-contents" class="doc-contents" aria-label="Contents"' . ($show ? '' : ' hidden') . '>'
        . '<p class="doc-contents__head" aria-hidden="true">CONTENTS</p>' . docsRenderContentsList($entries) . "</nav>\n";
}

/** `Contents ▾` popover (a Bootstrap dropdown: non-modal, never touches the overlay state). */
function docsRenderContentsButton(array $entries, bool $show = true): string
{
    return '<div class="dropdown doc-contents-popover"' . ($show ? '' : ' hidden') . '>'
        . '<button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" id="doc-contents-btn" data-bs-toggle="dropdown"'
        . ' data-bs-auto-close="true" aria-expanded="false">Contents</button>'
        . '<div class="dropdown-menu doc-contents-menu" aria-labelledby="doc-contents-btn">' . docsRenderContentsList($entries) . "</div></div>\n";
}

// ------------------------------------------------------------------ Diff block (§6.6)

/**
 * `.doc-diff` from docsComputeLineDiff() ops. Hunk headers read `Lines 4–9`; runs of more than 3 unchanged lines
 * collapse to `⋯ n unchanged lines` (one line of context stays beside each change); each line carries a gutter glyph
 * (CSS), a rail, a colour and a visually-hidden `added:` / `removed:` prefix.
 *
 * @param list<array{op:string,old_line:?int,new_line:?int,text:string}> $ops
 * @param array{old:string,new:string}|null $title title change rendered as a `− Old` / `+ New` pair first
 */
function docsDiffHtml(array $ops, ?array $title = null, string $label = 'Changes'): string
{
    $out = '<div class="doc-diff" role="group" aria-label="' . docsE($label) . '">';
    if ($title !== null && $title['old'] !== $title['new']) {
        $out .= '<div class="doc-diff__hunk">Title</div>'
            . docsDiffLineHtml('del', $title['old'] === '' ? 'Untitled' : $title['old'])
            . docsDiffLineHtml('add', $title['new'] === '' ? 'Untitled' : $title['new']);
    }
    $changed = array_keys(array_filter($ops, static fn(array $o): bool => $o['op'] !== 'ctx'));
    if ($changed === []) {
        return $out . '<p class="doc-diff__empty">No changes to the text.</p></div>';
    }
    // Visible = every change, plus ctx lines inside short runs or right next to a change.
    $n = count($ops);
    $visible = array_fill(0, $n, false);
    $i = 0;
    while ($i < $n) {
        if ($ops[$i]['op'] !== 'ctx') {
            $visible[$i] = true;
            $i++;
            continue;
        }
        $start = $i;
        while ($i < $n && $ops[$i]['op'] === 'ctx') {
            $i++;
        }
        $len = $i - $start;
        $leading = $start === 0;
        $trailing = $i === $n;
        if ($len <= DOCS_DIFF_COLLAPSE && !$leading && !$trailing) {
            for ($k = $start; $k < $i; $k++) {
                $visible[$k] = true;
            }
            continue;
        }
        if (!$leading) {
            $visible[$start] = true;          // context after the previous change
        }
        if (!$trailing) {
            $visible[$i - 1] = true;          // context before the next change
        }
        if ($len <= DOCS_DIFF_COLLAPSE) {     // short leading/trailing runs stay whole
            for ($k = $start; $k < $i; $k++) {
                $visible[$k] = true;
            }
        }
    }
    $i = 0;
    while ($i < $n) {
        if (!$visible[$i]) {
            $start = $i;
            while ($i < $n && !$visible[$i]) {
                $i++;
            }
            $hidden = $i - $start;
            $out .= '<div class="doc-diff__skip">⋯ ' . $hidden . ' unchanged line' . ($hidden === 1 ? '' : 's') . '</div>';
            continue;
        }
        $start = $i;
        while ($i < $n && $visible[$i]) {
            $i++;
        }
        $hunk = array_slice($ops, $start, $i - $start);
        $out .= '<div class="doc-diff__hunk">' . docsE(docsDiffHunkLabel($hunk)) . '</div>';
        foreach ($hunk as $op) {
            $out .= docsDiffLineHtml($op['op'], $op['text']);
        }
    }
    return $out . '</div>';
}

/** `Lines 4–9` (new-side numbers; old-side when a hunk only removes) or `Line 4`. */
function docsDiffHunkLabel(array $hunk): string
{
    $nums = array_values(array_filter(array_column($hunk, 'new_line'), static fn($v): bool => $v !== null));
    if ($nums === []) {
        $nums = array_values(array_filter(array_column($hunk, 'old_line'), static fn($v): bool => $v !== null));
    }
    $a = min($nums);
    $b = max($nums);
    return $a === $b ? 'Line ' . $a : 'Lines ' . $a . '–' . $b;
}

function docsDiffLineHtml(string $op, string $text): string
{
    $sr = match ($op) {
        'add' => '<span class="visually-hidden">added: </span>',
        'del' => '<span class="visually-hidden">removed: </span>',
        default => '',
    };
    return '<div class="doc-diff__line" data-op="' . docsE($op) . '">' . $sr . docsE($text) . '</div>';
}

/** Diff of revision $version → the current version (the History tab). */
function docsRevisionToCurrentDiffHtml(array $doc, int $version, PDO $db): string
{
    $d = docsDiffRevisions((int)$doc['id'], $version, (int)$doc['version'], $db);
    return docsDiffHtml($d['ops'], ['old' => (string)$d['from_title'], 'new' => (string)$d['to_title']], 'v' . $version . ' to v' . $doc['version']);
}

// ------------------------------------------------------------------ Helper row + mode control (§5.3, §5.4)

function docsRenderHelperRow(): string
{
    $html = '<div id="doc-helper-row" class="doc-helper-row" role="toolbar" aria-label="Markdown">';
    foreach (DOCS_HELPER_BUTTONS as [$insert, $label, $aria, $title]) {
        $html .= '<button type="button" class="doc-helper" data-insert="' . $insert . '" aria-label="' . $aria . '" title="' . docsE($title) . '">'
            . '<span aria-hidden="true">' . $label . '</span></button>';
    }
    return $html . "</div>\n";
}

/** `Write | Split | Preview` segments; the Split segment hides below 1200px (CSS + JS `hidden`). */
function docsRenderModeControl(string $mode): string
{
    $html = '<div class="doc-mode-group" role="group" aria-label="Editor mode" aria-keyshortcuts="Control+E Meta+E">';
    foreach (DOCS_EDIT_MODES as $m) {
        $html .= '<button type="button" class="doc-mode" data-mode="' . $m . '" aria-pressed="' . ($m === $mode ? 'true' : 'false') . '">' . ucfirst($m) . '</button>';
    }
    return $html . '</div>';
}

// ------------------------------------------------------------------ Drawer (§7): exactly one, exactly 3 tabs

/**
 * `#doc-drawer.offcanvas.offcanvas-end` with exactly 3 tabs: Comments · History · {DOCS_COMPANION_NAME}.
 * $doc null = a page without a document: Comments and History are aria-disabled and the drawer opens on the companion
 * tab. The companion tab is aria-disabled with "Companion is off" while DOCS_COMPANION_ENABLED is false.
 *
 * @param array{doc?:?array,edit?:bool,comments_html?:string,history_html?:string} $opts
 */
function docsRenderDrawer(array $opts = []): string
{
    $doc = $opts['doc'] ?? null;
    $edit = (bool)($opts['edit'] ?? false);
    $companionOn = docsCompanionEnabled();
    $name = docsCompanionName();
    $start = $doc !== null ? 'comments' : 'companion';
    $tabs = [
        'comments' => ['Comments', $doc === null],
        'history' => ['History', $doc === null],
        'companion' => [$name, !$companionOn],
    ];
    $html = '<div class="offcanvas offcanvas-end" tabindex="-1" id="doc-drawer" aria-labelledby="doc-drawer-title" data-drawer-tab="' . $start . '"'
        . ($doc !== null ? ' data-doc-id="' . (int)$doc['id'] . '" data-doc-version="' . (int)$doc['version'] . '"' : '')
        . ' data-drawer-edit="' . ($edit ? '1' : '0') . '">' . "\n";
    $html .= '<div class="offcanvas-header doc-drawer__header"><h2 class="visually-hidden" id="doc-drawer-title">Document panel</h2>'
        . '<div class="doc-drawer__tabs" role="tablist" aria-label="Document panel">';
    foreach ($tabs as $key => [$label, $disabled]) {
        $on = $key === $start;
        $html .= '<button type="button" role="tab" class="doc-drawer__tab" id="doc-tab-' . $key . '" data-tab="' . $key . '"'
            . ' aria-controls="doc-panel-' . $key . '" aria-selected="' . ($on ? 'true' : 'false') . '" tabindex="' . ($on ? '0' : '-1') . '"'
            . ($disabled ? ' aria-disabled="true"' : '')
            . ($key === 'companion' && !$companionOn ? ' title="Companion is off"' : '')
            . '>' . docsE($label) . '</button>';
    }
    $html .= '</div><button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button></div>' . "\n";
    $html .= '<div class="offcanvas-body doc-drawer__body">' . "\n";
    $html .= '<section role="tabpanel" class="doc-drawer__panel" id="doc-panel-comments" data-panel="comments" aria-labelledby="doc-tab-comments"' . ($start === 'comments' ? '' : ' hidden') . '>'
        . ($doc !== null ? (string)($opts['comments_html'] ?? '') : '<p class="doc-empty">Open a document to see its comments.</p>') . "</section>\n";
    $html .= '<section role="tabpanel" class="doc-drawer__panel" id="doc-panel-history" data-panel="history" aria-labelledby="doc-tab-history" hidden>'
        . ($doc !== null ? (string)($opts['history_html'] ?? '') : '<p class="doc-empty">Open a document to see its history.</p>') . "</section>\n";
    $html .= '<section role="tabpanel" class="doc-drawer__panel" id="doc-panel-companion" data-panel="companion" aria-labelledby="doc-tab-companion"' . ($start === 'companion' ? '' : ' hidden') . '>'
        . docsRenderCompanionPanel($companionOn)
        . "</section>\n";
    return $html . "</div>\n</div>\n";
}

/**
 * Companion tab body (§7.4, §12): the chat mount (booted by companion.js) plus `⤢ Expand`; on the fullscreen page
 * itself only a pointer (that page already is the chat). The disabled copy is the only fixed "Companion" string.
 */
function docsRenderCompanionPanel(bool $on): string
{
    if (!$on) {
        return '<p class="doc-empty" data-companion-off>Companion is off.</p>';
    }
    if ((string)($GLOBALS['__docs_layout']['page'] ?? '') === 'companion') {
        return '<p class="doc-muted">' . docsE(docsCompanionLabel()) . ' is open on this page.</p>';
    }
    return '<div class="doc-companion-mount" data-companion-mount data-companion-mode="drawer" data-companion-name="' . docsE(docsCompanionName()) . '"></div>'
        . '<p class="doc-companion-expand"><a href="/admin/companion.php" data-companion-expand>⤢ Expand</a></p>';
}

// ------------------------------------------------------------------ Comments panel (§7.2)

/** Comments tab body: composer, open comments newest first, `Resolved (n)`, author-only Delete. */
function docsRenderCommentsPanel(array $doc, array $viewer, PDO $db): string
{
    $docId = (int)$doc['id'];
    $all = docsListComments($docId, true, true, true, $db);
    $people = docsUserLabels(array_column($all, 'author_user_id'), $db);
    $open = array_values(array_filter($all, static fn(array $c): bool => $c['resolved_at'] === null));
    $resolved = array_values(array_filter($all, static fn(array $c): bool => $c['resolved_at'] !== null));
    $html = '<div class="doc-comments" data-open-count="' . count($open) . '">' . "\n";
    if (($doc['trashed_at'] ?? null) === null) {
        $html .= '<form class="doc-comment-composer" id="doc-comment-form" data-comment-form>'
            . '<label class="visually-hidden" for="doc-comment-body">Add a comment</label>'
            . '<textarea class="form-control" id="doc-comment-body" name="body_md" rows="3" placeholder="Add a comment…" maxlength="' . DOCS_MAX_COMMENT_LENGTH . '"></textarea>'
            . '<div class="doc-comment-composer__row"><span class="doc-muted small">⌘/Ctrl+Enter</span>'
            . '<button type="submit" class="btn btn-primary btn-sm" aria-keyshortcuts="Control+Enter Meta+Enter">Comment</button></div></form>' . "\n";
    }
    if ($open === []) {
        $html .= '<p class="doc-empty" data-comments-empty>No comments yet.</p>' . "\n";
    }
    foreach ($open as $c) {
        $html .= docsRenderComment($c, $people, (int)$viewer['id']);
    }
    if ($resolved !== []) {
        $html .= '<details class="doc-comments-resolved"><summary>Resolved (' . count($resolved) . ')</summary>' . "\n";
        foreach ($resolved as $c) {
            $html .= docsRenderComment($c, $people, (int)$viewer['id']);
        }
        $html .= "</details>\n";
    }
    return $html . "</div>\n";
}

/** `article.doc-comment[data-comment-id][data-resolved]`. The body comes from the server renderer (no hydration). */
function docsRenderComment(array $c, array $people, int $viewerId): string
{
    $resolved = $c['resolved_at'] !== null;
    $who = $people[(int)$c['author_user_id']] ?? ['name' => (string)($c['author_username'] ?? '—'), 'agent' => false];
    $mine = (int)$c['author_user_id'] === $viewerId;
    return '<article class="doc-comment" data-comment-id="' . (int)$c['id'] . '" data-resolved="' . ($resolved ? '1' : '0') . '">'
        . '<header class="doc-comment__head"><span class="doc-comment__author">' . docsE($who['name']) . '</span>'
        . ($who['agent'] ? docsAgentChip() : '') . ' <span class="doc-comment__time">' . docsTimeTag($c['created_at']) . '</span></header>'
        . '<div class="doc-comment__body doc-article">' . (string)($c['html'] ?? docsRenderMarkdown((string)$c['body_md'], ['mode' => 'admin', 'id_prefix' => 'c-'])) . '</div>'
        . '<div class="doc-comment__actions">'
        . ($resolved
            ? '<button type="button" class="btn btn-link btn-sm" data-comment-action="reopen">Reopen</button>'
            : '<button type="button" class="btn btn-link btn-sm" data-comment-action="resolve">Resolve</button>')
        . ($mine ? '<button type="button" class="btn btn-link btn-sm doc-danger-link" data-comment-action="delete">Delete</button>' : '')
        . "</div></article>\n";
}

// ------------------------------------------------------------------ History panel (§7.3)

/** History tab: versions newest first (`v16 · You · 12 min ago`, note, `Current`), then the selected diff. */
function docsRenderHistoryPanel(array $doc, array $viewer, PDO $db, bool $edit = false): string
{
    $revisions = docsListRevisions((int)$doc['id'], 200, 0, false, $db);
    $people = docsUserLabels(array_column($revisions, 'created_by'), $db);
    $html = '<div class="doc-history" data-current-version="' . (int)$doc['version'] . '">' . "\n"
        . '<ol class="doc-history__list">' . "\n";
    foreach ($revisions as $r) {
        $v = (int)$r['version'];
        $who = $people[(int)$r['created_by']] ?? ['name' => '—', 'agent' => false];
        $name = (int)$r['created_by'] === (int)$viewer['id'] ? 'You' : $who['name'];
        $current = $v === (int)$doc['version'];
        $html .= '<li><button type="button" class="doc-history__item" data-version="' . $v . '" aria-pressed="false">'
            . '<span class="doc-history__line">v' . $v . ' · ' . docsE($name) . ($who['agent'] ? docsAgentChip() : '') . ' · ' . docsE(docsRelativeTime($r['created_at'])) . '</span>'
            . ($current ? ' <span class="doc-current-badge">Current</span>' : '')
            . ((string)$r['change_summary'] !== '' ? '<span class="doc-history__note">“' . docsE($r['change_summary']) . '”</span>' : '')
            . "</button></li>\n";
    }
    $html .= "</ol>\n" . '<div class="doc-history__detail" id="doc-history-detail" aria-live="polite">'
        . '<p class="doc-muted mb-0">Select a version to compare it with the current one.</p></div>' . "\n";
    return $html . "</div>\n";
}

/**
 * The selected version → current: `.doc-diff`, `Restore as v{n+1}` (View only; never for the current version) and
 * `⤢ Full diff`. Restore is a CSRF form post (no confirm; Undo toast) and is never disabled by lease state.
 */
function docsRenderHistoryDetail(array $doc, int $version, PDO $db, bool $edit = false): string
{
    $current = (int)$doc['version'];
    $html = '<div class="doc-history__compare" data-version="' . $version . '">'
        . '<p class="doc-history__caption">v' . $version . ' → v' . $current . ' (current)</p>'
        . docsRevisionToCurrentDiffHtml($doc, $version, $db)
        . '<div class="doc-history__actions">';
    if (!$edit && $version !== $current && ($doc['trashed_at'] ?? null) === null) {
        $html .= '<form method="post" action="/admin/doc.php?id=' . (int)$doc['id'] . '" class="doc-inline-form" data-restore-form>' . docsCsrfField()
            . '<input type="hidden" name="action" value="restore_revision">'
            . '<input type="hidden" name="version" value="' . $version . '">'
            . '<input type="hidden" name="expected_version" value="' . $current . '">'
            . '<button type="submit" class="btn btn-outline-secondary btn-sm" data-restore-version="' . $version . '">Restore as v' . ($current + 1) . '</button></form>';
    }
    $html .= '<a class="btn btn-link btn-sm" href="/admin/history.php?doc=' . (int)$doc['id'] . '&amp;a=' . $version . '&amp;b=' . $current . '">⤢ Full diff</a>';
    return $html . "</div></div>\n";
}

/** The 409 sentence: `{actor} saved v{n}, {ago}.` */
function docsConflictSentence(array $doc, int $viewerId, PDO $db): string
{
    $who = docsPersonLabel((int)$doc['updated_by_user_id'], $viewerId, $db);
    return $who['name'] . ' saved v' . (int)$doc['version'] . ', ' . docsRelativeTime($doc['updated_at']) . '.';
}

/** 409 `Review changes`: the live version → your unsaved text (read-only, in the History tab). */
function docsRenderConflictDiff(array $doc, string $mineTitle, string $mineBody, PDO $db): string
{
    $row = docsFetchDocumentRow((int)$doc['id'], $db);
    $ops = docsComputeLineDiff((string)($row['body_md'] ?? ''), $mineBody);
    return '<div class="doc-history__compare" data-conflict="1"><p class="doc-history__caption">v' . (int)$doc['version'] . ' → your unsaved text</p>'
        . docsDiffHtml($ops, ['old' => (string)$doc['title'], 'new' => trim($mineTitle) === '' ? 'Untitled' : trim($mineTitle)], 'v' . (int)$doc['version'] . ' to your unsaved text')
        . "</div>\n";
}

// ------------------------------------------------------------------ Fragments for the drawer (doc.php?partial=…)

/**
 * Return an HTML fragment for doc.php?partial=… or null when the name is unknown.
 *   comments                       Comments tab body
 *   history[&edit=1]               History tab body
 *   history-diff&v=N[&edit=1]      one version → current
 *   conflict-banner                the 409 sentence (text)
 *   conflict-diff (POST title, body_md)  live version → unsaved text
 */
function docsWorkspacePartial(string $name, array $doc, array $viewer, array $in, PDO $db): ?string
{
    $edit = ($in['edit'] ?? '') === '1';
    switch ($name) {
        case 'comments':
            return docsRenderCommentsPanel($doc, $viewer, $db);
        case 'history':
            return docsRenderHistoryPanel($doc, $viewer, $db, $edit);
        case 'history-diff':
            $v = isset($in['v']) && ctype_digit((string)$in['v']) ? (int)$in['v'] : 0;
            if ($v < 1 || docsGetRevision((int)$doc['id'], $v, $db) === null) {
                return '<p class="doc-empty">That version does not exist.</p>';
            }
            return docsRenderHistoryDetail($doc, $v, $db, $edit);
        case 'conflict-banner':
            return docsE(docsConflictSentence($doc, (int)$viewer['id'], $db));
        case 'conflict-diff':
            return docsRenderConflictDiff($doc, (string)($in['title'] ?? ''), is_string($in['body_md'] ?? null) ? $in['body_md'] : '', $db);
        default:
            return null;
    }
}

// ------------------------------------------------------------------ View header pieces (§5.1, §5.9, §11.1)

/** View `⋯` (§5.9, L11): Download .md · Export PDF · Export DOCX (one-way) · divider · Move… · Move to Trash. */
function docsRenderDocMenu(array $doc): string
{
    $id = (int)$doc['id'];
    return '<div class="dropdown doc-doc-menu">'
        . '<button type="button" class="btn btn-sm btn-outline-secondary" id="doc-more-btn" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More actions" title="More actions">⋯</button>'
        . '<ul class="dropdown-menu dropdown-menu-end" aria-labelledby="doc-more-btn">'
        . '<li><a class="dropdown-item" href="/admin/export.php?doc=' . $id . '&amp;format=md" data-menu="md">Download .md</a></li>'
        . '<li><button type="button" class="dropdown-item" data-menu="pdf">Export PDF</button></li>'
        . '<li><a class="dropdown-item" href="/admin/export.php?doc=' . $id . '&amp;format=docx" data-menu="docx">Export DOCX (one-way)</a></li>'
        . '<li><hr class="dropdown-divider"></li>'
        . '<li><button type="button" class="dropdown-item" data-menu="move" data-bs-toggle="modal" data-bs-target="#doc-move-modal">Move…</button></li>'
        . '<li><form method="post" action="/admin/index.php" class="m-0">' . docsCsrfField()
        . '<input type="hidden" name="action" value="trash_document"><input type="hidden" name="document_id" value="' . $id . '">'
        . '<button type="submit" class="dropdown-item" data-menu="trash">Move to Trash</button></form></li>'
        . "</ul></div>\n";
}

/** Share modal (§11.1): one link per document; Never / 7 days / 30 days + Create, or URL + Copy + expiry + Turn off. */
function docsRenderShareModal(array $doc, ?array $share): string
{
    $id = (int)$doc['id'];
    $expiry = $share === null ? '' : ($share['expires_at'] === null ? 'Never expires' : 'Expires ' . docsShortDate($share['expires_at']));
    return '<div class="modal fade" id="doc-share-modal" tabindex="-1" aria-labelledby="doc-share-title" aria-hidden="true" data-doc-id="' . $id . '" data-shared="' . ($share === null ? '0' : '1') . '">'
        . '<div class="modal-dialog modal-dialog-centered"><div class="modal-content">'
        . '<div class="modal-header"><h2 class="modal-title h5" id="doc-share-title">Share</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
        . '<div class="modal-body">'
        . '<p class="doc-muted">Anyone with the link sees the current version. Comments are never shared.</p>'
        . '<div data-share-create' . ($share === null ? '' : ' hidden') . '>'
        . '<fieldset class="mb-3"><legend class="form-label fs-6">Expires</legend><div class="btn-group doc-segmented" role="group" aria-label="Expires">'
        . '<input type="radio" class="btn-check" name="share_expiry" id="share-exp-never" value="" checked><label class="btn btn-outline-secondary btn-sm" for="share-exp-never">Never</label>'
        . '<input type="radio" class="btn-check" name="share_expiry" id="share-exp-7" value="168"><label class="btn btn-outline-secondary btn-sm" for="share-exp-7">7 days</label>'
        . '<input type="radio" class="btn-check" name="share_expiry" id="share-exp-30" value="720"><label class="btn btn-outline-secondary btn-sm" for="share-exp-30">30 days</label>'
        . '</div></fieldset>'
        . '<button type="button" class="btn btn-primary" data-share-action="create">Create link</button></div>'
        . '<div data-share-live' . ($share === null ? ' hidden' : '') . '>'
        . '<label class="form-label" for="doc-share-url">Link</label>'
        . '<div class="doc-share-url-row"><input type="text" class="form-control" id="doc-share-url" readonly value="' . docsE($share['url'] ?? '') . '" data-share-path="' . docsE($share['url'] ?? '') . '">'
        . '<button type="button" class="btn btn-primary" data-share-action="copy">Copy link</button></div>'
        . '<p class="doc-muted mt-2 mb-2" data-share-expiry>' . docsE($expiry) . '</p>'
        . '<button type="button" class="btn btn-link doc-danger-link px-0" data-share-action="off">Turn off link</button>'
        . '<div class="doc-share-confirm" data-share-confirm hidden><span>Turn off this link? It stops working right away.</span>'
        . '<button type="button" class="btn btn-danger btn-sm" data-share-action="off-confirm">Turn off</button>'
        . '<button type="button" class="btn btn-outline-secondary btn-sm" data-share-action="off-cancel">Cancel</button></div>'
        . '</div><p class="doc-field-error mt-2 mb-0" data-share-error hidden></p>'
        . "</div></div></div></div>\n";
}

/** Move modal: a folder tree picker (radios) and primary `Move here` (a CSRF form post). */
function docsRenderMoveModal(array $tree, array $doc): string
{
    $html = '<div class="modal fade" id="doc-move-modal" tabindex="-1" aria-labelledby="doc-move-title" aria-hidden="true">'
        . '<div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><form class="modal-content" method="post" action="/admin/doc.php?id=' . (int)$doc['id'] . '">'
        . docsCsrfField() . '<input type="hidden" name="action" value="move_document"><input type="hidden" name="expected_version" value="' . (int)$doc['version'] . '">'
        . '<div class="modal-header"><h2 class="modal-title h5" id="doc-move-title">Move “' . docsE($doc['title'] !== '' ? $doc['title'] : 'Untitled') . '”</h2>'
        . '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
        . '<div class="modal-body"><fieldset><legend class="visually-hidden">Folder</legend><ul class="doc-move-tree">'
        . docsRenderMoveLevel($tree, 0, (int)$doc['folder_id'], 0) . '</ul></fieldset></div>'
        . '<div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>'
        . '<button type="submit" class="btn btn-primary">Move here</button></div></form></div></div>' . "\n";
    return $html;
}

function docsRenderMoveLevel(array $tree, int $parent, int $currentFolder, int $depth): string
{
    $html = '';
    foreach ($tree['children'][$parent] ?? [] as $fid) {
        $f = $tree['folders'][$fid];
        $html .= '<li style="--doc-tree-depth:' . $depth . '"><label class="doc-move-tree__row"><input type="radio" class="form-check-input" name="folder_id" value="' . $fid . '"'
            . ($fid === $currentFolder ? ' checked' : '') . '> <span class="doc-wrap">' . docsE($f['name']) . '</span> <span class="doc-path">' . docsE($f['directory_path']) . '</span></label></li>'
            . docsRenderMoveLevel($tree, $fid, $currentFolder, $depth + 1);
    }
    return $html;
}

/** `?` keyboard cheat-sheet (§14). Every shortcut decorates a visible control. */
function docsRenderKeyboardHelp(): string
{
    $rows = [
        'Global' => [['⌘/Ctrl K', 'Search'], ['/', 'Companion'], ['?', 'This list'], ['[', 'Toggle folders'], ['N', 'New document here'], ['G then D', 'Docs home'], ['G then P', 'Proposals']],
        'View' => [['E', 'Edit'], ['C', 'Comments'], ['H', 'History']],
        'Edit' => [['⌘/Ctrl S', 'Save'], ['⌘/Ctrl E', 'Next mode'], ['⌘/Ctrl B / I', 'Bold / italic'], ['Tab', 'Two spaces'], ['Esc', 'Leave the text area']],
        'Comments' => [['⌘/Ctrl Enter', 'Post']],
        'Proposals' => [['J / K', 'Next / previous card'], ['A', 'Accept'], ['E', 'Edit & Accept'], ['R', 'Reject']],
    ];
    $html = '<div class="modal fade" id="doc-keys-modal" tabindex="-1" aria-labelledby="doc-keys-title" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">'
        . '<div class="modal-header"><h2 class="modal-title h5" id="doc-keys-title">Keyboard shortcuts</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body">';
    foreach ($rows as $group => $items) {
        $html .= '<h3 class="h6 mt-2">' . $group . '</h3><dl class="doc-keys">';
        foreach ($items as [$k, $what]) {
            $html .= '<dt><kbd class="doc-kbd">' . docsE($k) . '</kbd></dt><dd>' . docsE($what) . '</dd>';
        }
        $html .= '</dl>';
    }
    return $html . "</div></div></div></div>\n";
}

// ------------------------------------------------------------------ POST actions on doc.php (PRG)

/**
 * `restore_revision` (History `Restore as v{n+1}`; Undo restores the prior version as a new version) and
 * `move_document` (Move modal). Returns the redirect target; outcome messages go through docsFlash().
 */
function docsHandleDocPost(int $docId, array $user, array $post, PDO $db): string
{
    $back = '/admin/doc.php?id=' . $docId;
    if (!docsVerifyCsrf(is_string($post['csrf_token'] ?? null) ? $post['csrf_token'] : null)) {
        docsFlash('danger', 'Your session expired. Please try again.');
        return $back;
    }
    try {
        $doc = docsRequireDocument($docId, true, $db);
        $expected = isset($post['expected_version']) && ctype_digit((string)$post['expected_version']) ? (int)$post['expected_version'] : $doc['version'];
        switch ((string)($post['action'] ?? '')) {
            case 'restore_revision':
                docsRequireCanonicalWriteIn($user, [$doc['folder_id']], $db);
                $version = isset($post['version']) && ctype_digit((string)$post['version']) ? (int)$post['version'] : 0;
                $new = docsRestoreRevision($docId, $version, (int)$user['id'], $expected, $db);
                docsAuditLog($user['id'], 'document.revision_restore', 'document', $docId, ['restored_version' => $version, 'version' => $new['version'], 'via' => 'admin'], null, $db);
                docsFlash('success', 'Restored v' . $version . ' as v' . $new['version'] . '.', ['action' => $back, 'fields' => [
                    'action' => 'restore_revision', 'version' => $doc['version'], 'expected_version' => $new['version'],
                ]]);
                break;
            case 'move_document':
                $folderId = isset($post['folder_id']) && ctype_digit((string)$post['folder_id']) ? (int)$post['folder_id'] : 0;
                $folder = docsRequireFolder($folderId, $db);
                docsRequireCanonicalWriteIn($user, [$doc['folder_id'], $folder['id']], $db);
                if ($folder['id'] === $doc['folder_id']) {
                    docsFlash('info', 'Already in ' . $folder['directory_path'] . '.');
                    break;
                }
                $new = docsUpdateDocument($docId, ['expected_version' => $expected, 'folder_id' => $folder['id'], 'change_summary' => 'Moved to ' . $folder['directory_path']], (int)$user['id'], $db);
                docsAuditLog($user['id'], 'document.update', 'document', $docId, ['version' => $new['version'], 'folder_id' => $folder['id'], 'via' => 'admin'], null, $db);
                docsFlash('success', 'Moved to ' . $folder['directory_path'] . '.');
                break;
            default:
                throw new InvalidArgumentException('Unknown action.');
        }
    } catch (DocsConflictException $e) {
        docsFlash('danger', $e->errorCode === 'document.version_conflict'
            ? 'This document changed since you opened it. Nothing was changed; review History and try again.'
            : $e->getMessage());
    } catch (DocsDomainException | InvalidArgumentException $e) {
        docsFlash('danger', $e->getMessage());
    }
    return $back;
}

// ------------------------------------------------------------------ /admin/export.php (§5.9)

/**
 * The HTML download route: session auth (handled by the page), the same helpers and limits as the JSON API.
 *
 * @return array{status:int,headers:array<string,string>,body:string}
 */
function docsAdminExportResponse(PDO $db, array $user, array $query): array
{
    $text = static fn(int $status, string $msg): array => [
        'status' => $status,
        'headers' => ['Content-Type' => 'text/plain; charset=utf-8'],
        'body' => $msg . "\n",
    ];
    $id = isset($query['doc']) && ctype_digit((string)$query['doc']) ? (int)$query['doc'] : 0;
    $format = is_string($query['format'] ?? null) ? strtolower($query['format']) : '';
    if (!in_array($format, DOCS_EXPORT_FORMATS, true)) {
        return $text(400, 'Unknown export format. Use md or docx.');
    }
    try {
        docsRequireUserHourlyLimit($db, 'export', (int)$user['id'], 30);
        $out = docsExportDocument($db, $id, $format);
    } catch (DocsRateLimitedException) {
        return $text(429, 'Too many exports. Try again later.');
    } catch (DocsNotFoundException) {
        return $text(404, 'That document does not exist.');
    } catch (DocsConflictException) {
        return $text(409, 'That document is in the Trash. Restore it to export.');
    }
    docsAuditLog((int)$user['id'], 'document.export', 'document', $id, ['format' => $format, 'bytes' => strlen($out['body']), 'via' => 'admin'], null, $db);
    return [
        'status' => 200,
        'headers' => [
            'Content-Type' => $out['content_type'],
            'Content-Disposition' => 'attachment; filename="' . $out['filename'] . '"',
            'Content-Length' => (string)strlen($out['body']),
            'X-Content-Type-Options' => 'nosniff',
        ],
        'body' => $out['body'],
    ];
}

// ------------------------------------------------------------------ History compare page (§7.3)

/**
 * history.php data: revisions newest first, the chosen A/B pair (defaults: A = previous, B = current), and the diff.
 *
 * @return array{revisions:list<array>,a:int,b:int,diff:array}
 */
function docsHistoryCompare(array $doc, array $query, PDO $db): array
{
    $revisions = docsListRevisions((int)$doc['id'], 200, 0, false, $db);
    $versions = array_map(static fn(array $r): int => (int)$r['version'], $revisions);
    $current = (int)$doc['version'];
    $pick = static function (mixed $v, int $fallback) use ($versions): int {
        return is_string($v) && ctype_digit($v) && in_array((int)$v, $versions, true) ? (int)$v : $fallback;
    };
    $b = $pick($query['b'] ?? null, $current);
    $a = $pick($query['a'] ?? null, $versions[1] ?? $current);
    return ['revisions' => $revisions, 'a' => $a, 'b' => $b, 'diff' => docsDiffRevisions((int)$doc['id'], $a, $b, $db)];
}

// ------------------------------------------------------------------ View / Edit context

/** Script modules for the document pages (vanilla ES modules, no build step). */
function docsWorkspaceScripts(string $page): array
{
    $v = '?v=' . DOCS_UI_ASSET_VERSION;
    return match ($page) {
        'view' => ['/assets/js/view.js' . $v],
        'edit' => ['/assets/js/editor.js' . $v],
        default => [],
    };
}

// ------------------------------------------------------------------ View (§5.1)

/**
 * The View page body (inside the workspace pane): header (breadcrumb · Contents ▾ · 💬 n · ⧉ · Share · ⋯ · Edit),
 * banners (trash, lease, proposals, draft), `article#doc-view` with the server-rendered body, the Contents column
 * (≥ 1400px, ≥ 3 headings), the quote-on-select button and the Share / Move modals.
 */
function docsRenderDocView(array $doc, string $bodyMd, array $user, array $tree, PDO $db): string
{
    $id = (int)$doc['id'];
    $viewerId = (int)$user['id'];
    $trashed = $doc['trashed_at'] !== null;
    $title = $doc['title'] !== '' ? $doc['title'] : 'Untitled';
    $by = docsPersonLabel((int)$doc['updated_by_user_id'], $viewerId, $db);
    $holder = $trashed ? null : docsLeaseHolderName($doc, $viewerId, $db);
    $proposals = $trashed ? 0 : docsPendingProposalCountForDoc($id, $db);
    $comments = docsOpenCommentCount($id, $db);
    $entries = docsContentsEntries($bodyMd);
    $showContents = docsShowContents($entries);
    $row = docsFetchDocumentRow($id, $db) ?? [];

    $html = '<div class="doc-view-layout" data-has-contents="' . ($showContents ? '1' : '0') . '">' . "\n";
    if ($showContents) {
        $html .= docsRenderContentsColumn($entries);
    }
    $html .= '<div class="doc-measure doc-view-col">' . "\n" . '<div class="doc-view-head">' . docsRenderBreadcrumb($tree, $doc['folder_id'])
        . '<div class="doc-view-actions" role="group" aria-label="Document actions">';
    if ($showContents) {
        $html .= docsRenderContentsButton($entries);
    }
    $html .= '<button type="button" class="btn btn-sm btn-outline-secondary" id="doc-comments-btn" data-drawer-open="comments"'
        . ' aria-label="' . $comments . ' open comment' . ($comments === 1 ? '' : 's') . '" title="Comments (C)"' . ($comments > 0 ? '' : ' hidden') . '>'
        . '<span aria-hidden="true">💬</span> <span data-comment-count>' . $comments . '</span></button>'
        . '<button type="button" class="btn btn-sm btn-outline-secondary" id="doc-drawer-btn" data-drawer-open="last" aria-label="Comments and history" title="Comments and history">'
        . '<span aria-hidden="true">⧉</span></button>';
    if (!$trashed) {
        $editHref = '/admin/doc.php?id=' . $id . '&mode=split' . ($holder !== null ? '&force=1' : '');
        $html .= '<button type="button" class="btn btn-sm btn-outline-secondary" id="doc-share-btn" data-bs-toggle="modal" data-bs-target="#doc-share-modal">Share</button>'
            . docsRenderDocMenu($doc)
            . '<a class="btn btn-sm ' . ($holder !== null ? 'btn-outline-primary' : 'btn-primary') . '" id="doc-edit-btn" href="' . docsE($editHref) . '" data-edit-link'
            . ' aria-keyshortcuts="E" title="Edit (E)">' . ($holder !== null ? 'Edit anyway' : 'Edit') . '</a>';
    }
    $html .= "</div></div>\n";

    if ($trashed) {
        $html .= '<div class="doc-banner" id="doc-trash-banner"><span>In Trash</span>'
            . '<form method="post" action="/admin/index.php" class="doc-inline-form">' . docsCsrfField()
            . '<input type="hidden" name="action" value="restore_document"><input type="hidden" name="document_id" value="' . $id . '">'
            . '<button type="submit" class="btn btn-sm btn-outline-secondary">Restore</button></form></div>' . "\n";
    }
    if ($holder !== null) {
        $html .= '<div class="doc-banner doc-banner--lease" id="doc-lease-banner">' . docsE($holder) . " is editing</div>\n";
    }
    if ($proposals > 0) {
        $html .= '<div class="doc-banner" id="doc-proposals-banner"><a href="/admin/proposals.php?doc=' . $id . '">' . $proposals . ' proposal' . ($proposals === 1 ? '' : 's')
            . ' for this doc → Review</a></div>' . "\n";
    }
    if (!$trashed) {
        $html .= '<div class="doc-banner doc-banner--draft" id="doc-draft-banner" hidden><span>Unsaved draft from <span data-draft-time></span></span>'
            . '<a class="btn btn-sm btn-outline-secondary" data-draft-restore href="' . docsE('/admin/doc.php?id=' . $id . '&mode=split&draft=1') . '">Restore draft</a>'
            . '<button type="button" class="btn btn-sm btn-link" data-draft-discard>Discard</button></div>' . "\n";
    }

    $html .= '<article id="doc-view" data-doc-id="' . $id . '" data-version="' . (int)$doc['version'] . '" data-folder-id="' . (int)$doc['folder_id'] . '"'
        . ' data-user-id="' . $viewerId . '" data-trashed="' . ($trashed ? '1' : '0') . '">' . "\n"
        . '<h1 id="doc-title" class="page-header__title doc-wrap">' . docsE($title) . "</h1>\n"
        . '<p class="doc-meta">Updated ' . docsTimeTag($doc['updated_at']) . ' by ' . docsE($by['name']) . ($by['agent'] ? docsAgentChip() : '')
        . ' · <button type="button" class="doc-version-link" data-drawer-open="history" title="History (H)">v' . (int)$doc['version'] . "</button></p>\n"
        . '<div class="doc-article" id="doc-view-body">' . "\n" . docsRenderMarkdown($bodyMd, ['mode' => 'admin', 'id_prefix' => DOCS_VIEW_ID_PREFIX]) . "\n</div>\n"
        . "</article>\n</div>\n</div>\n";
    $html .= '<button type="button" class="btn btn-sm btn-primary doc-quote-btn" id="doc-quote-btn" hidden><span aria-hidden="true">💬</span> Comment</button>' . "\n";
    if (!$trashed) {
        $html .= docsRenderShareModal($doc, docsActiveShare($row)) . docsRenderMoveModal($tree, $doc);
    }
    return $html;
}

// ------------------------------------------------------------------ Edit (§5.3–§5.8)

/**
 * The Edit form. $doc null = a new document (the first Save creates v1 in $folder). $mode is the server's best
 * guess (`split` by default); the client applies localStorage['doc.editMode'] and the 1200px rule.
 */
function docsRenderDocEditor(?array $doc, string $bodyMd, array $folder, string $mode, array $user, array $tree, array $opts = []): string
{
    $isNew = $doc === null;
    $uid = (int)$user['id'];
    $title = $isNew ? (string)($opts['title'] ?? '') : (string)$doc['title'];
    $draftKey = 'doc.draft.' . $uid . '.' . ($isNew ? 'new.' . (int)$folder['id'] : (int)$doc['id']);
    // Edit & Accept (§6.3): the proposal is loaded as an unsaved draft; Save reads `Save & Accept`.
    $review = !$isNew && is_array($opts['review'] ?? null) ? $opts['review'] : null;
    if ($review !== null) {
        $bodyMd = (string)$review['body_md'];
        $title = $review['title'] !== null ? (string)$review['title'] : $title;
        $draftKey .= '.p' . (int)$review['id'];
    }
    $entries = docsContentsEntries($bodyMd);
    $show = docsShowContents($entries);
    $words = preg_match_all('/\S+/u', $bodyMd);

    $html = '<form id="doc-editor" class="doc-editor" data-doc-id="' . ($isNew ? '' : (int)$doc['id']) . '" data-version="' . ($isNew ? 0 : (int)$doc['version']) . '"'
        . ' data-folder-id="' . (int)$folder['id'] . '" data-user-id="' . $uid . '" data-mode="' . docsE($mode) . '"'
        . ' data-force-lease="' . (!empty($opts['force']) ? '1' : '0') . '" data-draft-key="' . docsE($draftKey) . '"'
        . ' data-split-max="' . DOCS_SPLIT_MAX_BYTES . '"'
        . ($review !== null ? ' data-proposal-id="' . (int)$review['id'] . '" data-proposal-agent="' . docsE($review['agent']) . '" data-proposal-noun="' . docsE($review['noun']) . '"'
            . ' data-proposal-summary="' . docsE($review['summary']) . '"' : '')
        . ' novalidate autocomplete="off">' . "\n";
    $html .= docsRenderBreadcrumb($tree, (int)$folder['id'], $isNew ? 'New document' : ($title !== '' ? $title : 'Untitled'));
    $html .= '<div class="doc-editor__head">'
        . '<div class="doc-editor__titlebar">'
        . '<label class="visually-hidden" for="doc-title-input">Title</label>'
        . '<input type="text" class="form-control doc-title-input" id="doc-title-input" name="title" value="' . docsE($title) . '" placeholder="Untitled" maxlength="' . DOCS_MAX_TITLE_LENGTH . '"' . ($isNew ? ' autofocus' : '') . '>'
        . '</div>'
        . '<div class="doc-editor__bar">' . docsRenderModeControl($mode)
        . '<span id="doc-save-state" class="doc-save-state" role="status" aria-live="polite">' . ($isNew || $review !== null ? 'Unsaved changes' : 'Saved') . '</span>'
        . '<div class="doc-editor__actions">'
        . '<label class="visually-hidden" for="doc-change-note">Change note</label>'
        . '<input type="text" class="form-control form-control-sm" id="doc-change-note" name="change_note" maxlength="' . DOCS_CHANGE_NOTE_MAX . '" placeholder="Describe change (optional)">'
        . '<button type="button" class="btn btn-outline-secondary btn-sm" data-editor-action="done">Done</button>'
        . '<button type="submit" class="btn btn-primary btn-sm" data-editor-action="save" aria-keyshortcuts="Control+S Meta+S" title="Save (⌘/Ctrl+S)">' . ($review !== null ? 'Save &amp; Accept' : 'Save') . '</button>'
        . "</div></div></div>\n";
    if ($review !== null) {
        require_once __DIR__ . '/proposals_ui.php';
        $html .= docsRenderReviewBanner($review);
    }
    $html .= '<div class="doc-banner doc-banner--conflict" id="doc-conflict-banner" role="alert" hidden>'
        . '<span><span class="doc-warn-glyph" aria-hidden="true">⚠</span> This document changed while you were editing — <span data-conflict-text></span></span>'
        . '<span class="doc-banner__actions"><button type="button" class="btn btn-sm btn-outline-secondary" data-conflict-review>Review changes</button>'
        . '<button type="button" class="btn btn-sm btn-outline-secondary" data-conflict-keep>Keep mine &amp; save as v<span data-conflict-next></span></button></span></div>' . "\n";
    $html .= '<div class="doc-banner doc-banner--draft" id="doc-draft-banner" hidden><span>Unsaved draft from <span data-draft-time></span></span>'
        . '<span class="doc-banner__actions"><button type="button" class="btn btn-sm btn-outline-secondary" data-draft-restore>Restore draft</button>'
        . '<button type="button" class="btn btn-sm btn-link" data-draft-discard>Discard</button></span></div>' . "\n";
    $html .= '<div class="doc-editor__toolbar">' . docsRenderHelperRow() . docsRenderContentsButton($entries, $show) . "</div>\n";
    $html .= '<div class="doc-editor__panes">' . "\n"
        . '<div class="doc-editor__source"><label class="visually-hidden" for="doc-body">Markdown source</label>'
        . '<textarea id="doc-body" name="body_md" class="doc-source" spellcheck="true" autocapitalize="sentences" wrap="soft">' . docsE($bodyMd) . "</textarea></div>\n"
        . '<div class="doc-editor__preview">'
        . '<button type="button" class="btn btn-sm btn-outline-secondary doc-refresh-preview" data-refresh-preview hidden>Refresh preview</button>'
        . '<div class="doc-preview-layout">' . docsRenderContentsColumn($entries, $show)
        . '<article id="doc-preview" class="doc-article" aria-label="Preview">' . docsRenderMarkdown($bodyMd, ['mode' => 'admin', 'id_prefix' => DOCS_VIEW_ID_PREFIX]) . '</article>'
        . "</div></div>\n</div>\n";
    $html .= '<p id="doc-status" class="doc-status">Ln 1, Col 1 · ' . number_format((int)$words) . " words</p>\n";
    $html .= '<input type="file" accept="image/png,image/jpeg,image/gif,image/webp" class="visually-hidden" tabindex="-1" aria-hidden="true" data-image-input>' . "\n";
    return $html . "</form>\n";
}
