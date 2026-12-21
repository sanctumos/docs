<?php
require_once __DIR__ . '/../includes/attachments.php';
require_once __DIR__ . '/../includes/rate_limit.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    docsRequireApiAuth();
    $a = docsGetAttachmentForDownload(docsGetDb(), (int)($_GET['id'] ?? 0));
    $fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $a['file_name']) ?: 'image';
    header('Content-Type: ' . $a['mime_type']);
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Content-Disposition: inline; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($a['file_name']));
    header('Content-Length: ' . filesize($a['path']));
    header('Cache-Control: private, max-age=300');
    readfile($a['path']);
    exit();
} catch (Throwable $e) {
    docsApiHandleExceptionRl($e);
}
