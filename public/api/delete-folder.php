<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST', 'DELETE');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $id = docsApiId($in);
    docsRequireCanonicalWriteIn($actor, [$id]);
    $folder = docsDeleteFolder($id);
    docsAuditLog($actor['id'], 'folder.delete', 'folder', $folder['id'], ['directory_path' => $folder['directory_path']]);
    docsApiSuccess(['deleted' => true, 'folder' => $folder]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
