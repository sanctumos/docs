<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Unit;

use PDO;
use SanctumDocs\Tests\TestCase;

final class CommentsTest extends TestCase
{
    private PDO $db;
    private int $uid;
    private int $bob;
    private array $doc;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__docs_test_mode'] = true;
        require_once __DIR__ . '/../../../public/includes/comments.php';
        require_once __DIR__ . '/../../../public/includes/search.php';
        $this->db = $this->memDb();
        $GLOBALS['__docs_db'] = $this->db;
        $unfiled = docsEnsureUnfiledFolder($this->db);
        $this->uid = docsCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123'], $this->db)['id'];
        $this->bob = docsCreateUser(['username' => 'bob', 'email' => 'b@example.com', 'password' => 'password-123'], $this->db)['id'];
        $this->doc = docsCreateDocument(['title' => 'Plan', 'body_md' => 'original body', 'folder_id' => $unfiled['id']], $this->uid, $this->db);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__docs_test_mode']);
        parent::tearDown();
    }

    public function testCreateAndListOrderAndResolved(): void
    {
        $a = docsCreateComment($this->doc['id'], 'first', $this->uid, $this->db);
        $b = docsCreateComment($this->doc['id'], "second\n\n> quote", $this->bob, $this->db);
        $this->assertSame('alice', $a['author_username']);
        $this->assertNull($a['resolved_at']);
        $this->assertSame([$b['id'], $a['id']], array_column(docsListComments($this->doc['id'], false, false, false, $this->db), 'id'));

        $r = docsSetCommentResolved($a['id'], true, $this->db);
        $this->assertNotNull($r['resolved_at']);
        $again = docsSetCommentResolved($a['id'], true, $this->db);
        $this->assertSame($r['resolved_at'], $again['resolved_at']);
        $this->assertSame([$b['id']], array_column(docsListComments($this->doc['id'], false, false, false, $this->db), 'id'));
        $this->assertCount(2, docsListComments($this->doc['id'], true, false, false, $this->db));
        $this->assertNull(docsSetCommentResolved($a['id'], false, $this->db)['resolved_at']);
        $this->assertNull(docsSetCommentResolved($a['id'], false, $this->db)['resolved_at']);
    }

    public function testHtmlEscapesScript(): void
    {
        docsCreateComment($this->doc['id'], '<script>alert(1)</script> **bold**', $this->uid, $this->db);
        $c = docsListComments($this->doc['id'], false, false, true, $this->db)[0];
        $this->assertStringNotContainsString('<script>', $c['html']);
        $this->assertStringContainsString('<strong>bold</strong>', $c['html']);
    }

    public function testValidation(): void
    {
        foreach ([null, '', "  \n", 123] as $bad) {
            try {
                docsCreateComment($this->doc['id'], $bad, $this->uid, $this->db);
                $this->fail('expected validation');
            } catch (\DocsValidationException $e) {
                $this->assertSame('validation.missing_body', $e->errorCode);
            }
        }
        $this->expectException(\DocsValidationException::class);
        docsCreateComment($this->doc['id'], str_repeat('x', DOCS_MAX_COMMENT_LENGTH + 1), $this->uid, $this->db);
    }

    public function testMaxLengthAccepted(): void
    {
        $c = docsCreateComment($this->doc['id'], str_repeat('x', DOCS_MAX_COMMENT_LENGTH), $this->uid, $this->db);
        $this->assertSame(DOCS_MAX_COMMENT_LENGTH, strlen($c['body_md']));
    }

    public function testMissingAndTrashedDocument(): void
    {
        try {
            docsCreateComment(9999, 'x', $this->uid, $this->db);
            $this->fail();
        } catch (\DocsNotFoundException $e) {
            $this->assertSame('document.not_found', $e->errorCode);
        }
        docsCreateComment($this->doc['id'], 'before trash', $this->uid, $this->db);
        docsTrashDocument($this->doc['id'], $this->db);
        try {
            docsCreateComment($this->doc['id'], 'x', $this->uid, $this->db);
            $this->fail();
        } catch (\DocsConflictException $e) {
            $this->assertSame('document.trashed', $e->errorCode);
        }
        try {
            docsListComments($this->doc['id'], false, false, false, $this->db);
            $this->fail();
        } catch (\DocsNotFoundException $e) {
            $this->assertSame('document.not_found', $e->errorCode);
        }
        $this->assertCount(1, docsListComments($this->doc['id'], false, true, false, $this->db));
    }

    public function testDeleteAuthorOnly(): void
    {
        $c = docsCreateComment($this->doc['id'], 'mine', $this->uid, $this->db);
        try {
            docsDeleteComment($c['id'], $this->bob, $this->db);
            $this->fail();
        } catch (\DocsForbiddenException $e) {
            $this->assertSame('comment.author_only', $e->errorCode);
        }
        $this->assertSame($c['id'], docsDeleteComment($c['id'], $this->uid, $this->db)['id']);
        $this->expectException(\DocsNotFoundException::class);
        docsDeleteComment($c['id'], $this->uid, $this->db);
    }

    public function testResolveMissing(): void
    {
        $this->expectException(\DocsNotFoundException::class);
        docsSetCommentResolved(404, true, $this->db);
    }

    public function testAgentPolicy(): void
    {
        $agent = docsCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'password' => 'password-123', 'account_type' => 'agent'], $this->db);
        $u = ['id' => $agent['id'], 'account_type' => 'agent'];
        $this->assertTrue(docsCanComment($u, $this->db));
        docsRequireCommentWrite($u, $this->db);
        $this->db->prepare('UPDATE agent_policies SET level = :l WHERE agent_user_id = :u AND folder_id IS NULL')->execute([':l' => 'read_only', ':u' => $agent['id']]);
        $this->assertFalse(docsCanComment($u, $this->db));
        try {
            docsRequireCommentWrite($u, $this->db);
            $this->fail();
        } catch (\DocsForbiddenException $e) {
            $this->assertSame('policy.comment_denied', $e->errorCode);
        }
        $this->db->exec("UPDATE agent_policies SET level = 'full_manage'");
        $this->assertTrue(docsCanComment($u, $this->db));
        $this->db->exec('DELETE FROM agent_policies');
        $this->assertTrue(docsCanComment($u, $this->db));
        $this->assertTrue(docsCanComment(['id' => $this->uid, 'account_type' => 'human'], $this->db));
    }

    public function testFolderOverrideBeatsGlobalCommentPolicy(): void
    {
        $agent = docsCreateUser(['username' => 'bot2', 'email' => 'bot2@example.com', 'password' => 'password-123', 'account_type' => 'agent'], $this->db);
        $u = ['id' => $agent['id'], 'account_type' => 'agent'];
        $folderId = (int)$this->doc['folder_id'];
        docsSetAgentPolicy($agent['id'], $folderId, 'read_only', $this->db);
        $this->assertTrue(docsCanComment($u, $this->db));
        $this->assertFalse(docsCanComment($u, $this->db, $folderId));
        docsSetAgentPolicy($agent['id'], null, 'read_only', $this->db);
        docsSetAgentPolicy($agent['id'], $folderId, 'propose', $this->db);
        $this->assertFalse(docsCanComment($u, $this->db));
        $this->assertTrue(docsCanComment($u, $this->db, $folderId));
    }

    public function testCommentsNeverTouchBodyOrFts(): void
    {
        docsCreateComment($this->doc['id'], 'zyxwvut-commentonly', $this->uid, $this->db);
        $this->assertSame('original body', docsGetDocument($this->doc['id'], false, $this->db)['body_md']);
        $this->assertSame([], docsSearchDocuments($this->db, 'commentonly')['items']);
        $this->assertSame([], docsSearchDocuments($this->db, 'zyxwvut')['items']);
        $s = $this->db->prepare('SELECT count(*) FROM documents_fts WHERE documents_fts MATCH :q');
        $s->execute([':q' => 'commentonly']);
        $this->assertSame(0, (int)$s->fetchColumn());
        $this->assertCount(1, docsSearchDocuments($this->db, 'original')['items']);
    }
}
