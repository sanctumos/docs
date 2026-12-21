<?php
require_once __DIR__ . '/../includes/export.php';
require_once __DIR__ . '/../includes/rate_limit.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    $actor = docsRequireApiAuth();
    $db = docsGetDb();
    $documentId = docsApiId($_GET, 'document_id');
    $format = is_string($_GET['format'] ?? null) ? strtolower($_GET['format']) : '';
    if (!in_array($format, DOCS_EXPORT_FORMATS, true)) {
        throw new DocsValidationException('format must be one of: ' . implode(', ', DOCS_EXPORT_FORMATS) . '.', 'validation.invalid_format');
    }
    docsRequireUserHourlyLimit($db, 'export', (int)$actor['id'], 30);
    $out = docsExportDocument($db, $documentId, $format);
    docsAuditLog((int)$actor['id'], 'document.export', 'document', $documentId, ['format' => $format, 'bytes' => strlen($out['body'])], null, $db);
    header('Content-Type: ' . $out['content_type']);
    header('Content-Disposition: attachment; filename="' . $out['filename'] . '"');
    header('Content-Length: ' . strlen($out['body']));
    echo $out['body'];
    exit();
} catch (Throwable $e) {
    docsApiHandleExceptionRl($e);
}
