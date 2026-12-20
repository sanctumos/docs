<?php
require_once __DIR__ . '/includes/security_headers.php';
docsSendSecurityHeaders();
header('Content-Type: text/plain; charset=utf-8');
echo "Sanctum Docs\nLocal only. No UI yet; see /api/health.php.\n";
