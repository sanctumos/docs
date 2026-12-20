<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Unit;

use PDO;
use SanctumDocs\Tests\TestCase;

final class DiffAndRevisionsTest extends TestCase
{
    private PDO $db;
    private int $uid;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__docs_test_mode'] = true;
        require_once __DIR__ . '/../../../public/includes/api_auth.php';
        require_once __DIR__ . '/../../../public/includes/documents.php';
        $this->db = $this->memDb();
        docsEnsureUnfiledFolder($this->db);
        $this->uid = docsCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123'], $this->db)['id'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__docs_test_mode']);
        parent::tearDown();
    }

    // ---------------------------------------------------------- diff

    public function testIdenticalTextsHaveEmptyUnified(): void
    {
        $this->assertSame('', docsFormatUnifiedDiff("a\nb\n", "a\nb\n"));
        $this->assertSame([], docsComputeLineDiff('', ''));
    }

    public function testSimpleChange(): void
    {
        $r = docsDiffTexts("one\ntwo\nthree\n", "one\nTWO\nthree\n", 'v1', 'v2');
        $this->assertSame(['added' => 1, 'removed' => 1, 'unchanged' => 2], $r['stats']);
        $this->assertStringContainsString("--- v1\n+++ v2\n@@ -1,3 +1,3 @@\n one\n-two\n+TWO\n three\n", $r['unified']);
    }

    public function testCrlfNormalisedAndNoEol(): void
    {
        $this->assertSame('', docsFormatUnifiedDiff("a\r\nb\r\n", "a\nb\n"));
        $u = docsFormatUnifiedDiff("a\nb", "a\nb\n");
        $this->assertStringContainsString('\\ No newline at end of file', $u);
        $u = docsFormatUnifiedDiff("a\nb\n", "a\nb");
        $this->assertStringContainsString('\\ No newline at end of file', $u);
        $u = docsFormatUnifiedDiff("a\nb", "a\nc");
        $this->assertSame(2, substr_count($u, '\\ No newline at end of file'));
        $u = docsFormatUnifiedDiff("a\nb", "x\nb");
        $this->assertStringContainsString("\\ No newline", $u); // context line at EOF
    }

    public function testPureAdditionAndRemoval(): void
    {
        $this->assertStringContainsString('@@ -0,0 +1,2 @@', docsFormatUnifiedDiff('', "x\ny\n"));
        $this->assertStringContainsString('@@ -1,2 +0,0 @@', docsFormatUnifiedDiff("x\ny\n", ''));
        $u = docsFormatUnifiedDiff("a\nb\nc\nd\ne\nf\ng\nh\n", "a\nb\nc\nd\ne\nf\ng\nh\ni\n");
        $this->assertStringContainsString('@@ -6,3 +6,4 @@', $u);
        // insertion in the middle of context: empty-old hunk side uses the preceding line
        $u = docsFormatUnifiedDiff("a\nb\n", "a\nX\nb\n", 'a', 'b', 0);
        $this->assertStringContainsString('@@ -1,0 +2 @@', $u);
        $u = docsFormatUnifiedDiff("a\nX\nb\n", "a\nb\n", 'a', 'b', 0);
        $this->assertStringContainsString('@@ -2 +1,0 @@', $u);
    }

    public function testMultipleHunksAndLcs(): void
    {
        $old = implode("\n", range(1, 30)) . "\n";
        $new = str_replace(["\n3\n", "\n28\n"], ["\nthree\n", "\ntwenty-eight\n"], $old);
        $u = docsFormatUnifiedDiff($old, $new);
        $this->assertSame(2, substr_count($u, '@@ -'));
        $ops = docsComputeLineDiff("a\nb\nc\nd\n", "a\nc\nb\nd\n");
        $this->assertSame(['added' => 1, 'removed' => 1, 'unchanged' => 3], docsDiffStats($ops));
    }

    public function testHugeMiddleFallsBackToReplace(): void
    {
        $old = implode("\n", array_map(static fn($i) => "o$i", range(1, 2100))) . "\n";
        $new = implode("\n", array_map(static fn($i) => "n$i", range(1, 2100))) . "\n";
        $stats = docsDiffStats(docsComputeLineDiff($old, $new));
        $this->assertSame(['added' => 2100, 'removed' => 2100, 'unchanged' => 0], $stats);
    }

    // ---------------------------------------------------------- revisions

    private function doc(): array
    {
        return docsCreateDocument(['title' => 'Doc v1', 'body_md' => "line1\nline2\n"], $this->uid, $this->db);
    }

    public function testListRevisionsPagingAndGet(): void
    {
        $d = $this->doc();
        for ($v = 1; $v <= 3; $v++) {
            docsUpdateDocument($d['id'], ['expected_version' => $v, 'body_md' => "rev$v\n"], $this->uid, $this->db);
        }
        $this->assertSame([4, 3], array_column(docsListRevisions($d['id'], 2, 0, false, $this->db), 'version'));
        $this->assertSame([2, 1], array_column(docsListRevisions($d['id'], 2, 2, false, $this->db), 'version'));
        $this->assertCount(1, docsListRevisions($d['id'], 0, -5, true, $this->db));
        $this->assertSame("rev2\n", docsGetRevision($d['id'], 3, $this->db)['body_md']);
        $this->assertNull(docsGetRevision($d['id'], 99, $this->db));
        $this->assertSame(4, docsLatestRevisionVersion($d['id'], $this->db));
    }

    public function testRevisionsAreImmutable(): void
    {
        $d = $this->doc();
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('immutable');
        $this->db->exec('UPDATE document_revisions SET body_md = \'hacked\' WHERE document_id = ' . $d['id']);
    }

    public function testDiffRevisions(): void
    {
        $d = $this->doc();
        docsUpdateDocument($d['id'], ['expected_version' => 1, 'title' => 'Doc v2', 'body_md' => "line1\nline2 changed\n"], $this->uid, $this->db);
        $diff = docsDiffRevisions($d['id'], null, null, $this->db);
        $this->assertSame([1, 2], [$diff['from_version'], $diff['to_version']]);
        $this->assertTrue($diff['title_changed']);
        $this->assertSame(1, $diff['stats']['added']);
        $this->assertStringContainsString('+line2 changed', $diff['unified']);
        // v0 -> v1 is a pure addition
        $first = docsDiffRevisions($d['id'], 0, 1, $this->db);
        $this->assertSame(2, $first['stats']['added']);
        $this->assertFalse(docsDiffRevisions($d['id'], 1, 1, $this->db)['title_changed']);
        foreach ([[1, 9, 'revision.not_found'], [-1, 1, 'validation.invalid_version']] as [$f, $t, $code]) {
            try {
                docsDiffRevisions($d['id'], $f, $t, $this->db);
                $this->fail('expected failure');
            } catch (\DocsDomainException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
    }

    public function testRestoreRevisionCreatesNewVersion(): void
    {
        $d = $this->doc();
        docsUpdateDocument($d['id'], ['expected_version' => 1, 'title' => 'Changed', 'body_md' => 'new'], $this->uid, $this->db);
        $r = docsRestoreRevision($d['id'], 1, $this->uid, null, $this->db);
        $this->assertSame(3, $r['version']);
        $this->assertSame("line1\nline2\n", $r['body_md']);
        $this->assertSame('Doc v1', $r['title']);
        $revs = docsListRevisions($d['id'], 50, 0, true, $this->db);
        $this->assertSame([3, 2, 1], array_column($revs, 'version'));
        $this->assertSame('Restored from version 1', $revs[0]['change_summary']);
        $this->assertSame('new', $revs[1]['body_md'], 'history untouched');
        // FTS follows the restore
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM documents_fts WHERE documents_fts MATCH 'line2'")->fetchColumn());
    }

    public function testRestoreRevisionHonoursExpectedVersionAndMissing(): void
    {
        $d = $this->doc();
        docsUpdateDocument($d['id'], ['expected_version' => 1, 'body_md' => 'new'], $this->uid, $this->db);
        try {
            docsRestoreRevision($d['id'], 1, $this->uid, 1, $this->db);
            $this->fail('expected conflict');
        } catch (\DocsConflictException $e) {
            $this->assertSame(2, $e->extra['document']['version']);
        }
        try {
            docsRestoreRevision($d['id'], 42, $this->uid, null, $this->db);
            $this->fail('expected not found');
        } catch (\DocsNotFoundException $e) {
            $this->assertSame('revision.not_found', $e->errorCode);
        }
        $this->assertSame(3, docsRestoreRevision($d['id'], 1, $this->uid, 2, $this->db)['version']);
    }
}
