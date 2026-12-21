<?php
// Sanctum Docs - companion bridge v1: health
require_once __DIR__ . '/../../../includes/companion_bridge.php';
docsSendSecurityHeaders(true);

try {
    docsCompanionApiHealth();
} catch (Throwable $e) {
    docsCompanionApiHandleException($e);
}
