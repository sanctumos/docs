<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    docsRequireCanonicalWrite($actor);
    $in = docsRequestInput();
    $folder = docsCreateFolder($in);
    docsAuditLog($actor['id'], 'folder.create', 'folder', $folder['id'], ['directory_path' => $folder['directory_path']]);
    docsApiSuccess(['folder' => $folder], [], 201);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
