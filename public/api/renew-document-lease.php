<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $id = docsApiId($in);
    $doc = docsRenewLease($id, $actor['id']);
    docsAuditLog($actor['id'], 'document.lease_renew', 'document', $id, ['lock_expires_at' => $doc['lease']['lock_expires_at']]);
    docsApiSuccess(['document' => $doc, 'lease' => $doc['lease']]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
