<?php
require_once __DIR__ . '/../includes/proposals.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $id = docsApiId($in);
    // Edit & Accept (§6.3): body_md (+ title, expected_version) = the human's reviewed text instead of the proposal's.
    $edited = array_key_exists('body_md', $in)
        ? ['body_md' => $in['body_md'], 'title' => $in['title'] ?? null, 'expected_version' => $in['expected_version'] ?? null]
        : null;
    $r = docsAcceptProposal($actor, $id, isset($in['change_summary']) ? (string)$in['change_summary'] : null, null, $edited);
    docsAuditLog($actor['id'], 'proposal.accept', 'proposal', $id, [
        'document_id' => $r['document']['id'], 'version' => $r['document']['version'], 'edited' => $edited !== null,
    ]);
    docsApiSuccess($r);
} catch (Throwable $e) {
    docsProposalApiHandleException($e);
}
