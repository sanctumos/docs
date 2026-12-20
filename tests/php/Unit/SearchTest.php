<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Unit;

use PDO;
use SanctumDocs\Tests\TestCase;

final class SearchTest extends TestCase
{
    private PDO $db;
    private array $unfiled;
    private array $ops;
    private int $uid;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__docs_test_mode'] = true;
        require_once __DIR__ . '/../../../public/includes/search.php';
        $this->db = $this->memDb();
        $GLOBALS['__docs_db'] = $this->db;
        $this->unfiled = docsEnsureUnfiledFolder($this->db);
        $this->ops = docsCreateFolder(['name' => 'Operations'], $this->db);
        $this->uid = docsCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123'], $this->db)['id'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__docs_test_mode']);
        parent::tearDown();
    }

    private function doc(string $title, string $body = 'plain', ?int $folder = null): array
    {
        return docsCreateDocument(['title' => $title, 'body_md' => $body, 'folder_id' => $folder ?? $this->unfiled['id']], $this->uid, $this->db);
    }

    private function ids(string $q, array $opts = []): array
    {
        return array_column(docsSearchDocuments($this->db, $q, $opts)['items'], 'id');
    }

    public function testMatchTitleBodyAndFolderPath(): void
    {
        $t = $this->doc('Zebrafish handbook');
        $b = $this->doc('Other', 'the quokka is here');
        $p = $this->doc('Pathy', 'x', $this->ops['id']);
        $this->assertSame([$t['id']], $this->ids('zebrafish'));
        $this->assertSame([$b['id']], $this->ids('quokka'));
        $this->assertSame([$p['id']], $this->ids('operations'));
        $this->assertSame([$t['id']], $this->ids('zebra*'));
    }

    public function testFilters(): void
    {
        $a = $this->doc('Runbook alpha', 'deploy steps', $this->ops['id']);
        $b = $this->doc('Runbook beta', 'deploy steps');
        $this->assertEqualsCanonicalizing([$a['id'], $b['id']], $this->ids('deploy'));
        $this->assertSame([$a['id']], $this->ids('deploy folder:operations'));
        $this->assertSame([$a['id']], $this->ids('deploy folder:/operations'));
        $this->assertSame([$b['id']], $this->ids('folder:unfiled'));
        $this->assertSame([$b['id']], $this->ids('deploy title:beta'));
        $this->assertSame([$a['id']], $this->ids('title:"runbook alpha"'));
        $this->assertSame([$a['id']], $this->ids('deploy', ['folder_id' => $this->ops['id']]));
        $this->assertSame([$a['id']], $this->ids('deploy', ['folder' => 'operations']));
        $this->assertSame([$b['id']], $this->ids('deploy', ['title' => 'BETA']));
        $this->assertSame([$a['id']], $this->ids('', ['folder_id' => $this->ops['id']]));
        $this->assertSame([], $this->ids('folder:%'));
    }

    public function testEmptyQueryReturnsNothing(): void
    {
        $this->doc('Something');
        foreach (['', '   ', '"" ***', 'folder:'] as $q) {
            $r = docsSearchDocuments($this->db, $q);
            $this->assertSame([], $r['items'], $q);
            $this->assertSame(0, $r['total']);
        }
    }

    public function testTrashedExcludedAndRestoredReturns(): void
    {
        $d = $this->doc('Ephemeral wombat');
        $this->assertSame([$d['id']], $this->ids('wombat'));
        docsTrashDocument($d['id'], $this->db);
        $this->assertSame([], $this->ids('wombat'));
        $this->assertSame([], $this->ids('folder:unfiled'));
        docsRestoreDocument($d['id'], $this->db);
        $this->assertSame([$d['id']], $this->ids('wombat'));
    }

    public function testSnippetNoFullBodyAndMark(): void
    {
        $body = str_repeat('filler words go here. ', 80) . 'The needle sits <b>here</b> & there. ' . str_repeat('more filler text. ', 80);
        $this->doc('Long one', $body);
        $r = docsSearchDocuments($this->db, 'needle');
        $item = $r['items'][0];
        $this->assertArrayNotHasKey('body_md', $item);
        $this->assertStringContainsString('<mark>needle</mark>', $item['snippet']);
        $this->assertStringNotContainsString('<b>', $item['snippet']);
        $this->assertStringContainsString('&lt;b&gt;', $item['snippet']);
        $this->assertLessThan(strlen($body) / 4, strlen($item['snippet']));
        $this->assertSame('html', $item['snippet_format']);
        foreach (['id', 'title', 'folder_path', 'slug', 'snippet'] as $k) {
            $this->assertArrayHasKey($k, $item);
        }

        $plain = docsSearchDocuments($this->db, 'needle', ['snippets_only' => true])['items'][0];
        $this->assertStringNotContainsString('<mark>', $plain['snippet']);
        $this->assertSame('text', $plain['snippet_format']);
        $this->assertLessThanOrEqual(201, mb_strlen($plain['snippet']));
    }

    public function testSnippetFallbacksForTitleAndPathHits(): void
    {
        $this->doc('Giraffe notes', 'nothing relevant');
        $this->doc('Elsewhere', 'body text', $this->ops['id']);
        $title = docsSearchDocuments($this->db, 'giraffe')['items'][0];
        $this->assertStringContainsString('<mark>Giraffe</mark>', $title['snippet']);
        $path = docsSearchDocuments($this->db, 'operations')['items'][0];
        $this->assertSame('body text', $path['snippet']);
        $long = $this->doc('Long plain', str_repeat('word ', 200), $this->ops['id']);
        $r = docsSearchDocuments($this->db, 'operations', ['snippets_only' => true, 'limit' => 5]);
        $this->assertCount(2, $r['items']);
        $this->assertContains($long['id'], array_column($r['items'], 'id'));
        foreach ($r['items'] as $i) {
            $this->assertLessThanOrEqual(201, mb_strlen($i['snippet']));
        }
    }

    public function testRankingTitleBeatsBody(): void
    {
        $body = $this->doc('Misc', 'lemur lemur');
        $title = $this->doc('Lemur', 'x');
        $this->assertSame($title['id'], $this->ids('lemur')[0]);
        $this->assertGreaterThan(0, docsSearchDocuments($this->db, 'lemur')['items'][0]['score']);
        unset($body);
    }

    public function testLimitOffsetAndSanitizing(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->doc("Item $i", 'common');
        }
        $r = docsSearchDocuments($this->db, 'common', ['limit' => 2, 'offset' => 1]);
        $this->assertCount(2, $r['items']);
        $this->assertSame(5, $r['total']);
        $this->assertCount(5, docsSearchDocuments($this->db, 'common', ['limit' => 'x', 'offset' => -4])['items']);
        // operators/quotes are inert
        $this->assertSame(0, docsSearchDocuments($this->db, 'common OR NOT (body_md:zzz) "')['total'], 'operators are inert terms');
        $this->assertSame('', docsSanitizeFtsQuery('***'));
        $this->assertSame(docsSanitizeFtsQuery(str_repeat('a ', 50)), implode(' ', array_fill(0, DOCS_SEARCH_MAX_TERMS, '"a"')));
    }

    public function testReindexRebuildsAfterWipe(): void
    {
        $a = $this->doc('Alpaca one');
        $t = $this->doc('Alpaca two');
        docsTrashDocument($t['id'], $this->db);
        $this->db->exec('DELETE FROM documents_fts');
        $this->assertSame([], $this->ids('alpaca'));
        $r = docsReindexAllFts($this->db);
        $this->assertSame(['documents' => 1, 'fts_rows' => 1], $r);
        $this->assertSame([$a['id']], $this->ids('alpaca'));
        $this->assertSame($r, docsReindexAllFts($this->db));
    }

    public function testReindexRollsBackOnFailure(): void
    {
        $this->doc('Keep me');
        $this->db->exec('DROP TABLE documents_fts');
        $this->expectException(\Throwable::class);
        docsReindexAllFts($this->db);
    }

    public function testReindexCli(): void
    {
        $path = $this->tmpDir . '/cli.db';
        $db = docsOpenDb($path);
        docsEnsureUnfiledFolder($db);
        $uid = docsCreateUser(['username' => 'bob', 'email' => 'b@example.com', 'password' => 'password-123'], $db)['id'];
        docsCreateDocument(['title' => 'Cli doc', 'body_md' => 'x', 'folder_id' => docsGetUnfiledFolder($db)['id']], $uid, $db);
        $db->exec('DELETE FROM documents_fts');
        unset($db);
        [$code, $out] = $this->runPhp(__DIR__ . '/../../../tools/reindex-fts.php');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Reindexed 1 documents: 1 FTS rows', $out);
        [$code2] = $this->runPhp(__DIR__ . '/../../../tools/reindex-fts.php', [], ['DOCS_DB_PATH' => $path . '/x/y.db']);
        $this->assertNotSame(0, $code2);
    }
}
