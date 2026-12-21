<?php
require_once __DIR__ . '/../includes/proposals.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    docsRequireApiAuth();
    $proposals = docsListProposals($_GET);
    docsApiSuccess(['proposals' => $proposals], ['count' => count($proposals)]);
} catch (Throwable $e) {
    docsProposalApiHandleException($e);
}
