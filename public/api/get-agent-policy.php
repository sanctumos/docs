<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    $actor = docsRequireApiAuth();
    docsRequireAdmin($actor);
    $agentId = docsApiId($_GET, 'agent_user_id');
    $folderId = docsInputFolderId($_GET, 'folder_id');
    $user = docsGetUserById($agentId);
    if ($user === null) {
        throw new DocsNotFoundException('Agent user not found.', 'user.not_found');
    }
    if ($user['account_type'] !== 'agent') {
        throw new DocsValidationException('Policies apply to agent accounts only.', 'validation.not_agent');
    }
    if ($folderId !== null) {
        docsRequireFolder($folderId);
    }
    $row = docsGetPolicyRow($agentId, $folderId);
    docsApiSuccess([
        'policy' => $row,
        'effective_level' => docsResolveAgentPolicyLevel($agentId, $folderId),
    ]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
