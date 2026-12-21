<?php
require_once __DIR__ . '/../includes/proposals.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $id = docsApiId($in);
    $p = docsRejectProposal($actor, $id, isset($in['review_note']) ? (string)$in['review_note'] : null);
    docsAuditLog($actor['id'], 'proposal.reject', 'proposal', $id, ['document_id' => $p['document_id']]);
    docsApiSuccess(['proposal' => $p]);
} catch (Throwable $e) {
    docsProposalApiHandleException($e);
}
