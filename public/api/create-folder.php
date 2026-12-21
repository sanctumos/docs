<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    docsRequireCanonicalWriteIn($actor, [docsInputFolderId($in, 'parent_id')]);
    $folder = docsCreateFolder($in);
    docsAuditLog($actor['id'], 'folder.create', 'folder', $folder['id'], ['directory_path' => $folder['directory_path']]);
    docsApiSuccess(['folder' => $folder], [], 201);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
