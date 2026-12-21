<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST', 'PUT', 'PATCH');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    docsApiSuccess(['webhook' => docsUpdateWebhook($actor, docsApiId($in), $in)]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
