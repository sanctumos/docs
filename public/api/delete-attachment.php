<?php
require_once __DIR__ . '/../includes/attachments.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST', 'DELETE');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    docsApiSuccess(docsDeleteAttachment(docsGetDb(), $actor, docsApiId($in, 'id')));
} catch (Throwable $e) {
    docsApiHandleException($e);
}
