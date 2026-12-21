<?php
require_once __DIR__ . '/../includes/proposals.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    docsRequireApiAuth();
    docsApiSuccess(['proposal' => docsGetProposal(docsApiId($_GET))]);
} catch (Throwable $e) {
    docsProposalApiHandleException($e);
}
