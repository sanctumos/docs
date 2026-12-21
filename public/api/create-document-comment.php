<?php
require_once __DIR__ . '/../includes/comments.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $documentId = docsApiId($in, 'document_id');
    docsRequireCommentWrite($actor, null, docsDocumentFolderId($documentId));
    $comment = docsCreateComment($documentId, $in['body_md'] ?? null, (int)$actor['id']);
    docsAuditLog($actor['id'], 'comment.create', 'document_comment', $comment['id'], ['document_id' => $comment['document_id']]);
    docsApiSuccess(['comment' => $comment], [], 201);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
