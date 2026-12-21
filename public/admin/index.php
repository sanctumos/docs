<?php
// Sanctum Docs - the Docs home (root folder page) and folder pages. Contract: docs/VISUAL-SPEC.md §4.
//   /admin/index.php               h1 Docs · Recently updated (≤ 8) · top-level Folders · Trash (only when non-empty)
//   /admin/index.php?folder={id}   breadcrumb · h1 name · + Folder · ⋯ (Rename…, Delete) · + New document · table
// Writes are CSRF-protected POST + redirect, through the same helpers the JSON API uses.
require_once __DIR__ . '/../includes/layout.php';

$user = docsRequirePage();
$db = docsGetDb();

/** Back to a folder page (or the home when $folderId is null). */
$folderUrl = static fn(?int $folderId): string => $folderId === null ? '/admin/index.php' : '/admin/index.php?folder=' . $folderId;

// ------------------------------------------------------------------ POST actions (PRG)
if (docsIsPost()) {
    $action = (string)($_POST['action'] ?? '');
    $back = $folderUrl(isset($_POST['return_folder']) && ctype_digit((string)$_POST['return_folder']) ? (int)$_POST['return_folder'] : null);
    if (!docsPostCsrfOk()) {
        docsFlash('danger', 'Your session expired. Please try again.');
        docsRedirect($back, 303);
    }
    try {
        switch ($action) {
            case 'create_folder':
                $parentId = isset($_POST['parent_id']) && ctype_digit((string)$_POST['parent_id']) ? (int)$_POST['parent_id'] : null;
                docsRequireCanonicalWriteIn($user, [$parentId], $db);
                $folder = docsCreateFolder(['name' => (string)($_POST['name'] ?? ''), 'parent_id' => $parentId], $db);
                docsAuditLog($user['id'], 'folder.create', 'folder', $folder['id'], ['directory_path' => $folder['directory_path'], 'via' => 'admin'], null, $db);
                docsFlash('success', 'Folder “' . $folder['name'] . '” created.');
                $back = $folderUrl($parentId);
                break;

            case 'rename_folder':
                $id = (int)($_POST['folder_id'] ?? 0);
                docsRequireCanonicalWriteIn($user, [$id], $db);
                $folder = docsUpdateFolder($id, ['name' => (string)($_POST['name'] ?? '')], $db);
                docsAuditLog($user['id'], 'folder.update', 'folder', $id, ['directory_path' => $folder['directory_path'], 'via' => 'admin'], null, $db);
                docsFlash('success', 'Renamed to “' . $folder['name'] . '”.');
                $back = $folderUrl($id);
                break;

            case 'delete_folder':
                $id = (int)($_POST['folder_id'] ?? 0);
                docsRequireCanonicalWriteIn($user, [$id], $db);
                $folder = docsDeleteFolder($id, $db);
                docsAuditLog($user['id'], 'folder.delete', 'folder', $id, ['directory_path' => $folder['directory_path'], 'via' => 'admin'], null, $db);
                docsFlash('success', 'Folder “' . $folder['name'] . '” deleted.');
                $back = $folderUrl($folder['parent_id']);
                break;

            case 'restore_document':
                $id = (int)($_POST['document_id'] ?? 0);
                docsRequireCanonicalWriteIn($user, [docsDocumentFolderId($id, $db)], $db);
                $before = docsRequireDocument($id, true, $db);
                $doc = docsRestoreDocument($id, $db, (int)$user['id']);
                docsAuditLog($user['id'], 'document.restore', 'document', $doc['id'], ['slug' => $doc['slug'], 'version' => $doc['version'], 'via' => 'admin'], null, $db);
                docsFlash(
                    'success',
                    $doc['slug'] !== $before['slug'] ? 'Restored as ' . $doc['slug'] . '.' : 'Restored “' . ($doc['title'] !== '' ? $doc['title'] : 'Untitled') . '”.',
                    ['action' => '/admin/index.php', 'fields' => ['action' => 'trash_document', 'document_id' => $doc['id']]]
                );
                break;

            case 'trash_document':
                $id = (int)($_POST['document_id'] ?? 0);
                docsRequireCanonicalWriteIn($user, [docsDocumentFolderId($id, $db)], $db);
                $doc = docsTrashDocument($id, $db, (int)$user['id']);
                docsAuditLog($user['id'], 'document.delete', 'document', $doc['id'], ['slug' => $doc['slug'], 'version' => $doc['version'], 'via' => 'admin'], null, $db);
                docsFlash(
                    'success',
                    'Moved “' . ($doc['title'] !== '' ? $doc['title'] : 'Untitled') . '” to Trash.',
                    ['action' => '/admin/index.php', 'fields' => ['action' => 'restore_document', 'document_id' => $doc['id']]]
                );
                $back = $folderUrl($doc['folder_id']);
                break;

            default:
                throw new InvalidArgumentException('Unknown action.');
        }
    } catch (DocsDomainException | InvalidArgumentException $e) {
        docsFlash('danger', $e->getMessage());
    }
    docsRedirect($back, 303);
}

