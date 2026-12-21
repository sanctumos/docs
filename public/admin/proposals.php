<?php
// Sanctum Docs - Proposals (VISUAL-SPEC §6). Shell stub for P5-1 so the nav is not a 404: header, muted count,
// the §6.1 empty state and a read-only queue. Accept / Edit & Accept / Reject cards arrive in P5-3.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/proposals.php';

$user = docsRequirePage();
$db = docsGetDb();
$docFilter = isset($_GET['doc']) && ctype_digit((string)$_GET['doc']) ? (int)$_GET['doc'] : null;
$pending = docsListProposals(['status' => 'pending', 'limit' => 500] + ($docFilter !== null ? ['document_id' => $docFilter] : []), $db);
$filterDoc = $docFilter !== null ? docsGetDocument($docFilter, true, $db) : null;

docsRenderHeader('Proposals', 'proposals', $user, ['db' => $db, 'context' => ['page' => 'proposals', 'doc_id' => $filterDoc['id'] ?? null]]);
?>
<div class="doc-page" style="max-width:860px">
  <div class="page-header">
    <div>
      <h1 class="page-header__title">Proposals</h1>
      <p class="page-header__subtitle" data-proposals-count><?= count($pending) ?> waiting</p>
    </div>
  </div>
  <?php if ($filterDoc !== null): ?>
    <p class="doc-muted">Showing proposals for “<?= docsE($filterDoc['title']) ?>” · <a href="/admin/proposals.php">Show all</a></p>
  <?php endif; ?>
  <?php if ($pending === []): ?>
    <p class="doc-empty" data-empty="proposals">No proposals waiting. Agents' suggested edits show up here. <a href="/admin/agents.php">Agents</a></p>
  <?php else: ?>
    <ul class="doc-recent" id="doc-proposal-queue">
      <?php foreach ($pending as $p): ?>
      <li class="doc-recent__item" data-proposal-id="<?= (int)$p['id'] ?>">
        <span><?= $p['proposal_type'] === 'replace' ? '⇄ Replace' : '± Patch' ?></span>
        <a class="doc-recent__title" href="/admin/doc.php?id=<?= (int)$p['document_id'] ?>">→ <?= docsE((string)($p['document_title'] ?? ('Document #' . $p['document_id']))) ?></a>
        <span class="doc-recent__meta">based on v<?= (int)$p['base_version'] ?> · <?= docsTimeTag($p['created_at']) ?></span>
      </li>
      <?php endforeach; ?>
    </ul>
    <p class="doc-muted mt-3">Reviewing one card at a time (Accept, Edit &amp; Accept, Reject) arrives with the proposals workspace.</p>
  <?php endif; ?>
</div>
<?php docsRenderFooter();
