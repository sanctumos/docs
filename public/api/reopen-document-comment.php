<?php
require_once __DIR__ . '/../includes/comments.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $id = docsApiId($in);
    $row = docsRequireCommentRow($id, docsGetDb());
    docsRequireCommentWrite($actor, null, docsDocumentFolderId((int)$row['document_id']));
    $comment = docsSetCommentResolved($id, false);
    docsAuditLog($actor['id'], 'comment.reopen', 'document_comment', $comment['id'], ['document_id' => $comment['document_id']]);
    docsApiSuccess(['comment' => $comment]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
