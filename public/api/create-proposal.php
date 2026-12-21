<?php
require_once __DIR__ . '/../includes/proposals.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $p = docsSubmitProposal($actor, $in);
    docsAuditLog($actor['id'], 'proposal.submit', 'proposal', $p['id'], [
        'document_id' => $p['document_id'], 'proposal_type' => $p['proposal_type'],
        'base_version' => $p['base_version'], 'body_length' => $p['proposed_body_length'],
    ]);
    docsApiSuccess(['proposal' => $p], [], 201);
} catch (Throwable $e) {
    docsProposalApiHandleException($e);
}
