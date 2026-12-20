<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    $user = docsRequireApiAuth();
    $docs = docsListDocuments([
        'folder_id' => $_GET['folder_id'] ?? null,
        'directory_path' => $_GET['directory_path'] ?? null,
        'include_trashed' => filter_var($_GET['include_trashed'] ?? false, FILTER_VALIDATE_BOOLEAN),
        'include_body' => filter_var($_GET['include_body'] ?? false, FILTER_VALIDATE_BOOLEAN),
        'limit' => $_GET['limit'] ?? null,
        'offset' => $_GET['offset'] ?? 0,
    ]);
    docsApiSuccess(['documents' => $docs], ['count' => count($docs)]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
