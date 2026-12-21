<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    $actor = docsRequireApiAuth();
    docsApiSuccess(['webhooks' => docsListWebhooks($actor)]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
