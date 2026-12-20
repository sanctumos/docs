<?php
require_once __DIR__ . '/../includes/api_auth.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    $user = docsRequireApiAuth();
    $isAdmin = $user['role'] === 'admin' && $user['account_type'] === 'human';
    $target = $user['id'];
    if (isset($_GET['user_id']) && $_GET['user_id'] !== '') {
        if ((int)$_GET['user_id'] !== $user['id']) {
            docsRequireAdmin($user);
        }
        $target = (int)$_GET['user_id'];
    } elseif ($isAdmin && isset($_GET['all'])) {
        $target = null;
    }
    // companion_bridge keys are never exposed over the API.
    $keys = docsListApiKeys($target, false);
    docsApiSuccess(['api_keys' => $keys], ['count' => count($keys)]);
} catch (DocsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    docsApiError('server.error', 'Internal server error.', 500);
}
