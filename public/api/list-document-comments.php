<?php
require_once __DIR__ . '/../includes/comments.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    docsRequireApiAuth();
    $flag = static fn(string $k): bool => filter_var($_GET[$k] ?? false, FILTER_VALIDATE_BOOLEAN);
    $items = docsListComments(docsApiId($_GET, 'document_id'), $flag('include_resolved'), $flag('include_trashed'), $flag('html'));
    docsApiSuccess(['comments' => $items], ['count' => count($items)]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
