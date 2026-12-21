<?php
require_once __DIR__ . '/../includes/sharing.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    docsRequireApiAuth();
    $items = docsListShares(docsGetDb());
    docsApiSuccess(['shares' => $items], ['count' => count($items)]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
