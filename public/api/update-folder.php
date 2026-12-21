<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $id = docsApiId($in);
    docsRequireCanonicalWriteIn($actor, [$id, array_key_exists('parent_id', $in) ? docsInputFolderId($in, 'parent_id') : $id]);
    $folder = docsUpdateFolder($id, $in);
    docsAuditLog($actor['id'], 'folder.update', 'folder', $id, ['directory_path' => $folder['directory_path']]);
    docsApiSuccess(['folder' => $folder]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
