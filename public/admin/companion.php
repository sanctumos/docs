<?php
// Sanctum Docs - fullscreen "Ask {name}" page (VISUAL-SPEC §12). 404 unless DOCS_COMPANION_ENABLED. A centered chat
// column (max 760px), same skin + nav, no bubble, no bottom bar. The chat boots from /assets/js/companion.js and
// talks to /companion-bridge/api/v1/*.php; this page never calls an LLM.
require_once __DIR__ . '/../includes/layout.php';

$user = docsRequirePage();
if (!docsCompanionEnabled()) {
    docsRenderNotFoundPage($user, 'companion');
    return;
}
$label = docsCompanionLabel();
$raw = isset($_GET['ctx']) && is_string($_GET['ctx']) && strlen($_GET['ctx']) < 2000 ? json_decode($_GET['ctx'], true) : null;
$ctx = (is_array($raw) ? $raw : []);
$ctx['page'] = 'companion';

docsRenderHeader($label, 'companion', $user, ['context' => $ctx]);
?>
<div class="doc-page doc-companion-page">
  <div class="page-header"><div><h1 class="page-header__title"><?= docsE($label) ?></h1></div></div>
  <div id="doc-companion-app" class="doc-companion-mount" data-companion-mount data-companion-mode="page" data-companion-name="<?= docsE(docsCompanionName()) ?>"></div>
</div>
<?php docsRenderFooter();
