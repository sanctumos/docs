<?php
// Sanctum Docs - Proposals inbox (VISUAL-SPEC §6): one card at a time, oldest first; `?doc={id}` filters to one
// document. Accept / Reject call the JSON API from /assets/js/proposals.js; Edit & Accept opens the editor.
//   GET  ?partial=card&id=N                 one freshly rendered card (HTML; 409 in-place update)
//   POST action=undo_reject|note → JSON    Reject's Undo toast (Undo, "Tell {agent} why")
// No bulk anything (§6.4). All HTML lives in public/includes/proposals_ui.php.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/proposals_ui.php';

$user = docsRequirePage();
$db = docsGetDb();

if (docsIsPost()) {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null);
    $r = docsProposalsPagePost($user, $_POST, docsVerifyCsrf(is_string($token) ? $token : null), $db);
    docsPageStatus($r['status']);
    if (!docsTestMode() && !headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($r['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return;
}

if (($_GET['partial'] ?? '') === 'card') {
    $html = docsProposalCardPartial($user, $_GET, $db);
    if ($html === null) {
        docsPageStatus(404);
        echo '<p class="doc-empty">This proposal is no longer pending.</p>';
        return;
    }
    echo $html;
    return;
}

$data = docsProposalsPageData($_GET, $db);
$first = $data['pending'][0]['id'] ?? null;
docsRenderHeader('Proposals', 'proposals', $user, [
    'db' => $db,
    'context' => ['page' => 'proposals', 'doc_id' => $data['filter_doc']['id'] ?? null, 'focused_proposal_id' => $first],
]);
echo docsRenderProposalsPage($data, $user, $db);
docsRenderFooter(['scripts' => ['/assets/js/proposals.js?v=' . DOCS_UI_ASSET_VERSION]]);
