<?php
// Sanctum Docs - the document workspace (VISUAL-SPEC §5): View and Edit share this route.
//   ?id={id}                                  View (trashed: "In Trash · Restore", no Edit)
//   ?id={id}&mode=write|split|preview         Edit (form#doc-editor); `&force=1` = Edit anyway (takes the lease)
//   ?id={id}&mode=…&proposal={pid}            Edit & Accept (§6.3): the pending proposal as an unsaved draft, `Save & Accept`
//   ?new=1&folder={id}&mode=…[&title=…]       Edit a document that does not exist yet; the first Save creates v1
//   ?id={id}&partial=comments|history|history-diff|conflict-banner|conflict-diff   drawer fragments (HTML)
//   POST action=restore_revision|move_document (CSRF, PRG with an Undo toast)
// All rendering lives in public/includes/workspace.php; the only Markdown renderer is docsRenderMarkdown().
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/workspace.php';

$user = docsRequirePage();
$db = docsGetDb();
$id = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

// ------------------------------------------------------------------ drawer fragments
if (isset($_GET['partial'])) {
    $doc = $id > 0 ? docsGetDocument($id, true, $db) : null;
    if (docsIsPost() && !docsVerifyCsrf(is_string($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null) ? $_SERVER['HTTP_X_CSRF_TOKEN'] : (is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null))) {
        docsPageStatus(403);
        echo '<p class="doc-empty">Your session expired. Reload the page.</p>';
        return;
    }
    $html = $doc === null ? null : docsWorkspacePartial((string)$_GET['partial'], $doc, $user, docsIsPost() ? $_POST + $_GET : $_GET, $db);
    if ($html === null) {
        docsPageStatus(404);
        echo '<p class="doc-empty">Not found.</p>';
        return;
    }
    echo $html;
    return;
}

// ------------------------------------------------------------------ POST actions (PRG)
if (docsIsPost()) {
    docsRedirect(docsHandleDocPost($id, $user, $_POST, $db), 303);
    return;
}

$tree = docsFolderTree($db);
$mode = docsNormalizeEditMode($_GET['mode'] ?? null);

// ------------------------------------------------------------------ Edit a new document
if (isset($_GET['new'])) {
    $folderId = isset($_GET['folder']) && ctype_digit((string)$_GET['folder']) ? (int)$_GET['folder'] : null;
    $folder = $folderId !== null ? docsGetFolder($folderId, $db) : docsEnsureUnfiledFolder($db);
    if ($folder === null) {
        docsRenderNotFoundPage($user, 'doc', 'That folder does not exist.');
        return;
    }
    $mode = $mode ?? 'split';
    $prefill = is_string($_GET['title'] ?? null) ? mb_substr(trim($_GET['title']), 0, DOCS_MAX_TITLE_LENGTH) : '';
    docsRenderHeader('New document', 'doc', $user, [
        'db' => $db,
        'doc_mode' => 'edit',
        'folder_id' => $folder['id'],
        'context' => ['page' => 'doc', 'folder_path' => $folder['directory_path'], 'mode' => $mode],
        'back_href' => '/admin/index.php?folder=' . $folder['id'],
        'new_href' => '/admin/doc.php?new=1&folder=' . $folder['id'],
        'body_class' => 'doc-app--edit',
    ]);
    docsRenderWorkspaceOpen($tree, $folder['id']);
    echo docsRenderDocEditor(null, '', $folder, $mode, $user, $tree, ['title' => $prefill]);
    docsRenderWorkspaceClose();
    docsRenderFooter(['scripts' => docsWorkspaceScripts('edit')]);
    return;
}

// ------------------------------------------------------------------ View / Edit an existing document
$row = $id > 0 ? docsFetchDocumentRow($id, $db) : null;
if ($row === null) {
    docsRenderNotFoundPage($user, 'doc', 'That document does not exist.');
    return;
}
$doc = docsShapeDocument($row);
$trashed = $doc['trashed_at'] !== null;
$title = $doc['title'] !== '' ? $doc['title'] : 'Untitled';
$edit = $mode !== null && !$trashed;
$review = null;
if ($edit && isset($_GET['proposal'])) {
    require_once __DIR__ . '/../includes/proposals_ui.php';
    $review = docsEditAcceptProposal($_GET['proposal'], $doc['id'], $db);
}
$drawer = [
    'doc' => $doc,
    'edit' => $edit,
    'comments_html' => docsRenderCommentsPanel($doc, $user, $db),
    'history_html' => docsRenderHistoryPanel($doc, $user, $db, $edit),
];

docsRenderHeader($title, 'doc', $user, [
    'db' => $db,
    'doc_mode' => $edit ? 'edit' : 'view',
    'folder_id' => $doc['folder_id'],
    'context' => ['page' => 'doc', 'doc_id' => $doc['id'], 'doc_version' => $doc['version'], 'folder_path' => $doc['folder_path'], 'mode' => $edit ? $mode : 'view',
        'focused_proposal_id' => $review['id'] ?? null],
    'back_href' => '/admin/index.php?folder=' . $doc['folder_id'],
    'new_href' => '/admin/doc.php?new=1&folder=' . $doc['folder_id'],
    'drawer' => $drawer,
    'body_class' => $edit ? 'doc-app--edit' : 'doc-app--view',
]);
docsRenderWorkspaceOpen($tree, $doc['folder_id'], $trashed ? null : $doc['id']);
if ($edit) {
    $folder = docsGetFolder($doc['folder_id'], $db) ?? ['id' => $doc['folder_id'], 'directory_path' => (string)$doc['folder_path']];
    echo docsRenderDocEditor($doc, (string)$row['body_md'], $folder, $mode, $user, $tree, ['force' => ($_GET['force'] ?? '') === '1', 'review' => $review]);
} else {
    echo docsRenderDocView($doc, (string)$row['body_md'], $user, $tree, $db);
}
docsRenderWorkspaceClose();
docsRenderFooter(['scripts' => docsWorkspaceScripts($edit ? 'edit' : 'view')]);
