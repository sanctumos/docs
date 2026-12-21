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
    $share = null;
    if (array_key_exists('allow_public_share', $in)) {
        $share = filter_var($in['allow_public_share'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($share === null) {
            throw new DocsValidationException('allow_public_share must be a boolean.', 'validation.invalid_allow_public_share');
        }
    }
    $max = null;
    if (array_key_exists('max_proposals_per_hour', $in)) {
        $v = $in['max_proposals_per_hour'];
        if (!is_int($v) && !(is_string($v) && preg_match('/^\d+$/', $v) === 1)) {
            throw new DocsValidationException('max_proposals_per_hour must be a positive integer.', 'validation.invalid_max_proposals_per_hour');
        }
        $max = (int)$v;
    }
    $policy = docsSetAgentPolicy($agentId, $folderId, $level, null, $share, $max);
    docsAuditLog($actor['id'], 'agent_policy.set', 'agent_policy', $policy['id'], [
        'agent_user_id' => $agentId, 'folder_id' => $folderId, 'level' => $level,
        'allow_public_share' => $policy['allow_public_share'], 'max_proposals_per_hour' => $policy['max_proposals_per_hour'],
    ]);
    docsApiSuccess(['policy' => $policy]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
