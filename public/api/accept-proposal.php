<?php
require_once __DIR__ . '/../includes/proposals.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $id = docsApiId($in);
    $r = docsAcceptProposal($actor, $id, isset($in['change_summary']) ? (string)$in['change_summary'] : null);
    docsAuditLog($actor['id'], 'proposal.accept', 'proposal', $id, [
        'document_id' => $r['document']['id'], 'version' => $r['document']['version'],
    ]);
    docsApiSuccess($r);
} catch (Throwable $e) {
    docsProposalApiHandleException($e);
}
