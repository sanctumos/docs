<?php
// Sanctum Docs - companion bridge v1: messages
require_once __DIR__ . '/../../../includes/companion_bridge.php';
docsSendSecurityHeaders(true);

try {
    docsCompanionApiMessages();
} catch (Throwable $e) {
    docsCompanionApiHandleException($e);
}
