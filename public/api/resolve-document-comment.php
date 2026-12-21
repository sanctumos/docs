<?php
require_once __DIR__ . '/../includes/comments.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    docsRequireCommentWrite($actor);
    $in = docsRequestInput();
    $comment = docsSetCommentResolved(docsApiId($in), true);
    docsAuditLog($actor['id'], 'comment.resolve', 'document_comment', $comment['id'], ['document_id' => $comment['document_id']]);
    docsApiSuccess(['comment' => $comment]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
