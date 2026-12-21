<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $id = docsApiId($in);
    docsRequireCanonicalWriteIn($actor, [docsDocumentFolderId($id)]);
    $doc = docsRestoreDocument($id, null, (int)$actor['id']);
    docsAuditLog($actor['id'], 'document.restore', 'document', $doc['id'], ['slug' => $doc['slug'], 'version' => $doc['version']]);
    docsApiSuccess(['document' => $doc]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
