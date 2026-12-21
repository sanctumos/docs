<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Unit;

use PDO;
use SanctumDocs\Tests\TestCase;

final class AgentPoliciesTest extends TestCase
{
    private PDO $db;
    private int $humanId;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__docs_test_mode'] = true;
        $_SESSION = [];
        $_GET = [];
        require_once __DIR__ . '/../../../public/includes/api_auth.php';
        require_once __DIR__ . '/../../../public/includes/documents.php';
        $this->db = $this->memDb();
        $GLOBALS['__docs_db'] = $this->db;
        docsEnsureUnfiledFolder($this->db);
        $this->humanId = docsCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123'], $this->db)['id'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__docs_db'], $GLOBALS['__docs_test_mode']);
        parent::tearDown();
    }

    private function agent(): array
    {
        $n = random_int(1, 999999);
        return docsCreateUser(['username' => "bot$n", 'email' => "bot$n@example.com", 'account_type' => 'agent'], $this->db);
    }

    public function testDefaultSeedIsProposeAndCannotWrite(): void
    {
        $a = $this->agent();
        $this->assertSame('propose', docsResolveAgentPolicyLevel($a['id'], null, $this->db));
        $this->assertFalse(docsCanWriteCanonical($a, $this->db));
    }

    public function testMissingPolicyIsPropose(): void
    {
        $a = $this->agent();
        $this->db->exec('DELETE FROM agent_policies');
        $this->assertNull(docsGetPolicyRow($a['id'], null, $this->db));
        $this->assertSame('propose', docsResolveAgentPolicyLevel($a['id'], 5, $this->db));
        $this->assertFalse(docsCanWriteCanonical($a, $this->db, 5));
    }

    public function testHumanUnconstrained(): void
    {
        $h = docsGetUserById($this->humanId, $this->db);
        $this->assertTrue(docsCanWriteCanonical($h, $this->db, 1));
    }

    public function testFolderOverrideGrantAndDeny(): void
    {
        $a = $this->agent();
        $f = docsCreateFolder(['name' => 'Wiki'], $this->db);
        $g = docsCreateFolder(['name' => 'Locked'], $this->db);
        docsSetAgentPolicy($a['id'], $f['id'], 'full_manage', $this->db);
        $this->assertTrue(docsCanWriteCanonical($a, $this->db, $f['id']));
        $this->assertFalse(docsCanWriteCanonical($a, $this->db, $g['id']), 'other folder falls back to global propose');
        $this->assertFalse(docsCanWriteCanonical($a, $this->db));

        docsSetAgentPolicy($a['id'], null, 'full_manage', $this->db);
        docsSetAgentPolicy($a['id'], $g['id'], 'read_only', $this->db);
        $this->assertFalse(docsCanWriteCanonical($a, $this->db, $g['id']));
        $this->assertTrue(docsCanWriteCanonical($a, $this->db, $f['id']));
        $this->assertTrue(docsCanWriteCanonical($a, $this->db));
        try {
            docsRequireCanonicalWriteIn($a, [$f['id'], $g['id']], $this->db);
            $this->fail('expected forbidden');
        } catch (\DocsForbiddenException $e) {
            $this->assertSame('policy.write_denied', $e->errorCode);
        }
        docsRequireCanonicalWriteIn($a, [$f['id'], null], $this->db);
    }

    public function testSetIsIdempotentUpsert(): void
    {
        $a = $this->agent();
        $p1 = docsSetAgentPolicy($a['id'], null, 'read_only', $this->db);
        $p2 = docsSetAgentPolicy($a['id'], null, 'read_only', $this->db);
        $this->assertSame($p1['id'], $p2['id']);
        $this->assertSame('read_only', $p2['level']);
        $f = docsCreateFolder(['name' => 'F'], $this->db);
        $p3 = docsSetAgentPolicy($a['id'], $f['id'], 'propose', $this->db);
        $this->assertNotSame($p1['id'], $p3['id']);
        $this->assertCount(2, docsListAgentPolicies($a['id'], $this->db));
        $this->assertGreaterThanOrEqual(2, count(docsListAgentPolicies(null, $this->db)));
    }

    public function testValidation(): void
    {
        $a = $this->agent();
        $cases = [
            [fn() => docsSetAgentPolicy($a['id'], null, 'inbox_capture', $this->db), 'DocsValidationException'],
            [fn() => docsSetAgentPolicy($this->humanId, null, 'propose', $this->db), 'DocsValidationException'],
            [fn() => docsSetAgentPolicy(99999, null, 'propose', $this->db), 'DocsNotFoundException'],
            [fn() => docsSetAgentPolicy($a['id'], 99999, 'propose', $this->db), 'DocsNotFoundException'],
        ];
        foreach ($cases as [$fn, $cls]) {
            try {
                $fn();
                $this->fail("expected $cls");
            } catch (\Throwable $e) {
                $this->assertInstanceOf($cls, $e);
            }
        }
    }

    public function testDocumentFolderHelpers(): void
    {
        $d = docsCreateDocument(['title' => 'T'], $this->humanId, $this->db);
        $this->assertSame($d['folder_id'], docsDocumentFolderId($d['id'], $this->db));
        $this->assertNull(docsDocumentFolderId(99999, $this->db));
        $this->assertSame(7, docsInputFolderId(['folder_id' => '7'], 'folder_id'));
        $this->assertNull(docsInputFolderId(['folder_id' => ''], 'folder_id'));
        $this->assertNull(docsInputFolderId([], 'folder_id'));
    }
}
