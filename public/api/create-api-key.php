<?php
require_once __DIR__ . '/../includes/api_auth.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $targetId = isset($in['user_id']) ? (int)$in['user_id'] : $actor['id'];
    if ($targetId !== $actor['id']) {
        docsRequireAdmin($actor);
    } elseif (!($actor['role'] === 'admin' && $actor['account_type'] === 'human')) {
        docsRequireHuman($actor);
    }
    $name = trim((string)($in['name'] ?? ''));
    $scopes = $in['scopes'] ?? [];
    if ($name === '' || mb_strlen($name) > 100) {
        docsApiError('validation.invalid_name', 'name is required (max 100 characters).', 400);
    }
    if (!is_array($scopes)) {
        docsApiError('validation.invalid_scopes', 'scopes must be an array of strings.', 400);
    }
    if (docsGetUserById($targetId) === null) {
        docsApiError('user.not_found', 'User not found.', 404);
    }
    $key = docsCreateApiKey($targetId, $name, $scopes);
    docsAuditLog($actor['id'], 'api_key.create', 'api_key', $key['id'], [
        'user_id' => $targetId, 'name' => $name, 'key_prefix' => $key['key_prefix'],
    ]);
    docsApiSuccess(['api_key' => $key], ['note' => 'Store this key now; it cannot be shown again.'], 201);
} catch (DocsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    docsApiError('server.error', 'Internal server error.', 500);
}
