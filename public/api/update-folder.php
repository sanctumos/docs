<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    docsRequireCanonicalWrite($actor);
    $in = docsRequestInput();
    $id = docsApiId($in);
    $folder = docsUpdateFolder($id, $in);
    docsAuditLog($actor['id'], 'folder.update', 'folder', $id, ['directory_path' => $folder['directory_path']]);
    docsApiSuccess(['folder' => $folder]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
