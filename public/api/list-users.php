<?php
require_once __DIR__ . '/../includes/api_auth.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    $user = docsRequireApiAuth();
    docsRequireAdmin($user);
    $type = isset($_GET['account_type']) ? (string)$_GET['account_type'] : '';
    if ($type !== '' && !in_array($type, ['human', 'agent'], true)) {
        docsApiError('validation.invalid_account_type', 'account_type must be human or agent.', 400);
    }
    $users = docsListUsers([
        'account_type' => $type,
        'include_disabled' => filter_var($_GET['include_disabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
    ]);
    docsApiSuccess(['users' => $users], ['count' => count($users)]);
} catch (DocsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    docsApiError('server.error', 'Internal server error.', 500);
}
