<?php
require_once __DIR__ . '/../includes/api_auth.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    $user = docsRequireSession();
    docsApiSuccess(['user' => $user, 'csrf_token' => docsCsrfToken()]);
} catch (DocsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    docsApiError('server.error', 'Internal server error.', 500);
}
