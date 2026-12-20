<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $id = docsApiId($in);
    $doc = docsReleaseLease($id, $actor['id'], $actor['role'] === 'admin' && $actor['account_type'] === 'human');
    docsAuditLog($actor['id'], 'document.lease_release', 'document', $id);
    docsApiSuccess(['document' => $doc, 'lease' => $doc['lease']]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
