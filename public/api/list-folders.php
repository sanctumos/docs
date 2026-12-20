<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    $user = docsRequireApiAuth();
    $parent = isset($_GET['parent_id']) && $_GET['parent_id'] !== '' ? (int)$_GET['parent_id'] : null;
    $folders = docsListFolders($parent, $parent === null);
    if (isset($_GET['directory_path']) && is_string($_GET['directory_path']) && $_GET['directory_path'] !== '') {
        $dp = $_GET['directory_path'];
        $folders = array_values(array_filter($folders, static fn(array $f): bool => $f['directory_path'] === $dp));
    }
    docsApiSuccess(['folders' => $folders], ['count' => count($folders)]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
