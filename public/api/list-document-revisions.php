<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    $user = docsRequireApiAuth();
    $id = docsApiId($_GET);
    docsRequireDocument($id, true);
    $revs = docsListRevisions($id, isset($_GET['limit']) ? (int)$_GET['limit'] : 50, (int)($_GET['offset'] ?? 0),
        filter_var($_GET['include_body'] ?? false, FILTER_VALIDATE_BOOLEAN));
    docsApiSuccess(['revisions' => $revs], ['count' => count($revs)]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
