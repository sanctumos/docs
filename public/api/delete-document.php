<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST', 'DELETE');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $id = docsApiId($in);
    docsRequireCanonicalWriteIn($actor, [docsDocumentFolderId($id)]);
    $doc = docsTrashDocument($id, null, (int)$actor['id']);
    docsAuditLog($actor['id'], 'document.delete', 'document', $doc['id'], ['slug' => $doc['slug'], 'version' => $doc['version']]);
    docsApiSuccess(['document' => $doc]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
