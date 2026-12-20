<?php
require_once __DIR__ . '/../includes/api_auth.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $targetId = isset($in['user_id']) ? (int)$in['user_id'] : $actor['id'];
    $isAdmin = $actor['role'] === 'admin' && $actor['account_type'] === 'human';
    if (!$isAdmin && $targetId !== $actor['id']) {
        docsApiError('auth.forbidden', 'You may only update your own account.', 403);
    }
    $adminOnly = ['email', 'role', 'status', 'must_change_password'];
    $allowed = $isAdmin
        ? array_merge($adminOnly, ['display_name', 'password', 'timezone', 'skin_slug'])
        : ['display_name', 'timezone', 'skin_slug'];
    if (!$isAdmin && array_intersect_key($in, array_flip(array_merge($adminOnly, ['password'])))) {
        docsApiError('auth.forbidden', 'Only display_name, timezone and skin_slug can be changed on your own account.', 403);
    }
    $fields = array_intersect_key($in, array_flip($allowed));
    if (!$fields) {
        docsApiError('validation.no_changes', 'No updatable fields supplied.', 400);
    }
    if ($targetId === $actor['id'] && $isAdmin
        && ((isset($fields['role']) && $fields['role'] !== 'admin')
            || (isset($fields['status']) && $fields['status'] !== 'active'))) {
        docsApiError('validation.self_lockout', 'You cannot demote or disable your own admin account.', 400);
    }
    try {
        $updated = docsUpdateUser($targetId, $fields);
    } catch (InvalidArgumentException $e) {
        $exists = str_contains($e->getMessage(), 'already exists');
        docsApiError($exists ? 'user.exists' : 'validation.invalid', $e->getMessage(), $exists ? 409 : 400);
    }
    if ($updated === null) {
        docsApiError('user.not_found', 'User not found.', 404);
    }
    docsAuditLog($actor['id'], 'user.update', 'user', $targetId, ['fields' => array_keys($fields)]);
    docsApiSuccess(['user' => $updated]);
} catch (DocsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    docsApiError('server.error', 'Internal server error.', 500);
}
