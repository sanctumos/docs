<?php
// Sanctum Docs - agent policy engine. Levels: read_only | propose | full_manage.
// Resolution for (agent, folder): folder row beats the global row (folder_id NULL); no row = propose.
// Humans are never constrained by agent_policies. Only full_manage may write canonical content.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/folders.php';

const DOCS_POLICY_LEVELS = ['read_only', 'propose', 'full_manage'];
const DOCS_POLICY_DEFAULT = 'propose';

/** @return array<string,mixed> */
function docsShapePolicy(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'agent_user_id' => (int)$r['agent_user_id'],
        'folder_id' => $r['folder_id'] === null ? null : (int)$r['folder_id'],
        'level' => (string)$r['level'],
        'max_proposals_per_hour' => (int)$r['max_proposals_per_hour'],
        'allow_public_share' => (bool)$r['allow_public_share'],
        'created_at' => (string)$r['created_at'],
        'updated_at' => (string)$r['updated_at'],
    ];
}

/** Exact stored policy row for (agent, folder|null), or null. */
function docsGetPolicyRow(int $agentUserId, ?int $folderId, ?PDO $db = null): ?array
{
    $db = $db ?? docsGetDb();
    $stmt = $db->prepare(
        'SELECT * FROM agent_policies WHERE agent_user_id = :u AND '
        . ($folderId === null ? 'folder_id IS NULL' : 'folder_id = :f')
    );
    $stmt->execute($folderId === null ? [':u' => $agentUserId] : [':u' => $agentUserId, ':f' => $folderId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : docsShapePolicy($row);
}

/** Effective level: folder override, else global, else 'propose'. */
function docsResolveAgentPolicyLevel(int $agentUserId, ?int $folderId = null, ?PDO $db = null): string
{
    $db = $db ?? docsGetDb();
    if ($folderId !== null) {
        $row = docsGetPolicyRow($agentUserId, $folderId, $db);
        if ($row !== null) {
            return $row['level'];
        }
    }
    $row = docsGetPolicyRow($agentUserId, null, $db);
    return $row === null ? DOCS_POLICY_DEFAULT : $row['level'];
}

/**
 * Create or update a policy (idempotent upsert).
 *
 * @throws DocsValidationException invalid level / target not an agent
 * @throws DocsNotFoundException unknown user or folder
 */
function docsSetAgentPolicy(
    int $agentUserId,
    ?int $folderId,
    string $level,
    ?PDO $db = null,
    ?bool $allowPublicShare = null,
    ?int $maxProposalsPerHour = null
): array {
    $db = $db ?? docsGetDb();
    if (!in_array($level, DOCS_POLICY_LEVELS, true)) {
        throw new DocsValidationException('level must be one of: ' . implode(', ', DOCS_POLICY_LEVELS) . '.', 'validation.invalid_level');
    }
    $user = docsGetUserById($agentUserId, $db);
    if ($user === null) {
        throw new DocsNotFoundException('Agent user not found.', 'user.not_found');
    }
    if (($user['account_type'] ?? '') !== 'agent') {
        throw new DocsValidationException('Policies can only be set for agent accounts.', 'validation.not_agent');
    }
    if ($folderId !== null) {
        docsRequireFolder($folderId, $db);
    }
    if ($maxProposalsPerHour !== null && ($maxProposalsPerHour < 1 || $maxProposalsPerHour > 100000)) {
        throw new DocsValidationException('max_proposals_per_hour must be a positive integer.', 'validation.invalid_max_proposals_per_hour');
    }
    $now = docsUtcNow();
    $existing = docsGetPolicyRow($agentUserId, $folderId, $db);
    if ($existing === null) {
        $db->prepare(
            'INSERT INTO agent_policies (agent_user_id, folder_id, level, max_proposals_per_hour, allow_public_share, created_at, updated_at)
             VALUES (:u, :f, :l, :m, :s, :t, :t)'
        )->execute([
            ':u' => $agentUserId, ':f' => $folderId, ':l' => $level, ':t' => $now,
            ':m' => $maxProposalsPerHour ?? 60, ':s' => $allowPublicShare === true ? 1 : 0,
        ]);
    } else {
        // Omitted optional fields keep their stored value.
        $db->prepare('UPDATE agent_policies SET level = :l, max_proposals_per_hour = :m, allow_public_share = :s, updated_at = :t WHERE id = :id')
            ->execute([
                ':l' => $level, ':t' => $now, ':id' => $existing['id'],
                ':m' => $maxProposalsPerHour ?? $existing['max_proposals_per_hour'],
                ':s' => ($allowPublicShare ?? $existing['allow_public_share']) ? 1 : 0,
            ]);
    }
    return docsGetPolicyRow($agentUserId, $folderId, $db);
}

/** Effective allow_public_share: folder row beats global row; no row = denied. */
function docsResolveAgentAllowPublicShare(int $agentUserId, ?int $folderId = null, ?PDO $db = null): bool
{
    $db = $db ?? docsGetDb();
    if ($folderId !== null) {
        $row = docsGetPolicyRow($agentUserId, $folderId, $db);
        if ($row !== null) {
            return $row['allow_public_share'];
        }
    }
    $row = docsGetPolicyRow($agentUserId, null, $db);
    return $row !== null && $row['allow_public_share'];
}

/** @return list<array<string,mixed>> */
function docsListAgentPolicies(?int $agentUserId = null, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $sql = 'SELECT * FROM agent_policies' . ($agentUserId !== null ? ' WHERE agent_user_id = :u' : '')
        . ' ORDER BY agent_user_id, COALESCE(folder_id, 0)';
    $stmt = $db->prepare($sql);
    $stmt->execute($agentUserId !== null ? [':u' => $agentUserId] : []);
    return array_map('docsShapePolicy', $stmt->fetchAll(PDO::FETCH_ASSOC));
}
