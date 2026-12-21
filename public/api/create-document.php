<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    docsRequireCanonicalWriteIn($actor, [docsInputFolderId($in, 'folder_id') ?? docsEnsureUnfiledFolder()['id']]);
    $doc = docsCreateDocument($in, $actor['id']);
    docsAuditLog($actor['id'], 'document.create', 'document', $doc['id'], ['title' => $doc['title'], 'slug' => $doc['slug'], 'folder_id' => $doc['folder_id'], 'version' => $doc['version']]);
    docsApiSuccess(['document' => $doc], [], 201);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
