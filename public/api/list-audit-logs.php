<?php
require_once __DIR__ . '/../includes/api_auth.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    $user = docsRequireApiAuth();
    docsRequireAdmin($user);
    $logs = docsListAuditLogs([
        'actor_user_id' => $_GET['actor_user_id'] ?? null,
        'action' => $_GET['action'] ?? null,
        'entity_type' => $_GET['entity_type'] ?? null,
        'entity_id' => $_GET['entity_id'] ?? null,
        'limit' => $_GET['limit'] ?? null,
        'offset' => $_GET['offset'] ?? null,
    ]);
    docsApiSuccess(['audit_logs' => $logs], ['count' => count($logs)]);
} catch (DocsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    docsApiError('server.error', 'Internal server error.', 500);
}
