<?php
require_once __DIR__ . '/../includes/sharing.php';
require_once __DIR__ . '/../includes/rate_limit.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $db = docsGetDb();
    docsRequireUserHourlyLimit($db, 'share', (int)$actor['id'], 60);
    $in = docsRequestInput();
    $share = docsEnableShare($db, $actor, docsApiId($in, 'document_id'), [
        'expires_at' => $in['expires_at'] ?? null,
        'expires_in_hours' => $in['expires_in_hours'] ?? null,
    ]);
    docsApiSuccess($share);
} catch (Throwable $e) {
    docsApiHandleExceptionRl($e);
}
