<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $id = docsApiId($in);
    docsRequireCanonicalWriteIn($actor, [docsDocumentFolderId($id), docsInputFolderId($in, 'folder_id') ?? docsDocumentFolderId($id)]);
    $doc = docsUpdateDocument($id, $in, $actor['id']);
    docsAuditLog($actor['id'], 'document.update', 'document', $id, ['version' => $doc['version'], 'body_length' => $doc['body_length']]);
    docsApiSuccess(['document' => $doc]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
