<?php
// Sanctum Docs - companion bridge v1: threads
require_once __DIR__ . '/../../../includes/companion_bridge.php';
docsSendSecurityHeaders(true);

try {
    docsCompanionApiThreads();
} catch (Throwable $e) {
    docsCompanionApiHandleException($e);
}
