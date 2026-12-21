<?php
// Sanctum Docs - Agents (VISUAL-SPEC §8, L9): one row per agent account with the Active switch, last activity, the
// 3-segment level control `Read-only · Propose · Full control` (enum read_only | propose | full_manage) and its
// verbatim sentence, `Scope ▾` (max_proposals_per_hour, allow_public_share) and an explicit, audit-logged
// `Save policy`. The screen edits the all-folders policy (folder_id IS NULL); folder overrides stay API-only.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/proposals_ui.php';

$user = docsRequirePage();
$db = docsGetDb();

if (docsIsPost()) {
    docsRedirect(docsAgentsPagePost($user, $_POST, $db), 303);
    return;
}

$rows = docsAgentRows($db);
$canEdit = ($user['role'] ?? '') === 'admin';

docsRenderHeader('Agents', 'agents', $user, ['db' => $db, 'context' => ['page' => 'agents']]);
?>
<div class="doc-page doc-agents-page" id="doc-agents" data-full-confirm="<?= docsE(DOCS_FULL_CONTROL_CONFIRM) ?>">
  <div class="page-header">
    <div>
      <h1 class="page-header__title">Agents</h1>
      <p class="page-header__subtitle">What each agent account may do across all folders.</p>
    </div>
  </div>
  <?php if ($rows === []): ?>
    <p class="doc-empty" data-empty="agents">No agent accounts yet.</p>
  <?php else: ?>
    <div class="doc-agent-list">
    <?php foreach ($rows as $r) { echo docsRenderAgentRow($r, $canEdit); } ?>
    </div>
  <?php endif; ?>
</div>
<?php docsRenderFooter(['scripts' => ['/assets/js/agents.js?v=' . DOCS_UI_ASSET_VERSION]]);
