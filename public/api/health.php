<?php
require_once __DIR__ . '/../includes/security_headers.php';
require_once __DIR__ . '/../includes/database.php';

docsSendSecurityHeaders(true);
header('Content-Type: application/json; charset=utf-8');

try {
    $db = docsGetDb();
    $db->query('SELECT 1 FROM users LIMIT 1');
    $db->query('SELECT COUNT(*) FROM documents_fts');
    echo json_encode([
        'status' => 'ok',
        'app' => 'sanctum-docs',
        'version' => DOCS_APP_VERSION,
        'db_ok' => true,
        'fts5_ok' => true,
        'time_utc' => docsUtcNow(),
    ]);
} catch (Throwable $e) {
    http_response_code(503);
    echo json_encode([
        'status' => 'error',
        'app' => 'sanctum-docs',
        'version' => DOCS_APP_VERSION,
        'db_ok' => false,
        'fts5_ok' => false,
    ]);
}