// ------------------------------------------------------------------ view data
$unfiled = docsEnsureUnfiledFolder($db);
$tree = docsFolderTree($db);
$folder = null;
if (isset($_GET['folder'])) {
    $fid = ctype_digit((string)$_GET['folder']) ? (int)$_GET['folder'] : 0;
    $folder = $fid > 0 ? docsGetFolder($fid, $db) : null;
    if ($folder === null) {
        docsRenderNotFoundPage($user, 'docs', 'That folder does not exist.');
        return;
    }
}
$folderId = $folder['id'] ?? null;
$showNewFolder = isset($_GET['new_folder']);
$newDocHref = '/admin/doc.php?new=1&folder=' . ($folderId ?? $unfiled['id']);

$subfolderIds = $tree['children'][$folderId ?? 0] ?? [];
$docs = $folder === null ? [] : docsListDocuments(['folder_id' => $folderId, 'limit' => 500], $db);
$recent = $folder === null ? docsListDocuments(['limit' => 8], $db) : [];
$trash = $folder === null ? docsListTrash($db) : [];
$people = docsUserLabels(array_column($docs, 'updated_by_user_id'), $db);
$openComments = docsOpenCommentCounts(array_column($docs, 'id'), $db);

$parentId = $folder['parent_id'] ?? null;
docsRenderHeader($folder === null ? 'Docs' : $folder['name'], 'docs', $user, [
    'db' => $db,
    'context' => ['page' => 'docs', 'folder_path' => $folder['directory_path'] ?? null],
    'back_href' => $folderUrl($parentId),
    'back_disabled' => $folder === null,
    'new_href' => $newDocHref,
]);
docsRenderWorkspaceOpen($tree, $folderId);

/** The inline `+ Folder` row (§4.3): Enter saves, Esc cancels (shell JS); `?new_folder=1` shows it without JS. */
$newFolderRow = static function (?int $parent, bool $show): string {
    return '<tr id="doc-new-folder-row"' . ($show ? '' : ' hidden') . '><td colspan="4">'
        . '<form method="post" action="/admin/index.php" class="d-flex flex-wrap gap-2 align-items-center">' . docsCsrfField()
        . '<input type="hidden" name="action" value="create_folder">'
        . ($parent === null ? '' : '<input type="hidden" name="parent_id" value="' . $parent . '"><input type="hidden" name="return_folder" value="' . $parent . '">')
        . '<label class="visually-hidden" for="doc-new-folder-name">Folder name</label>'
        . '<input class="form-control form-control-sm flex-grow-1 w-auto" id="doc-new-folder-name" name="name" type="text" maxlength="200" required placeholder="Folder name"' . ($show ? ' autofocus' : '') . '>'
        . '<button type="submit" class="btn btn-sm btn-outline-secondary">Create</button>'
        . '<a class="btn btn-sm btn-link" href="' . docsE($parent === null ? '/admin/index.php' : '/admin/index.php?folder=' . $parent) . '">Cancel</a>'
        . "</form></td></tr>\n";
};

/** One subfolder row: glyph + name, `—` in the other columns (§4.3). */
$folderRow = static function (array $f): string {
    return '<tr class="doc-folder-row" data-folder-id="' . $f['id'] . '"><td><a class="doc-table__title" href="/admin/index.php?folder=' . $f['id'] . '">'
        . '<span class="doc-glyph" aria-hidden="true">▤</span><span>' . docsE($f['name']) . '</span></a></td>'
        . '<td class="doc-col-date">—</td><td class="doc-col-by">—</td><td class="doc-col-num">—</td></tr>' . "\n";
};
?>
<?php if ($folder === null): ?>
<div class="page-header">
  <div><h1 class="page-header__title">Docs</h1></div>
  <div class="page-header__actions">
    <a class="btn btn-outline-secondary" href="/admin/index.php?new_folder=1" data-new-folder>+ Folder</a>
    <a class="btn btn-primary" href="<?= docsE($newDocHref) ?>" data-new-doc>+ New document</a>
  </div>
