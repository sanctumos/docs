<?php
// Sanctum Docs - companion bridge v1: reply
require_once __DIR__ . '/../../../includes/companion_bridge.php';
docsSendSecurityHeaders(true);

try {
    docsCompanionApiReply();
} catch (Throwable $e) {
    docsCompanionApiHandleException($e);
}
