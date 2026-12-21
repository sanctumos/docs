<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST', 'DELETE');
    $actor = docsRequireApiAuth();
    $id = docsApiId(docsRequestInput());
    docsDeleteWebhook($actor, $id);
    docsApiSuccess(['deleted' => true, 'id' => $id]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
