<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST', 'DELETE');
    $actor = docsRequireApiAuth();
    docsRequireCanonicalWrite($actor);
    $in = docsRequestInput();
    $doc = docsTrashDocument(docsApiId($in));
    docsAuditLog($actor['id'], 'document.delete', 'document', $doc['id'], ['slug' => $doc['slug'], 'version' => $doc['version']]);
    docsApiSuccess(['document' => $doc]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
