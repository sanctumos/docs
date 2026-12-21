<?php
require_once __DIR__ . '/../includes/attachments.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    docsRequireApiAuth();
    $items = docsListAttachments(docsGetDb(), docsApiId($_GET, 'document_id'));
    docsApiSuccess(['attachments' => $items], ['count' => count($items)]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
