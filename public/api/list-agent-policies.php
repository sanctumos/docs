<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    $actor = docsRequireApiAuth();
    docsRequireAdmin($actor);
    $agentId = isset($_GET['agent_user_id']) && $_GET['agent_user_id'] !== '' ? docsApiId($_GET, 'agent_user_id') : null;
    $policies = docsListAgentPolicies($agentId);
    docsApiSuccess(['policies' => $policies], ['count' => count($policies)]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
