<?php
require_once __DIR__ . '/../includes/api_auth.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $user = docsRequireSession();
    docsRequireCsrf();
    docsAuditLog($user['id'], 'auth.logout', 'user', $user['id']);
    docsLogout();
    docsApiSuccess(['logged_out' => true]);
} catch (DocsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    docsApiError('server.error', 'Internal server error.', 500);
}