</div>

<section id="doc-recent" class="doc-section" aria-labelledby="doc-recent-title">
  <h2 class="doc-section-title" id="doc-recent-title">Recently updated</h2>
  <?php if ($recent === []): ?>
    <p class="doc-empty">No documents yet. <a href="<?= docsE($newDocHref) ?>">Write the first one.</a></p>
  <?php else: ?>
  <ul class="doc-recent">
    <?php foreach ($recent as $d): ?>
    <li class="doc-recent__item" data-doc-id="<?= (int)$d['id'] ?>">
      <a class="doc-recent__title" href="/admin/doc.php?id=<?= (int)$d['id'] ?>"><?= docsE($d['title'] !== '' ? $d['title'] : 'Untitled') ?></a>
      <span class="doc-path"><?= docsE((string)$d['folder_path']) ?></span>
      <span class="doc-recent__meta"><?= docsTimeTag($d['updated_at']) ?></span>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>

<section id="doc-folder" class="doc-section" data-folder-id="" aria-labelledby="doc-folders-title">
  <h2 class="doc-section-title" id="doc-folders-title">Folders</h2>
  <div class="doc-table-wrap">
    <table class="table doc-table">
      <thead><tr><th scope="col">Title</th><th scope="col" class="doc-col-date">Updated</th><th scope="col" class="doc-col-by">By</th><th scope="col" class="doc-col-num"><span aria-hidden="true">💬</span><span class="visually-hidden">Open comments</span></th></tr></thead>
      <tbody>
        <?= $newFolderRow(null, $showNewFolder) ?>
        <?php foreach ($subfolderIds as $fid): ?>
          <?= $folderRow($tree['folders'][$fid]) ?>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<?php if ($trash !== []): ?>
<section id="doc-trash" class="doc-section" aria-labelledby="doc-trash-title">
  <h2 class="doc-section-title" id="doc-trash-title">Trash (<?= count($trash) ?>)</h2>
  <div class="doc-table-wrap">
    <table class="table doc-table">
      <thead><tr><th scope="col">Title</th><th scope="col" class="doc-col-hide-sm">Folder</th><th scope="col" class="doc-col-date">Trashed</th><th scope="col" class="doc-col-actions"><span class="visually-hidden">Actions</span></th></tr></thead>
      <tbody>
      <?php foreach ($trash as $t): ?>
        <tr class="doc-trash-row" data-doc-id="<?= (int)$t['id'] ?>">
          <td><a class="doc-table__title" href="/admin/doc.php?id=<?= (int)$t['id'] ?>"><span><?= docsE($t['title'] !== '' ? $t['title'] : 'Untitled') ?></span></a></td>
          <td class="doc-path doc-col-hide-sm"><?= docsE((string)$t['folder_path']) ?></td>
          <td class="doc-col-date"><time datetime="<?= docsE($t['trashed_at']) ?>"><?= docsE(docsShortDate($t['trashed_at'])) ?></time></td>
          <td class="doc-col-actions">
            <form method="post" action="/admin/index.php" class="doc-inline-form">
              <?= docsCsrfField() ?>
              <input type="hidden" name="action" value="restore_document">
              <input type="hidden" name="document_id" value="<?= (int)$t['id'] ?>">
              <button type="submit" class="btn btn-sm btn-outline-secondary">Restore</button>
            </form>
            <button type="button" class="btn btn-sm btn-link doc-danger-link" disabled title="Permanent delete is not available yet. Trashed documents stay restorable.">Delete forever</button>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>

<?php else:
    $blockers = docsFolderBlockers($folder['id'], $db);
    $deleteBlocked = $folder['is_unfiled']
        ? 'The Unfiled folder cannot be deleted.'
        : ($blockers['folders'] + $blockers['documents'] > 0
            ? sprintf('Only empty folders can be deleted. This one holds %d subfolder(s) and %d document(s), Trash included.', $blockers['folders'], $blockers['documents'])
            : null);
