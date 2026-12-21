<?php
// Sanctum Docs - History compare (VISUAL-SPEC §7.3): `/admin/history.php?doc={id}&a={v}&b={v}`.
// A real table (# · Who · When · Change note · Current) with A / B radio columns, a full-width `.doc-diff` (A → B)
// below, and the primary `Restore as v{n+1}` for version A (hidden when A is current; no confirm; Undo toast).
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/workspace.php';

$user = docsRequirePage();
$db = docsGetDb();
$docId = isset($_GET['doc']) && ctype_digit((string)$_GET['doc']) ? (int)$_GET['doc'] : 0;
$doc = $docId > 0 ? docsGetDocument($docId, true, $db) : null;
if ($doc === null) {
    docsRenderNotFoundPage($user, 'history', 'That document does not exist.');
    return;
}
$cmp = docsHistoryCompare($doc, $_GET, $db);
$people = docsUserLabels(array_column($cmp['revisions'], 'created_by'), $db);
$tree = docsFolderTree($db);
$title = $doc['title'] !== '' ? $doc['title'] : 'Untitled';
$current = (int)$doc['version'];
$trashed = $doc['trashed_at'] !== null;

docsRenderHeader('History · ' . $title, 'history', $user, [
    'db' => $db,
    'folder_id' => $doc['folder_id'],
    'context' => ['page' => 'history', 'doc_id' => $doc['id'], 'doc_version' => $doc['version'], 'folder_path' => $doc['folder_path']],
    'back_href' => '/admin/doc.php?id=' . $doc['id'],
    'new_href' => '/admin/doc.php?new=1&folder=' . $doc['folder_id'],
    'drawer' => ['doc' => $doc, 'edit' => true, 'comments_html' => docsRenderCommentsPanel($doc, $user, $db), 'history_html' => docsRenderHistoryPanel($doc, $user, $db, true)],
]);
?>
<div class="doc-page doc-history-page">
  <?= docsRenderBreadcrumb($tree, $doc['folder_id'], 'History') ?>
  <div class="page-header">
    <div>
      <h1 class="page-header__title">History</h1>
      <p class="page-header__subtitle"><a href="/admin/doc.php?id=<?= (int)$doc['id'] ?>"><?= docsE($title) ?></a></p>
    </div>
    <?php if ($cmp['a'] !== $current && !$trashed): ?>
    <div class="page-header__actions">
      <form method="post" action="/admin/doc.php?id=<?= (int)$doc['id'] ?>" class="doc-inline-form">
        <?= docsCsrfField() ?>
        <input type="hidden" name="action" value="restore_revision">
        <input type="hidden" name="version" value="<?= $cmp['a'] ?>">
        <input type="hidden" name="expected_version" value="<?= $current ?>">
        <button type="submit" class="btn btn-primary" id="history-restore">Restore as v<?= $current + 1 ?></button>
      </form>
    </div>
    <?php endif; ?>
  </div>
  <form method="get" action="/admin/history.php" id="history-compare">
    <input type="hidden" name="doc" value="<?= (int)$doc['id'] ?>">
    <div class="doc-table-wrap">
      <table class="table doc-table" id="doc-history">
        <caption class="visually-hidden">Versions. Pick A and B to compare.</caption>
        <thead><tr>
          <th scope="col" class="doc-col-radio">A</th><th scope="col" class="doc-col-radio">B</th>
          <th scope="col" class="doc-col-num">#</th><th scope="col" class="doc-col-by">Who</th><th scope="col" class="doc-col-date">When</th>
          <th scope="col">Change note</th><th scope="col" class="doc-col-current"><span class="visually-hidden">Current</span></th>
        </tr></thead>
        <tbody>
        <?php foreach ($cmp['revisions'] as $r):
            $v = (int)$r['version'];
            $by = $people[(int)$r['created_by']] ?? ['name' => '—', 'agent' => false];
        ?>
          <tr data-version="<?= $v ?>"<?= $v === $cmp['a'] || $v === $cmp['b'] ? ' class="is-picked"' : '' ?>>
            <td class="doc-col-radio"><input class="form-check-input" type="radio" name="a" value="<?= $v ?>" aria-label="A: v<?= $v ?>"<?= $v === $cmp['a'] ? ' checked' : '' ?> data-autosubmit></td>
            <td class="doc-col-radio"><input class="form-check-input" type="radio" name="b" value="<?= $v ?>" aria-label="B: v<?= $v ?>"<?= $v === $cmp['b'] ? ' checked' : '' ?> data-autosubmit></td>
            <td class="doc-col-num">v<?= $v ?></td>
            <td class="doc-col-by"><?= docsE((int)$r['created_by'] === (int)$user['id'] ? 'You' : $by['name']) ?><?= $by['agent'] ? docsAgentChip() : '' ?></td>
            <td class="doc-col-date"><?= docsTimeTag($r['created_at']) ?></td>
            <td class="doc-wrap"><?= (string)$r['change_summary'] !== '' ? '“' . docsE($r['change_summary']) . '”' : '' ?></td>
            <td class="doc-col-current"><?= $v === $current ? '<span class="doc-current-badge">Current</span>' : '' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <noscript><button type="submit" class="btn btn-outline-secondary btn-sm mt-2">Compare</button></noscript>
  </form>
  <section class="doc-section mt-4" aria-labelledby="history-diff-title">
    <h2 class="doc-section-title" id="history-diff-title">v<?= $cmp['a'] ?> → v<?= $cmp['b'] ?><?= $cmp['b'] === $current ? ' (current)' : '' ?></h2>
    <?= docsDiffHtml($cmp['diff']['ops'], ['old' => (string)$cmp['diff']['from_title'], 'new' => (string)$cmp['diff']['to_title']], 'v' . $cmp['a'] . ' to v' . $cmp['b']) ?>
  </section>
</div>
<?php docsRenderFooter();
