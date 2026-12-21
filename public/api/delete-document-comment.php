<?php
require_once __DIR__ . '/../includes/comments.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST', 'DELETE');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $id = docsApiId($in);
    $row = docsRequireCommentRow($id, docsGetDb());
    docsRequireCommentWrite($actor, null, docsDocumentFolderId((int)$row['document_id']));
    $comment = docsDeleteComment($id, (int)$actor['id']);
    docsAuditLog($actor['id'], 'comment.delete', 'document_comment', $comment['id'], ['document_id' => $comment['document_id']]);
    docsApiSuccess(['comment' => $comment]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
