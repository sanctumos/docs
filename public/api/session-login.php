<?php
require_once __DIR__ . '/../includes/api_auth.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $in = docsRequestInput();
    $login = trim((string)($in['username'] ?? $in['email'] ?? ''));
    $password = (string)($in['password'] ?? '');
    if ($login === '' || $password === '') {
        docsApiError('validation.missing_fields', 'username (or email) and password are required.', 400);
    }
    $user = docsLogin($login, $password);
    if ($user === null) {
        docsAuditLog(null, 'auth.login_failed', 'user', null, ['login' => mb_substr($login, 0, 100)]);
        docsApiError('auth.invalid_credentials', 'Invalid username or password.', 401);
    }
    docsAuditLog($user['id'], 'auth.login', 'user', $user['id']);
    docsApiSuccess(['user' => $user, 'csrf_token' => docsCsrfToken()]);
} catch (DocsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    docsApiError('server.error', 'Internal server error.', 500);
}