?>
<?= docsRenderBreadcrumb($tree, $folder['id']) ?>
<div class="page-header">
  <div><h1 class="page-header__title"><?= docsE($folder['name']) ?></h1></div>
  <div class="page-header__actions">
    <a class="btn btn-outline-secondary" href="/admin/index.php?folder=<?= (int)$folder['id'] ?>&amp;new_folder=1" data-new-folder>+ Folder</a>
    <div class="dropdown">
      <button type="button" class="btn btn-outline-secondary" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More folder actions">⋯</button>
      <ul class="dropdown-menu dropdown-menu-end">
        <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#doc-rename-modal">Rename…</button></li>
        <li>
          <form method="post" action="/admin/index.php" class="m-0" data-confirm="Delete the folder “<?= docsE($folder['name']) ?>”? This cannot be undone." data-confirm-label="Delete">
            <?= docsCsrfField() ?>
            <input type="hidden" name="action" value="delete_folder">
            <input type="hidden" name="folder_id" value="<?= (int)$folder['id'] ?>">
            <input type="hidden" name="return_folder" value="<?= (int)$folder['id'] ?>">
            <?php if ($deleteBlocked !== null): ?>
              <span class="d-block" title="<?= docsE($deleteBlocked) ?>"><button type="submit" class="dropdown-item" disabled aria-describedby="doc-delete-why">Delete</button></span>
              <span class="visually-hidden" id="doc-delete-why"><?= docsE($deleteBlocked) ?></span>
            <?php else: ?>
              <button type="submit" class="dropdown-item">Delete</button>
            <?php endif; ?>
          </form>
        </li>
      </ul>
    </div>
    <a class="btn btn-primary" href="<?= docsE($newDocHref) ?>" data-new-doc>+ New document</a>
  </div>
</div>

<section id="doc-folder" class="doc-section" data-folder-id="<?= (int)$folder['id'] ?>" aria-label="<?= docsE($folder['name']) ?>">
  <div class="doc-table-wrap">
    <table class="table doc-table">
      <thead><tr><th scope="col">Title</th><th scope="col" class="doc-col-date">Updated</th><th scope="col" class="doc-col-by">By</th><th scope="col" class="doc-col-num"><span aria-hidden="true">💬</span><span class="visually-hidden">Open comments</span></th></tr></thead>
      <tbody>
        <?= $newFolderRow((int)$folder['id'], $showNewFolder) ?>
        <?php foreach ($subfolderIds as $fid): ?>
          <?= $folderRow($tree['folders'][$fid]) ?>
        <?php endforeach; ?>
        <?php foreach ($docs as $d):
            $by = $people[$d['updated_by_user_id']] ?? ['name' => '—', 'agent' => false];
            $n = $openComments[$d['id']] ?? 0;
        ?>
        <tr class="doc-row" data-doc-id="<?= (int)$d['id'] ?>">
          <td><a class="doc-table__title" href="/admin/doc.php?id=<?= (int)$d['id'] ?>"><span class="doc-glyph" aria-hidden="true">▫</span><span><?= docsE($d['title'] !== '' ? $d['title'] : 'Untitled') ?></span></a></td>
          <td class="doc-col-date"><?= docsTimeTag($d['updated_at']) ?></td>
          <td class="doc-col-by"><?= docsE($by['name']) ?><?= $by['agent'] ? docsAgentChip() : '' ?></td>
          <td class="doc-col-num"><?= $n > 0 ? '<span aria-label="' . $n . ' open comments">' . $n . '</span>' : '' ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if ($subfolderIds === [] && $docs === []): ?>
        <tr><td colspan="4"><p class="doc-empty" data-empty="folder">This folder is empty.</p></td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<div class="modal fade" id="doc-rename-modal" tabindex="-1" aria-labelledby="doc-rename-title" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <form method="post" action="/admin/index.php">
      <?= docsCsrfField() ?>
      <input type="hidden" name="action" value="rename_folder">
      <input type="hidden" name="folder_id" value="<?= (int)$folder['id'] ?>">
      <input type="hidden" name="return_folder" value="<?= (int)$folder['id'] ?>">
      <div class="modal-header"><h2 class="modal-title h5" id="doc-rename-title">Rename folder</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body">
        <label class="form-label" for="doc-rename-name">Name</label>
        <input class="form-control" id="doc-rename-name" name="name" type="text" maxlength="200" required value="<?= docsE($folder['name']) ?>">
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary">Rename</button>
      </div>
    </form>
  </div></div>
</div>
<?php endif; ?>
<?php
docsRenderWorkspaceClose();
docsRenderFooter();
