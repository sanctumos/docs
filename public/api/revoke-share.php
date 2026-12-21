<?php
require_once __DIR__ . '/../includes/sharing.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    docsApiSuccess(docsRevokeShare(docsGetDb(), $actor, docsApiId($in, 'document_id')));
} catch (Throwable $e) {
    docsApiHandleException($e);
}
