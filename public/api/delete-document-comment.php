<?php
require_once __DIR__ . '/../includes/comments.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST', 'DELETE');
    $actor = docsRequireApiAuth();
    docsRequireCommentWrite($actor);
    $in = docsRequestInput();
    $comment = docsDeleteComment(docsApiId($in), (int)$actor['id']);
    docsAuditLog($actor['id'], 'comment.delete', 'document_comment', $comment['id'], ['document_id' => $comment['document_id']]);
    docsApiSuccess(['comment' => $comment]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
