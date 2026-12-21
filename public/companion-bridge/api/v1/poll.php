<?php
// Sanctum Docs - companion bridge v1: poll
require_once __DIR__ . '/../../../includes/companion_bridge.php';
docsSendSecurityHeaders(true);

try {
    docsCompanionApiPoll();
} catch (Throwable $e) {
    docsCompanionApiHandleException($e);
}
