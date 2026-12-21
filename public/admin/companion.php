<?php
// Sanctum Docs - fullscreen companion (VISUAL-SPEC §12). 404 unless DOCS_COMPANION_ENABLED. When enabled this P5-1
// stub renders the centered column with the configured name only (no bubble, no bottom bar); chat is P5-4.
require_once __DIR__ . '/../includes/layout.php';

$user = docsRequirePage();
if (!docsCompanionEnabled()) {
    docsRenderNotFoundPage($user, 'companion');
    return;
}
$label = docsCompanionLabel();
$raw = isset($_GET['ctx']) && is_string($_GET['ctx']) ? json_decode($_GET['ctx'], true) : null;
$ctx = (is_array($raw) ? $raw : []);
$ctx['page'] = 'companion';

docsRenderHeader($label, 'companion', $user, ['context' => $ctx]);
?>
<div class="doc-page" style="max-width:760px">
  <div class="page-header"><div><h1 class="page-header__title"><?= docsE($label) ?></h1></div></div>
  <p class="doc-muted" data-companion-placeholder><?= docsE(docsCompanionName()) ?> is not connected yet.</p>
</div>
<?php docsRenderFooter();
