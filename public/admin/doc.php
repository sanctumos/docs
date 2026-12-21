<?php
// Sanctum Docs - document route (VISUAL-SPEC §5). P5-1 ships a readable View stub so `/admin/doc.php` is not a 404:
// breadcrumb, h1#doc-title, the meta line and the body through the one server renderer (docsRenderMarkdown).
// The editor (Write | Split | Preview), drawer, Contents, Share and ⋯ menu are P5-2; there is no second editor here.
//   ?id={id}                 View (trashed documents show "In Trash · Restore" and no Edit)
//   ?new=1&folder={id}       placeholder for the P5-2 Edit route (no row is created)
require_once __DIR__ . '/../includes/layout.php';

$user = docsRequirePage();
$db = docsGetDb();
$tree = docsFolderTree($db);

if (isset($_GET['new'])) {
    $folderId = isset($_GET['folder']) && ctype_digit((string)$_GET['folder']) ? (int)$_GET['folder'] : null;
    $folder = $folderId !== null ? docsGetFolder($folderId, $db) : docsEnsureUnfiledFolder($db);
    if ($folder === null) {
        docsRenderNotFoundPage($user, 'doc', 'That folder does not exist.');
        return;
    }
    docsRenderHeader('New document', 'doc', $user, [
        'db' => $db,
        'doc_mode' => 'edit',
        'context' => ['page' => 'doc', 'folder_path' => $folder['directory_path'], 'mode' => 'write'],
        'back_href' => '/admin/index.php?folder=' . $folder['id'],
        'new_href' => '/admin/doc.php?new=1&folder=' . $folder['id'],
    ]);
    docsRenderWorkspaceOpen($tree, $folder['id']);
    echo '<div class="doc-measure">' . docsRenderBreadcrumb($tree, $folder['id'], 'New document');
    echo '<div class="page-header"><div><h1 class="page-header__title">New document</h1>'
        . '<p class="page-header__subtitle">In ' . docsE($folder['directory_path']) . "</p></div></div>\n";
    echo '<p class="doc-muted" data-editor-pending>The editor arrives with the document workspace. Nothing has been created.</p>'
        . '<p><a href="/admin/index.php?folder=' . (int)$folder['id'] . '">Back to ' . docsE($folder['name']) . "</a></p></div>\n";
    docsRenderWorkspaceClose();
    docsRenderFooter();
    return;
}

$id = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
$row = $id > 0 ? docsFetchDocumentRow($id, $db) : null;
if ($row === null) {
    docsRenderNotFoundPage($user, 'doc', 'That document does not exist.');
    return;
}
$doc = docsShapeDocument($row);
$trashed = $doc['trashed_at'] !== null;
$by = docsUserLabels([$doc['updated_by_user_id']], $db)[$doc['updated_by_user_id']] ?? ['name' => '—', 'agent' => false];
$byName = $doc['updated_by_user_id'] === (int)$user['id'] ? 'You' : $by['name'];
$title = $doc['title'] !== '' ? $doc['title'] : 'Untitled';

docsRenderHeader($title, 'doc', $user, [
    'db' => $db,
    'doc_mode' => 'view',
    'context' => ['page' => 'doc', 'doc_id' => $doc['id'], 'doc_version' => $doc['version'], 'folder_path' => $doc['folder_path'], 'mode' => 'view'],
    'back_href' => '/admin/index.php?folder=' . $doc['folder_id'],
    'new_href' => '/admin/doc.php?new=1&folder=' . $doc['folder_id'],
]);
docsRenderWorkspaceOpen($tree, $doc['folder_id'], $trashed ? null : $doc['id']);
?>
<div class="doc-measure">
  <?= docsRenderBreadcrumb($tree, $doc['folder_id']) ?>
  <?php if ($trashed): ?>
    <div class="doc-banner" id="doc-trash-banner">
      <span>In Trash</span>
      <form method="post" action="/admin/index.php" class="doc-inline-form">
        <?= docsCsrfField() ?>
        <input type="hidden" name="action" value="restore_document">
        <input type="hidden" name="document_id" value="<?= (int)$doc['id'] ?>">
        <button type="submit" class="btn btn-sm btn-outline-secondary">Restore</button>
      </form>
    </div>
  <?php endif; ?>
  <article id="doc-view" data-doc-id="<?= (int)$doc['id'] ?>" data-version="<?= (int)$doc['version'] ?>">
    <h1 id="doc-title" class="page-header__title doc-wrap"><?= docsE($title) ?></h1>
    <p class="doc-meta">Updated <?= docsTimeTag($doc['updated_at']) ?> by <?= docsE($byName) ?><?= $by['agent'] ? docsAgentChip() : '' ?> · v<?= (int)$doc['version'] ?></p>
    <div class="doc-article">
      <?= docsRenderMarkdown((string)$row['body_md'], ['mode' => 'admin']) ?>
    </div>
  </article>
</div>
<?php
docsRenderWorkspaceClose();
docsRenderFooter();
