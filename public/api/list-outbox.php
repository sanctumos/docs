<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    docsRequireApiAuth();
    $events = docsListOutboxEvents($_GET);
    docsApiSuccess(['events' => $events], ['count' => count($events), 'last_id' => $events ? end($events)['id'] : null]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
