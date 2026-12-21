<?php
require_once __DIR__ . '/../includes/proposals.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $id = docsApiId($in);
    $p = docsWithdrawProposal($actor, $id);
    docsAuditLog($actor['id'], 'proposal.withdraw', 'proposal', $id, ['document_id' => $p['document_id']]);
    docsApiSuccess(['proposal' => $p]);
} catch (Throwable $e) {
    docsProposalApiHandleException($e);
}
