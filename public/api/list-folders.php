<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    $user = docsRequireApiAuth();
    $parent = isset($_GET['parent_id']) && $_GET['parent_id'] !== '' ? (int)$_GET['parent_id'] : null;
    $folders = docsListFolders($parent, $parent === null);
    docsApiSuccess(['folders' => $folders], ['count' => count($folders)]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
