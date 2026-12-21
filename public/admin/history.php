<?php
// Sanctum Docs - History compare (VISUAL-SPEC §7.3). Shell stub for P5-1 so the route is not a 404: the document
// title and a read-only version list. The A/B compare table, full diff and Restore arrive with the P5-2 workspace.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/revisions.php';

$user = docsRequirePage();
$db = docsGetDb();
$docId = isset($_GET['doc']) && ctype_digit((string)$_GET['doc']) ? (int)$_GET['doc'] : 0;
$doc = $docId > 0 ? docsGetDocument($docId, true, $db) : null;
if ($doc === null) {
    docsRenderNotFoundPage($user, 'history', 'That document does not exist.');
    return;
}
$revisions = docsListRevisions($doc['id'], 200, 0, false, $db);
$people = docsUserLabels(array_column($revisions, 'created_by'), $db);
$tree = docsFolderTree($db);

docsRenderHeader('History · ' . ($doc['title'] !== '' ? $doc['title'] : 'Untitled'), 'history', $user, [
    'db' => $db,
    'context' => ['page' => 'history', 'doc_id' => $doc['id'], 'doc_version' => $doc['version'], 'folder_path' => $doc['folder_path']],
    'back_href' => '/admin/doc.php?id=' . $doc['id'],
    'new_href' => '/admin/doc.php?new=1&folder=' . $doc['folder_id'],
]);
?>
<div class="doc-page">
  <?= docsRenderBreadcrumb($tree, $doc['folder_id'], 'History') ?>
  <div class="page-header">
    <div>
      <h1 class="page-header__title">History</h1>
      <p class="page-header__subtitle"><a href="/admin/doc.php?id=<?= (int)$doc['id'] ?>"><?= docsE($doc['title'] !== '' ? $doc['title'] : 'Untitled') ?></a></p>
    </div>
  </div>
  <div class="doc-table-wrap">
    <table class="table doc-table" id="doc-history">
      <thead><tr><th scope="col" class="doc-col-num">#</th><th scope="col" class="doc-col-by">Who</th><th scope="col" class="doc-col-date">When</th><th scope="col">Change note</th></tr></thead>
      <tbody>
      <?php foreach ($revisions as $r):
          $by = $people[(int)$r['created_by']] ?? ['name' => '—', 'agent' => false];
      ?>
        <tr data-version="<?= (int)$r['version'] ?>">
          <td class="doc-col-num">v<?= (int)$r['version'] ?></td>
          <td class="doc-col-by"><?= docsE($by['name']) ?><?= $by['agent'] ? docsAgentChip() : '' ?></td>
          <td class="doc-col-date"><?= docsTimeTag($r['created_at']) ?></td>
          <td><?= $r['change_summary'] !== '' ? '“' . docsE($r['change_summary']) . '”' : '' ?><?= (int)$r['version'] === $doc['version'] ? ' <span class="doc-agent-chip">Current</span>' : '' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php docsRenderFooter();
