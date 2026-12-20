<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    $user = docsRequireApiAuth();
    $trashed = filter_var($_GET['include_trashed'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if (isset($_GET['folder_id'], $_GET['slug'])) {
        $doc = docsGetDocumentBySlug((int)$_GET['folder_id'], (string)$_GET['slug']);
        if ($doc === null) {
            throw new DocsNotFoundException('Document not found.', 'document.not_found');
        }
    } else {
        $doc = docsRequireDocument(docsApiId($_GET), $trashed);
    }
    docsApiSuccess(['document' => $doc]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
