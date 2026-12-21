<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    $in = docsRequestInput();
    $id = docsApiId($in);
    docsRequireCanonicalWriteIn($actor, [docsDocumentFolderId($id)]);
    $version = docsApiId($in, 'version');
    $expected = isset($in['expected_version']) && is_numeric($in['expected_version']) ? (int)$in['expected_version'] : null;
    $doc = docsRestoreRevision($id, $version, $actor['id'], $expected);
    docsAuditLog($actor['id'], 'document.revision_restore', 'document', $id, ['restored_version' => $version, 'version' => $doc['version']]);
    docsApiSuccess(['document' => $doc]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
