<?php
// Sanctum Docs - Agents (VISUAL-SPEC §8). Shell stub for P5-1 so the nav is not a 404: one read-only row per
// agent account with its all-folders policy label and the §8 sentence verbatim. Editing (Save policy) is P5-3.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/agent_policies.php';

$policyLabels = [
    'read_only' => ['Read-only', 'Can read everything, change nothing.'],
    'propose' => ['Propose', 'Can comment and propose changes; nothing ships without a human yes.'],
    'full_manage' => ['Full control', 'Can create, edit and save directly.'],
];

$user = docsRequirePage();
$db = docsGetDb();
$agents = docsListUsers(['account_type' => 'agent', 'include_disabled' => true], $db);

docsRenderHeader('Agents', 'agents', $user, ['db' => $db, 'context' => ['page' => 'agents']]);
?>
<div class="doc-page">
  <div class="page-header">
    <div>
      <h1 class="page-header__title">Agents</h1>
      <p class="page-header__subtitle">What each agent account may do across all folders.</p>
    </div>
  </div>
  <?php if ($agents === []): ?>
    <p class="doc-empty" data-empty="agents">No agent accounts yet.</p>
  <?php else: ?>
  <div class="doc-table-wrap">
    <table class="table doc-table" id="doc-agents">
      <thead><tr><th scope="col">Agent</th><th scope="col" style="width:7rem">Status</th><th scope="col">Policy</th></tr></thead>
      <tbody>
      <?php foreach ($agents as $a):
          $level = docsResolveAgentPolicyLevel((int)$a['id'], null, $db);
          [$label, $sentence] = $policyLabels[$level] ?? $policyLabels['propose'];
      ?>
        <tr data-agent-id="<?= (int)$a['id'] ?>" data-level="<?= docsE($level) ?>">
          <td><?= docsE($a['display_name']) ?><?= docsAgentChip() ?></td>
          <td><?= $a['is_active'] ? 'Active' : 'Disabled' ?></td>
          <td><strong><?= docsE($label) ?></strong><br><span class="doc-muted"><?= docsE($sentence) ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>
<?php docsRenderFooter();
