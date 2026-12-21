<?php
require_once __DIR__ . '/../includes/documents.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    $actor = docsRequireApiAuth();
    docsRequireAdmin($actor);
    $in = docsRequestInput();
    $agentId = docsApiId($in, 'agent_user_id');
    $folderId = docsInputFolderId($in, 'folder_id');
    if (isset($in['folder_id']) && $in['folder_id'] !== '' && $folderId === null) {
        throw new DocsValidationException('folder_id must be numeric or null.', 'validation.invalid_folder_id');
    }
    $level = is_string($in['level'] ?? null) ? $in['level'] : '';
    $policy = docsSetAgentPolicy($agentId, $folderId, $level);
    docsAuditLog($actor['id'], 'agent_policy.set', 'agent_policy', $policy['id'], [
        'agent_user_id' => $agentId, 'folder_id' => $folderId, 'level' => $level,
    ]);
    docsApiSuccess(['policy' => $policy]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
