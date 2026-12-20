<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $id = docsApiId($in);
    $force = !empty($in['force']) && (string)$in['force'] !== '0';
    $doc = docsAcquireLease($id, $actor['id'], $force);
    docsAuditLog($actor['id'], 'document.lease_acquire', 'document', $id, ['lock_expires_at' => $doc['lease']['lock_expires_at']]);
    docsApiSuccess(['document' => $doc, 'lease' => $doc['lease']]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
