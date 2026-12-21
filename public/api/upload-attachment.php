<?php
require_once __DIR__ . '/../includes/attachments.php';
require_once __DIR__ . '/../includes/rate_limit.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $db = docsGetDb();
    docsRequireUserHourlyLimit($db, 'upload', (int)$actor['id'], 60);
    $in = docsRequestInput();
    $documentId = docsApiId($in, 'document_id');
    $file = $_FILES['file'] ?? null;
    if (!is_array($file) || !isset($file['tmp_name']) || is_array($file['tmp_name'])) {
        throw new DocsValidationException('Multipart field "file" is required.', 'attachment.missing_file');
    }
    if (!docsTestMode() && ($file['error'] ?? 0) === UPLOAD_ERR_OK && !is_uploaded_file((string)$file['tmp_name'])) {
        throw new DocsValidationException('Invalid upload.', 'attachment.missing_file');
    }
    docsApiSuccess(['attachment' => docsUploadAttachment($db, $actor, $documentId, $file)], [], 201);
} catch (Throwable $e) {
    docsApiHandleExceptionRl($e);
}
