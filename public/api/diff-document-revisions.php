<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    $user = docsRequireApiAuth();
    $id = docsApiId($_GET);
    docsRequireDocument($id, true);
    $from = isset($_GET['from']) && $_GET['from'] !== '' ? (int)$_GET['from'] : null;
    $to = isset($_GET['to']) && $_GET['to'] !== '' ? (int)$_GET['to'] : null;
    docsApiSuccess(['diff' => docsDiffRevisions($id, $from, $to)]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
