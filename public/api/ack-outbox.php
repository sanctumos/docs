<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $id = docsApiId($in, isset($in['event_id']) ? 'event_id' : 'id');
    docsApiSuccess(['event' => docsAckOutboxEvent($id, (int)$actor['id'])]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
