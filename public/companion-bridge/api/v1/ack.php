<?php
// Sanctum Docs - companion bridge v1: ack
require_once __DIR__ . '/../../../includes/companion_bridge.php';
docsSendSecurityHeaders(true);

try {
    docsCompanionApiAck();
} catch (Throwable $e) {
    docsCompanionApiHandleException($e);
}
