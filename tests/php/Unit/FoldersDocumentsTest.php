<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Unit;

use PDO;
use SanctumDocs\Tests\TestCase;

final class FoldersDocumentsTest extends TestCase
{
    private PDO $db;
    private array $unfiled;
    private int $uid;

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
        $this->unfiled = docsEnsureUnfiledFolder($this->db);
        $this->uid = docsCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123'], $this->db)['id'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__docs_test_mode']);
        $_GET = [];
        parent::tearDown();
    }

    private function doc(string $title = 'Hello World', string $body = 'body', array $extra = []): array
    {
        return docsCreateDocument($extra + ['title' => $title, 'body_md' => $body, 'folder_id' => $this->unfiled['id']], $this->uid, $this->db);
    }

    private function fts(string $q): array
    {
        $s = $this->db->prepare('SELECT document_id FROM documents_fts WHERE documents_fts MATCH :q');
        $s->execute([':q' => $q]);
        return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
    }

    // ---------------------------------------------------------- folders

    public function testUnfiledFolderIdempotent(): void
    {
        $again = docsEnsureUnfiledFolder($this->db);
        $this->assertSame($this->unfiled['id'], $again['id']);
        $this->assertSame('/unfiled', $again['directory_path']);
        $this->assertTrue($again['is_unfiled']);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM folders')->fetchColumn());
    }

    public function testSlugHelpers(): void
    {
        $this->assertSame('hello-world', docsSlugify('  Hello, World!! '));
        $this->assertSame('untitled', docsSlugify('!!!'));
        $this->assertSame('ab', docsValidateSlug(' AB '));
        $this->expectException(\DocsValidationException::class);
        docsValidateSlug('bad slug');
    }

    public function testNestedFolders(): void
    {
        $a = docsCreateFolder(['name' => 'Projects'], $this->db);
        $b = docsCreateFolder(['name' => 'Alpha Team', 'parent_id' => $a['id']], $this->db);
        $c = docsCreateFolder(['name' => 'Notes', 'slug' => 'n', 'parent_id' => $b['id'], 'sort_order' => 3], $this->db);
        $this->assertNull($a['parent_id']);
        $this->assertSame('/projects', $a['directory_path']);
        $this->assertSame('/projects/alpha-team', $b['directory_path']);
        $this->assertSame('/projects/alpha-team/n', $c['directory_path']);
        $this->assertSame(3, $c['sort_order']);
        $list = docsListFolders(null, true, $this->db);
        $this->assertCount(4, $list);
        $kids = docsListFolders($a['id'], false, $this->db);
        $this->assertCount(1, $kids);
        $this->assertSame(1, $kids[0]['child_count']);
        $this->assertCount(2, docsListFolders(null, false, $this->db)); // Unfiled + Projects
    }

    public function testTopLevelFolderAndDefaultUnfiledDocument(): void
    {
        $db = $this->memDb();
        $f = docsCreateFolder(['name' => 'Top'], $db);
        $this->assertNull($f['parent_id']);
        $this->assertSame('/top', $f['directory_path']);
        $this->assertNull(docsGetUnfiledFolder($db));
        $uid = docsCreateUser(['username' => 'mem', 'email' => 'mem@example.com', 'password' => 'password-123'], $db)['id'];
        $doc = docsCreateDocument(['title' => 'x'], $uid, $db);
        $this->assertSame('/unfiled', $doc['folder_path']);
        $this->assertNotNull(docsGetUnfiledFolder($db));
    }

    public function testDuplicateSiblingSlugRejected(): void
    {
        docsCreateFolder(['name' => 'Dup'], $this->db);
        try {
            docsCreateFolder(['name' => 'Other', 'slug' => 'dup'], $this->db);
            $this->fail('expected conflict');
        } catch (\DocsConflictException $e) {
            $this->assertSame('folder.exists', $e->errorCode);
        }
        // same slug under a different parent is fine
        $p = docsCreateFolder(['name' => 'P'], $this->db);
        $this->assertSame('/p/dup', docsCreateFolder(['name' => 'Dup', 'parent_id' => $p['id']], $this->db)['directory_path']);
    }

    public function testFolderValidation(): void
    {
        foreach ([['name' => ''], ['name' => str_repeat('x', 201)], ['name' => 'ok', 'slug' => 'Bad Slug'], ['name' => 'ok', 'parent_id' => 999]] as $bad) {
            try {
                docsCreateFolder($bad, $this->db);
                $this->fail('expected failure');
            } catch (\DocsDomainException $e) {
                $this->assertNotSame('', $e->errorCode);
            }
        }
    }

    public function testUpdateFolderRenameMoveAndFtsPath(): void
    {
        $a = docsCreateFolder(['name' => 'A'], $this->db);
        $b = docsCreateFolder(['name' => 'B', 'parent_id' => $a['id']], $this->db);
        $x = docsCreateFolder(['name' => 'X'], $this->db);
        $d = $this->doc('Deep', 'findme', ['folder_id' => $b['id']]);
        $r = docsUpdateFolder($a['id'], ['name' => 'Alpha', 'slug' => 'alpha', 'sort_order' => 2], $this->db);
        $this->assertSame('/alpha', $r['directory_path']);
        $this->assertSame('/alpha/b', docsGetFolder($b['id'], $this->db)['directory_path']);
        $this->assertSame('/alpha/b', $this->db->query('SELECT folder_path FROM documents_fts')->fetchColumn());
        // move B under X
        $m = docsUpdateFolder($b['id'], ['parent_id' => $x['id']], $this->db);
        $this->assertSame('/x/b', $m['directory_path']);
        $this->assertSame('/x/b', docsGetDocument($d['id'], false, $this->db)['folder_path']);
        // name only: no path change
        $this->assertSame('/x/b', docsUpdateFolder($b['id'], ['name' => 'Bee'], $this->db)['directory_path']);
    }

    public function testUpdateFolderRejections(): void
    {
        $a = docsCreateFolder(['name' => 'A'], $this->db);
        $b = docsCreateFolder(['name' => 'B', 'parent_id' => $a['id']], $this->db);
        $c = docsCreateFolder(['name' => 'C'], $this->db);
        $cases = [
            [$this->unfiled['id'], ['slug' => 'other'], 'folder.unfiled_immutable'],
            [$a['id'], ['parent_id' => $b['id']], 'folder.cycle'],
            [$a['id'], ['parent_id' => $a['id']], 'folder.cycle'],
            [$c['id'], ['slug' => 'a'], 'folder.exists'],
            [$c['id'], ['name' => ''], 'validation.invalid_name'],
            [$c['id'], ['slug' => 'Bad Slug'], 'validation.invalid_slug'],
            [999, ['name' => 'x'], 'folder.not_found'],
        ];
        foreach ($cases as [$id, $fields, $code]) {
            try {
                docsUpdateFolder($id, $fields, $this->db);
                $this->fail("expected $code");
            } catch (\DocsDomainException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
        // null / empty parent_id is ignored
        $this->assertSame('/c', docsUpdateFolder($c['id'], ['parent_id' => null, 'name' => 'C2'], $this->db)['directory_path']);
    }

    public function testRollbackKeepsFolderPath(): void
    {
        $c = docsCreateFolder(['name' => 'C'], $this->db);
        $this->doc('d', 'b', ['folder_id' => $c['id']]);
        $this->db->exec('DROP TABLE documents_fts');
        try {
            docsUpdateFolder($c['id'], ['slug' => 'moved'], $this->db);
            $this->fail('expected PDOException');
        } catch (\PDOException) {
        }
        $this->assertSame('/c', docsGetFolder($c['id'], $this->db)['directory_path']);
    }

    public function testDeleteFolderRules(): void
    {
        $a = docsCreateFolder(['name' => 'A'], $this->db);
        $b = docsCreateFolder(['name' => 'B', 'parent_id' => $a['id']], $this->db);
        $d = $this->doc('Doc', 'x', ['folder_id' => $b['id']]);
        $expect = static function (callable $fn, string $code): void {
            try {
                $fn();
                self::fail("expected $code");
            } catch (\DocsDomainException $e) {
                self::assertSame($code, $e->errorCode);
            }
        };
        $expect(fn() => docsDeleteFolder($a['id'], $this->db), 'folder.not_empty');   // has child
        $expect(fn() => docsDeleteFolder($b['id'], $this->db), 'folder.not_empty');   // has live doc
        $expect(fn() => docsDeleteFolder($this->unfiled['id'], $this->db), 'folder.unfiled_immutable');
        $expect(fn() => docsDeleteFolder(999, $this->db), 'folder.not_found');
        docsTrashDocument($d['id'], $this->db);
        $expect(fn() => docsDeleteFolder($b['id'], $this->db), 'folder.not_empty'); // trash still blocks
        $this->db->prepare('DELETE FROM documents WHERE id = :id')->execute([':id' => $d['id']]);
        docsDeleteFolder($b['id'], $this->db);
        $this->assertNull(docsGetFolder($b['id'], $this->db));
        docsDeleteFolder($a['id'], $this->db);
    }

    public function testDeleteFolderRollsBackOnFailure(): void
    {
        $a = docsCreateFolder(['name' => 'A'], $this->db);
        $this->db->exec('CREATE TRIGGER blk BEFORE DELETE ON folders BEGIN SELECT RAISE(ABORT, \'no\'); END');
        try {
            docsDeleteFolder($a['id'], $this->db);
            $this->fail('expected PDOException');
        } catch (\PDOException) {
        }
        $this->assertNotNull(docsGetFolder($a['id'], $this->db));
    }

    // ---------------------------------------------------------- documents

    public function testCreateDocumentWritesVersion1AndRevision(): void
    {
        $d = $this->doc('My First Doc', "# Hi\n");
        $this->assertSame(1, $d['version']);
        $this->assertSame('my-first-doc', $d['slug']);
        $this->assertSame('/unfiled', $d['folder_path']);
        $this->assertSame("# Hi\n", $d['body_md']);
        $this->assertFalse($d['lease']['active']);
        $revs = docsListRevisions($d['id'], 50, 0, true, $this->db);
        $this->assertCount(1, $revs);
        $this->assertSame(1, $revs[0]['version']);
        $this->assertSame("# Hi\n", $revs[0]['body_md']);
        $this->assertSame('Created', $revs[0]['change_summary']);
    }

    public function testSlugCollisions(): void
    {
        $a = $this->doc('Same');
        $b = $this->doc('Same');
        $c = $this->doc('Same');
        $this->assertSame(['same', 'same-2', 'same-3'], [$a['slug'], $b['slug'], $c['slug']]);
        try {
            $this->doc('Other', '', ['slug' => 'same']);
            $this->fail('expected conflict');
        } catch (\DocsConflictException $e) {
            $this->assertSame('document.slug_exists', $e->errorCode);
        }
        $this->assertSame('same-2', docsGetDocumentBySlug($this->unfiled['id'], 'same-2', $this->db)['slug']);
        $this->assertNull(docsGetDocumentBySlug($this->unfiled['id'], 'nope', $this->db));
    }

    public function testCreateValidation(): void
    {
        foreach ([['title' => str_repeat('t', 301)], ['title' => 'ok', 'body_md' => 5], ['title' => 'ok', 'body_md' => str_repeat('x', 2000001)], ['title' => 'ok', 'folder_id' => 999], ['title' => 'ok', 'slug' => 'Bad Slug']] as $bad) {
            try {
                docsCreateDocument($bad, $this->uid, $this->db);
                $this->fail('expected failure');
            } catch (\DocsDomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM documents')->fetchColumn());
    }

    public function testCreateRollsBackOnFailure(): void
    {
        $this->db->exec('DROP TABLE documents_fts');
        try {
            $this->doc('x');
            $this->fail('expected PDOException');
        } catch (\PDOException) {
        }
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM documents')->fetchColumn());
    }

    public function testUpdateBumpsVersionAndCreatesRevision(): void
    {
        $d = $this->doc('T', 'one');
        $u = docsUpdateDocument($d['id'], ['expected_version' => 1, 'body_md' => 'two', 'change_summary' => 'edit'], $this->uid, $this->db);
        $this->assertSame(2, $u['version']);
        $this->assertSame('two', $u['body_md']);
        $this->assertSame('T', $u['title']);
        $revs = docsListRevisions($d['id'], 50, 0, false, $this->db);
        $this->assertSame([2, 1], array_column($revs, 'version'));
        $this->assertSame('edit', $revs[0]['change_summary']);
        $this->assertArrayNotHasKey('body_md', $revs[0]);
        // title-only update keeps the body
        $t = docsUpdateDocument($d['id'], ['expected_version' => 2, 'title' => 'T2'], $this->uid, $this->db);
        $this->assertSame('two', $t['body_md']);
        $this->assertSame(3, $t['version']);
    }

    public function testStaleExpectedVersionReturnsConflictWithSnapshot(): void
    {
        $d = $this->doc('T', 'one');
        docsUpdateDocument($d['id'], ['expected_version' => 1, 'body_md' => 'two'], $this->uid, $this->db);
        try {
            docsUpdateDocument($d['id'], ['expected_version' => 1, 'body_md' => 'clobber'], $this->uid, $this->db);
            $this->fail('expected conflict');
        } catch (\DocsConflictException $e) {
            $this->assertSame('document.version_conflict', $e->errorCode);
            $this->assertSame(2, $e->extra['document']['version']);
            $this->assertSame('two', $e->extra['document']['body_md']);
            $this->assertSame(2, $e->extra['current_version']);
        }
        $this->assertSame('two', docsRequireDocument($d['id'], false, $this->db)['body_md']);
        $this->assertCount(2, docsListRevisions($d['id'], 50, 0, false, $this->db));
    }

    public function testUpdateRejections(): void
    {
        $d = $this->doc('T', 'one');
        $other = $this->doc('Other');
        $cases = [
            [['body_md' => 'x'], 'validation.missing_expected_version'],
            [['expected_version' => 'abc'], 'validation.missing_expected_version'],
            [['expected_version' => 1, 'title' => str_repeat('t', 301)], 'validation.invalid_title'],
            [['expected_version' => 1, 'body_md' => []], 'validation.invalid_body'],
            [['expected_version' => 1, 'folder_id' => 999], 'folder.not_found'],
            [['expected_version' => 1, 'slug' => $other['slug']], 'document.slug_exists'],
        ];
        foreach ($cases as [$data, $code]) {
            try {
                docsUpdateDocument($d['id'], $data, $this->uid, $this->db);
                $this->fail("expected $code");
            } catch (\DocsDomainException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
        try {
            docsUpdateDocument(999, ['expected_version' => 1], $this->uid, $this->db);
            $this->fail('expected not found');
        } catch (\DocsNotFoundException $e) {
            $this->assertSame('document.not_found', $e->errorCode);
        }
        $this->assertSame(1, docsRequireDocument($d['id'], false, $this->db)['version']);
        $blank = docsUpdateDocument($d['id'], ['expected_version' => 1, 'title' => '  '], $this->uid, $this->db);
        $this->assertSame('Untitled', $blank['title']);
        $this->assertSame(2, $blank['version']);
    }

    public function testUpdateMoveAndSlug(): void
    {
        $f = docsCreateFolder(['name' => 'F'], $this->db);
        $d = $this->doc('Mover', 'content here');
        $u = docsUpdateDocument($d['id'], ['expected_version' => 1, 'folder_id' => $f['id'], 'slug' => 'moved'], $this->uid, $this->db);
        $this->assertSame($f['id'], $u['folder_id']);
        $this->assertSame('moved', $u['slug']);
        $this->assertSame('/f', $this->db->query('SELECT folder_path FROM documents_fts')->fetchColumn());
    }

    public function testTrashAndRestore(): void
    {
        $d = $this->doc('Trashy', 'uniqueword');
        $this->assertSame([$d['id']], $this->fts('uniqueword'));
        $t = docsTrashDocument($d['id'], $this->db);
        $this->assertNotNull($t['trashed_at']);
        $this->assertSame([], $this->fts('uniqueword'));
        $this->assertNull(docsGetDocument($d['id'], false, $this->db));
        $this->assertNotNull(docsGetDocument($d['id'], true, $this->db));
        $this->assertCount(0, docsListDocuments([], $this->db));
        $this->assertCount(1, docsListDocuments(['include_trashed' => true], $this->db));
        // updates to trashed docs are refused
        try {
            docsUpdateDocument($d['id'], ['expected_version' => 1, 'body_md' => 'x'], $this->uid, $this->db);
            $this->fail('expected conflict');
        } catch (\DocsConflictException $e) {
            $this->assertSame('document.trashed', $e->errorCode);
        }
        // trash twice -> not found (already hidden)
        try {
            docsTrashDocument($d['id'], $this->db);
            $this->fail('expected not found');
        } catch (\DocsNotFoundException) {
            $this->addToAssertionCount(1);
        }
        $r = docsRestoreDocument($d['id'], $this->db);
        $this->assertNull($r['trashed_at']);
        $this->assertSame(1, $r['version']);
        $this->assertSame([$d['id']], $this->fts('uniqueword'));
        // restoring a live document is refused
        try {
            docsRestoreDocument($d['id'], $this->db);
            $this->fail('expected conflict');
        } catch (\DocsConflictException $e) {
            $this->assertSame('document.not_trashed', $e->errorCode);
        }
    }

    public function testRestoreRenamesWhenSlugTaken(): void
    {
        $d = $this->doc('Same');
        docsTrashDocument($d['id'], $this->db);
        $this->doc('Same');
        $restored = docsRestoreDocument($d['id'], $this->db);
        $this->assertSame('same-2', $restored['slug']);
        $this->assertNull($restored['trashed_at']);
    }

    public function testEmptyTitleBecomesUntitled(): void
    {
        $d = docsCreateDocument(['title' => '  ', 'body_md' => 'x'], $this->uid, $this->db);
        $this->assertSame('Untitled', $d['title']);
        $this->assertSame('untitled', $d['slug']);
    }

    public function testFtsFollowsSaves(): void
    {
        $d = $this->doc('Title', 'alpha');
        $this->assertSame([$d['id']], $this->fts('alpha'));
        docsUpdateDocument($d['id'], ['expected_version' => 1, 'body_md' => 'bravo'], $this->uid, $this->db);
        $this->assertSame([], $this->fts('alpha'));
        $this->assertSame([$d['id']], $this->fts('bravo'));
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM documents_fts')->fetchColumn());
    }

    public function testListDocumentsFiltersAndShape(): void
    {
        $f = docsCreateFolder(['name' => 'F'], $this->db);
        $this->doc('A', 'aaa');
        $this->doc('B', 'bbb', ['folder_id' => $f['id']]);
        $this->assertCount(2, docsListDocuments([], $this->db));
        $in = docsListDocuments(['folder_id' => $f['id'], 'limit' => 1, 'offset' => 0], $this->db);
        $this->assertCount(1, $in);
        $this->assertArrayNotHasKey('body_md', $in[0]);
        $this->assertSame('bbb', docsListDocuments(['folder_id' => $f['id'], 'include_body' => true], $this->db)[0]['body_md']);
        $this->assertCount(1, docsListDocuments(['limit' => 1, 'offset' => 1], $this->db));
        $this->assertCount(0, docsListDocuments(['offset' => 10], $this->db));
    }

    // ---------------------------------------------------------- lease

    public function testLeaseAcquireRenewReleaseAndExpiry(): void
    {
        $bob = docsCreateUser(['username' => 'bob', 'email' => 'b@example.com', 'password' => 'password-123'], $this->db)['id'];
        $d = $this->doc();
        $l = docsAcquireLease($d['id'], $this->uid, false, $this->db);
        $this->assertTrue($l['lease']['active']);
        $this->assertSame($this->uid, $l['lease']['locked_by']);
        $ttl = strtotime($l['lease']['lock_expires_at']) - time();
        $this->assertGreaterThan(290, $ttl);
        $this->assertLessThanOrEqual(DOCS_LEASE_TTL_SECONDS, $ttl);

        // another user cannot take or renew it, but the holder may re-acquire
        foreach ([fn() => docsAcquireLease($d['id'], $bob, false, $this->db), fn() => docsRenewLease($d['id'], $bob, $this->db), fn() => docsReleaseLease($d['id'], $bob, false, $this->db)] as $fn) {
            try {
                $fn();
                $this->fail('expected conflict');
            } catch (\DocsConflictException $e) {
                $this->assertSame($this->uid, $e->extra['lease']['locked_by']);
            }
        }
        docsAcquireLease($d['id'], $this->uid, false, $this->db);
        $stolen = docsAcquireLease($d['id'], $bob, true, $this->db);
        $this->assertSame($bob, $stolen['lease']['locked_by']);
        docsAcquireLease($d['id'], $this->uid, true, $this->db);

        // Courtesy only: bob may still save with the right version
        $u = docsUpdateDocument($d['id'], ['expected_version' => 1, 'body_md' => 'bob was here'], $bob, $this->db);
        $this->assertSame(2, $u['version']);
        $this->assertTrue($u['lease']['active']);

        // renew extends from now
        $this->db->prepare('UPDATE documents SET lock_expires_at = :e WHERE id = :id')->execute([':e' => docsUtcPlus(10), ':id' => $d['id']]);
        $r = docsRenewLease($d['id'], $this->uid, $this->db);
        $this->assertGreaterThan(290, strtotime($r['lease']['lock_expires_at']) - time());

        // expiry == no lease
        $this->db->prepare('UPDATE documents SET lock_expires_at = :e WHERE id = :id')->execute([':e' => docsUtcPlus(-5), ':id' => $d['id']]);
        $e = docsRequireDocument($d['id'], false, $this->db);
        $this->assertFalse($e['lease']['active']);
        $this->assertNull($e['lease']['locked_by']);
        try {
            docsRenewLease($d['id'], $this->uid, $this->db);
            $this->fail('expected conflict');
        } catch (\DocsConflictException $ex) {
            $this->assertSame('lease.not_held', $ex->errorCode);
        }
        $this->assertTrue(docsAcquireLease($d['id'], $bob, false, $this->db)['lease']['active']);

        // admin may release; releasing again is idempotent
        $this->assertFalse(docsReleaseLease($d['id'], $this->uid, true, $this->db)['lease']['active']);
        $this->assertFalse(docsReleaseLease($d['id'], $bob, false, $this->db)['lease']['active']);
    }

    public function testTrashClearsLease(): void
    {
        $d = $this->doc();
        docsAcquireLease($d['id'], $this->uid, false, $this->db);
        $this->assertNotNull($this->db->query('SELECT locked_by FROM documents WHERE id = ' . $d['id'])->fetchColumn());
        docsTrashDocument($d['id'], $this->db);
        $this->assertNull($this->db->query('SELECT locked_by FROM documents WHERE id = ' . $d['id'])->fetchColumn());
    }

    // ---------------------------------------------------------- policy + API helpers

    private function agent(?string $level): array
    {
        $a = docsCreateUser(['username' => 'bot' . random_int(1, 99999), 'email' => 'bot' . random_int(1, 99999) . '@example.com', 'password' => 'password-123', 'account_type' => 'agent'], $this->db);
        $this->db->prepare('DELETE FROM agent_policies WHERE agent_user_id = :a')->execute([':a' => $a['id']]);
        if ($level !== null) {
            $this->db->prepare("INSERT INTO agent_policies (agent_user_id, folder_id, level, created_at, updated_at) VALUES (:a, NULL, :l, 'x', 'x')")
                ->execute([':a' => $a['id'], ':l' => $level]);
        }
        return $a;
    }

    public function testAgentPolicy(): void
    {
        $human = docsGetUserById($this->uid, $this->db);
        $this->assertTrue(docsCanWriteCanonical($human, $this->db));
        $this->assertSame('propose', docsAgentPolicyLevel($this->agent(null)['id'], $this->db));
        foreach (['read_only' => false, 'propose' => false, 'full_manage' => true] as $level => $can) {
            $a = $this->agent($level);
            $this->assertSame($can, docsCanWriteCanonical($a, $this->db), $level);
        }
        $this->assertFalse(docsCanWriteCanonical($this->agent(null), $this->db), 'missing policy = propose');
        try {
            docsRequireCanonicalWrite($this->agent('read_only'), $this->db);
            $this->fail('expected forbidden');
        } catch (\DocsForbiddenException $e) {
            $this->assertSame('policy.write_denied', $e->errorCode);
        }
        docsRequireCanonicalWrite($this->agent('full_manage'), $this->db);
    }

    public function testApiHandleExceptionMapping(): void
    {
        $map = [
            [new \DocsConflictException('c', 'document.version_conflict', ['document' => ['id' => 1]]), 409, 'document.version_conflict'],
            [new \DocsNotFoundException('n', 'document.not_found'), 404, 'document.not_found'],
            [new \DocsForbiddenException('f', 'policy.write_denied'), 403, 'policy.write_denied'],
            [new \DocsValidationException('v', 'validation.invalid'), 400, 'validation.invalid'],
            [new \RuntimeException('boom secret'), 500, 'server.error'],
        ];
        foreach ($map as [$e, $status, $code]) {
            try {
                docsApiHandleException($e);
                $this->fail('expected response');
            } catch (\DocsApiResponse $r) {
                $this->assertSame($status, $r->status);
                $this->assertSame($code, $r->body['error_object']['code']);
                $this->assertStringNotContainsString('secret', json_encode($r->body));
            }
        }
        $conflict = new \DocsApiResponse(418, []);
        try {
            docsApiHandleException($conflict);
        } catch (\DocsApiResponse $r) {
            $this->assertSame(418, $r->status);
        }
    }

    public function testApiId(): void
    {
        $this->assertSame(5, docsApiId(['id' => '5']));
        $_GET['other'] = '7';
        $this->assertSame(7, docsApiId([], 'other'));
        foreach ([[], ['id' => 0], ['id' => 'x']] as $in) {
            try {
                docsApiId($in);
                $this->fail('expected validation');
            } catch (\DocsValidationException $e) {
                $this->assertSame('validation.missing_id', $e->errorCode);
            }
        }
    }
}
