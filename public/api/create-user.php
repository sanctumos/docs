<?php
require_once __DIR__ . '/../includes/api_auth.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    docsRequireAdmin($actor);
    $in = docsRequestInput();
    try {
        $new = docsCreateUser($in);
    } catch (InvalidArgumentException $e) {
        $exists = str_contains($e->getMessage(), 'already exists');
        docsApiError($exists ? 'user.exists' : 'validation.invalid', $e->getMessage(), $exists ? 409 : 400);
    }
    docsAuditLog($actor['id'], 'user.create', 'user', $new['id'], [
        'username' => $new['username'], 'role' => $new['role'], 'account_type' => $new['account_type'],
    ]);
    docsApiSuccess(['user' => $new], [], 201);
} catch (DocsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    docsApiError('server.error', 'Internal server error.', 500);
}
