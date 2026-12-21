<?php
// Sanctum Docs - `/` goes to the admin shell (which sends signed-out visitors to the sign-in page).
require_once __DIR__ . '/includes/security_headers.php';
docsSendSecurityHeaders();
if (!headers_sent()) {
    header('Location: /admin/', true, 302);
    header('Content-Type: text/html; charset=utf-8');
}
echo "<!DOCTYPE html>\n<title>Sanctum Docs</title>\n<p>Sanctum Docs has moved to <a href=\"/admin/\">/admin/</a>.</p>\n";
