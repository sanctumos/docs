<?php
require_once __DIR__ . '/../includes/comments.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    docsRequireCommentWrite($actor);
    $in = docsRequestInput();
    $comment = docsCreateComment(docsApiId($in, 'document_id'), $in['body_md'] ?? null, (int)$actor['id']);
    docsAuditLog($actor['id'], 'comment.create', 'document_comment', $comment['id'], ['document_id' => $comment['document_id']]);
    docsApiSuccess(['comment' => $comment], [], 201);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
