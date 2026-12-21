<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    docsApiSuccess(['webhook' => docsCreateWebhook($actor, docsRequestInput())], [], 201);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
