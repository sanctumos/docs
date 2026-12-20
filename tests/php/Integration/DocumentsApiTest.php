<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PDO;
use SanctumDocs\Tests\TestCase;
use Symfony\Component\Process\Process;

final class DocumentsApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $adminPw = 'admin-pass-123';
    private string $adminKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/api.db';
        [$code] = $this->runCli(
            ['--username=admin', '--email=admin@example.com', '--password=' . $this->adminPw],
            ['DOCS_DB_PATH' => $this->dbPath]
        );
        $this->assertSame(0, $code);
        [$this->server, $this->base] = $this->startPublicPhpServer(['DOCS_DB_PATH' => $this->dbPath]);
        $this->adminKey = $this->makeKey($this->login());
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            $this->server->stop(2, SIGKILL);
            $this->server = null;
        }
        foreach (glob($this->tmpDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function client(?CookieJar $jar = null): Client
    {
        return new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10, 'cookies' => $jar ?? false]);
    }

    private function j($res): array
    {
        $d = json_decode((string)$res->getBody(), true);
        $this->assertIsArray($d, 'non-JSON body: ' . $res->getBody());
        return $d;
    }

    /** @return array{0:Client,1:string} */
    private function login(): array
    {
        $c = $this->client(new CookieJar());
        $res = $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => $this->adminPw]]);
        $this->assertSame(200, $res->getStatusCode());
        return [$c, $this->j($res)['data']['csrf_token']];
    }

    private function makeKey(array $session): string
    {
        [$c, $csrf] = $session;
        $res = $c->post('/api/create-api-key.php', ['json' => ['name' => 'k'], 'headers' => ['X-CSRF-Token' => $csrf]]);
        return $this->j($res)['data']['api_key']['api_key'];
    }

    /** Returns [status, decoded body]. */
    private function call(string $key, string $method, string $name, array $data = []): array
    {
        $opts = ['headers' => ['X-API-Key' => $key]];
        $url = "/api/$name.php";
        if ($method === 'GET') {
            $url .= $data ? '?' . http_build_query($data) : '';
        } else {
            $opts['json'] = $data;
        }
        $res = $this->client()->request($method, $url, $opts);
        return [$res->getStatusCode(), $this->j($res)];
    }

    private function mkUserKey(array $user, ?string $policy = null): string
    {
        [$s, $b] = $this->call($this->adminKey, 'POST', 'create-user', $user + ['password' => 'password-123']);
        $this->assertSame(201, $s, json_encode($b));
        if ($policy !== null) {
            $db = new PDO('sqlite:' . $this->dbPath);
            $db->prepare('UPDATE agent_policies SET level = :l WHERE agent_user_id = :u AND folder_id IS NULL')
                ->execute([':l' => $policy, ':u' => $b['data']['user']['id']]);
        }
        // API keys are created via the user's own session
        $jar = new CookieJar();
        $c = $this->client($jar);
        $login = $c->post('/api/session-login.php', ['json' => ['username' => $user['username'], 'password' => 'password-123']]);
        if ($login->getStatusCode() !== 200) {
            // agents cannot log in interactively; mint a key as admin for that user
            $kr = $this->call($this->adminKey, 'POST', 'create-api-key', ['name' => 'agent-key', 'user_id' => $b['data']['user']['id']]);
            $this->assertSame(201, $kr[0], json_encode($kr[1]));
            return $kr[1]['data']['api_key']['api_key'];
        }
        return $this->makeKey([$c, $this->j($login)['data']['csrf_token']]);
    }

    public function testUnauthenticatedIs401OnEveryEndpoint(): void
    {
        $gets = ['list-folders', 'list-documents', 'get-document', 'list-document-revisions', 'diff-document-revisions'];
        $posts = ['create-folder', 'update-folder', 'delete-folder', 'create-document', 'update-document', 'delete-document',
            'restore-document', 'acquire-document-lease', 'renew-document-lease', 'release-document-lease', 'restore-document-revision'];
        $c = $this->client();
        foreach ($gets as $n) {
            $r = $c->get("/api/$n.php");
            $this->assertSame(401, $r->getStatusCode(), $n);
            $this->assertSame('auth.required', $this->j($r)['error_object']['code']);
        }
        foreach ($posts as $n) {
            $this->assertSame(401, $c->post("/api/$n.php", ['json' => []])->getStatusCode(), $n);
        }
        $this->assertSame(405, $c->get('/api/create-document.php', ['headers' => ['X-API-Key' => $this->adminKey]])->getStatusCode());
    }

    public function testSessionWriteNeedsCsrf(): void
    {
        [$c, $csrf] = $this->login();
        $res = $c->post('/api/create-folder.php', ['json' => ['name' => 'NoCsrf']]);
        $this->assertSame(403, $res->getStatusCode());
        $res = $c->post('/api/create-folder.php', ['json' => ['name' => 'WithCsrf'], 'headers' => ['X-CSRF-Token' => $csrf]]);
        $this->assertSame(201, $res->getStatusCode());
        $this->assertSame(200, $c->get('/api/list-folders.php')->getStatusCode());
    }

    public function testFolderLifecycle(): void
    {
        $k = $this->adminKey;
        [$s, $b] = $this->call($k, 'GET', 'list-folders');
        $this->assertSame(200, $s);
        $this->assertSame('/unfiled', $b['data']['folders'][0]['directory_path']);
        [$s, $a] = $this->call($k, 'POST', 'create-folder', ['name' => 'Projects']);
        $this->assertSame(201, $s);
        $aid = $a['data']['folder']['id'];
        [$s, $n] = $this->call($k, 'POST', 'create-folder', ['name' => 'Alpha', 'parent_id' => $aid]);
        $this->assertSame('/projects/alpha', $n['data']['folder']['directory_path']);
        [$s, $dup] = $this->call($k, 'POST', 'create-folder', ['name' => 'Alpha2', 'slug' => 'alpha', 'parent_id' => $aid]);
        $this->assertSame(409, $s);
        $this->assertSame('folder.exists', $dup['error_object']['code']);
        [$s] = $this->call($k, 'POST', 'create-folder', ['name' => '']);
        $this->assertSame(400, $s);
        [$s, $u] = $this->call($k, 'POST', 'update-folder', ['id' => $aid, 'name' => 'Work', 'slug' => 'work']);
        $this->assertSame('/work', $u['data']['folder']['directory_path']);
        [$s, $l] = $this->call($k, 'GET', 'list-folders', ['parent_id' => $aid]);
        $this->assertSame('/work/alpha', $l['data']['folders'][0]['directory_path']);
        [$s, $d] = $this->call($k, 'POST', 'delete-folder', ['id' => $aid]);
        $this->assertSame(409, $s);
        $this->assertSame('folder.not_empty', $d['error_object']['code']);
        [$s] = $this->call($k, 'POST', 'delete-folder', ['id' => $n['data']['folder']['id']]);
        $this->assertSame(200, $s);
        [$s] = $this->call($k, 'DELETE', 'delete-folder', ['id' => $aid]);
        $this->assertSame(200, $s);
        [$s, $rd] = $this->call($k, 'POST', 'delete-folder', ['id' => 1]);
        $this->assertSame(400, $s);
        $this->assertSame('folder.unfiled_immutable', $rd['error_object']['code']);
        [$s] = $this->call($k, 'POST', 'delete-folder', []);
        $this->assertSame(400, $s);
        [$s] = $this->call($k, 'POST', 'update-folder', ['id' => 9999, 'name' => 'x']);
        $this->assertSame(404, $s);
    }

    public function testDocumentLifecycleConflictAndRevisions(): void
    {
        $k = $this->adminKey;
        [$s, $c] = $this->call($k, 'POST', 'create-document', ['title' => 'Plan', 'body_md' => "# Plan\nzebra\n"]);
        $this->assertSame(201, $s, json_encode($c));
        $doc = $c['data']['document'];
        $id = $doc['id'];
        $this->assertSame(1, $doc['version']);
        $this->assertSame('plan', $doc['slug']);

        [$s, $g] = $this->call($k, 'GET', 'get-document', ['id' => $id]);
        $this->assertSame("# Plan\nzebra\n", $g['data']['document']['body_md']);
        [$s, $g2] = $this->call($k, 'GET', 'get-document', ['folder_id' => $doc['folder_id'], 'slug' => 'plan']);
        $this->assertSame($id, $g2['data']['document']['id']);
        [$s] = $this->call($k, 'GET', 'get-document', ['folder_id' => $doc['folder_id'], 'slug' => 'nope']);
        $this->assertSame(404, $s);
        [$s] = $this->call($k, 'GET', 'get-document', []);
        $this->assertSame(400, $s);

        // missing expected_version
        [$s, $m] = $this->call($k, 'POST', 'update-document', ['id' => $id, 'body_md' => 'x']);
        $this->assertSame(400, $s);
        $this->assertSame('validation.missing_expected_version', $m['error_object']['code']);

        // successful save
        [$s, $u] = $this->call($k, 'POST', 'update-document', ['id' => $id, 'expected_version' => 1, 'body_md' => "# Plan\nyak\n", 'change_summary' => 'swap']);
        $this->assertSame(200, $s);
        $this->assertSame(2, $u['data']['document']['version']);

        // stale save => 409 with live snapshot, no overwrite
        [$s, $st] = $this->call($k, 'POST', 'update-document', ['id' => $id, 'expected_version' => 1, 'body_md' => 'CLOBBER']);
        $this->assertSame(409, $s);
        $this->assertSame('document.version_conflict', $st['error_object']['code']);
        $this->assertSame(2, $st['document']['version']);
        $this->assertSame("# Plan\nyak\n", $st['document']['body_md']);

        // revisions + diff + restore
        [$s, $rl] = $this->call($k, 'GET', 'list-document-revisions', ['id' => $id]);
        $this->assertSame([2, 1], array_column($rl['data']['revisions'], 'version'));
        $this->assertSame('swap', $rl['data']['revisions'][0]['change_summary']);
        [$s, $df] = $this->call($k, 'GET', 'diff-document-revisions', ['id' => $id, 'from' => 1, 'to' => 2]);
        $this->assertStringContainsString('+yak', $df['data']['diff']['unified']);
        [$s, $df] = $this->call($k, 'GET', 'diff-document-revisions', ['id' => $id]);
        $this->assertSame(1, $df['data']['diff']['from_version']);
        [$s] = $this->call($k, 'GET', 'diff-document-revisions', ['id' => $id, 'from' => 1, 'to' => 9]);
        $this->assertSame(404, $s);
        [$s] = $this->call($k, 'GET', 'list-document-revisions', ['id' => 9999]);
        $this->assertSame(404, $s);
        [$s, $rr] = $this->call($k, 'POST', 'restore-document-revision', ['id' => $id, 'version' => 1]);
        $this->assertSame(200, $s, json_encode($rr));
        $this->assertSame(3, $rr['data']['document']['version']);
        $this->assertStringContainsString('zebra', $rr['data']['document']['body_md']);
        [$s] = $this->call($k, 'POST', 'restore-document-revision', ['id' => $id, 'version' => 1, 'expected_version' => 1]);
        $this->assertSame(409, $s);
        [$s] = $this->call($k, 'POST', 'restore-document-revision', ['id' => $id]);
        $this->assertSame(400, $s);

        // FTS reflects the save
        $db = new PDO('sqlite:' . $this->dbPath);
        $this->assertSame(1, (int)$db->query("SELECT COUNT(*) FROM documents_fts WHERE documents_fts MATCH 'zebra'")->fetchColumn());
        $this->assertSame(0, (int)$db->query("SELECT COUNT(*) FROM documents_fts WHERE documents_fts MATCH 'yak'")->fetchColumn());

        // list
        [$s, $ls] = $this->call($k, 'GET', 'list-documents', ['include_body' => 1]);
        $this->assertSame(1, $ls['meta']['count']);
        $this->assertArrayHasKey('body_md', $ls['data']['documents'][0]);

        // trash / restore
        [$s, $t] = $this->call($k, 'POST', 'delete-document', ['id' => $id]);
        $this->assertSame(200, $s);
        $this->assertNotNull($t['data']['document']['trashed_at']);
        $this->assertSame(0, (int)$db->query("SELECT COUNT(*) FROM documents_fts")->fetchColumn());
        [$s] = $this->call($k, 'GET', 'get-document', ['id' => $id]);
        $this->assertSame(404, $s);
        [$s] = $this->call($k, 'GET', 'get-document', ['id' => $id, 'include_trashed' => 'true']);
        $this->assertSame(200, $s);
        [$s, $ls] = $this->call($k, 'GET', 'list-documents', ['include_trashed' => 1]);
        $this->assertSame(1, $ls['meta']['count']);
        [$s, $ls] = $this->call($k, 'GET', 'list-documents');
        $this->assertSame(0, $ls['meta']['count']);
        [$s] = $this->call($k, 'POST', 'restore-document', ['id' => $id]);
        $this->assertSame(200, $s);
        [$s] = $this->call($k, 'DELETE', 'delete-document', ['id' => $id]);
        $this->assertSame(200, $s);

        // audit never contains bodies
        [$s, $au] = $this->call($k, 'GET', 'list-audit-logs', ['limit' => 200]);
        $actions = array_column($au['data']['logs'] ?? $au['data']['audit_logs'] ?? [], 'action');
        foreach (['document.create', 'document.update', 'document.delete', 'document.restore', 'document.revision_restore'] as $a) {
            $this->assertContains($a, $actions);
        }
        $this->assertStringNotContainsString('zebra', json_encode($au));
        $this->assertStringNotContainsString('CLOBBER', json_encode($au));
    }

    public function testLeaseDoesNotBlockCorrectSave(): void
    {
        $k = $this->adminKey;
        $bob = $this->mkUserKey(['username' => 'bob', 'email' => 'bob@example.com']);
        [, $c] = $this->call($k, 'POST', 'create-document', ['title' => 'Leased', 'body_md' => 'a']);
        $id = $c['data']['document']['id'];

        [$s, $a] = $this->call($k, 'POST', 'acquire-document-lease', ['id' => $id]);
        $this->assertSame(200, $s);
        $this->assertTrue($a['data']['lease']['active']);
        [$s, $held] = $this->call($bob, 'POST', 'acquire-document-lease', ['id' => $id]);
        $this->assertSame(409, $s);
        $this->assertSame('lease.held', $held['error_object']['code']);
        [$s, $forced] = $this->call($bob, 'POST', 'acquire-document-lease', ['id' => $id, 'force' => 1]);
        $this->assertSame(200, $s);
        $this->assertTrue($forced['data']['lease']['active']);
        [$s] = $this->call($bob, 'POST', 'renew-document-lease', ['id' => $id]);
        $this->assertSame(200, $s);
        [$s] = $this->call($k, 'POST', 'renew-document-lease', ['id' => $id]);
        $this->assertSame(409, $s);
        // lease is a courtesy: admin can still save with the right version
        [$s, $u] = $this->call($k, 'POST', 'update-document', ['id' => $id, 'expected_version' => 1, 'body_md' => 'b']);
        $this->assertSame(200, $s);
        $this->assertSame(2, $u['data']['document']['version']);

        [$s, $r] = $this->call($k, 'POST', 'acquire-document-lease', ['id' => $id, 'force' => 1]);
        $this->assertSame(200, $s);
        $this->assertTrue($r['data']['lease']['active']);

        // expire it directly in the DB: no lease any more
        $db = new PDO('sqlite:' . $this->dbPath);
        $db->exec("UPDATE documents SET lock_expires_at = '2000-01-01T00:00:00Z' WHERE id = $id");
        [, $g] = $this->call($k, 'GET', 'get-document', ['id' => $id]);
        $this->assertFalse($g['data']['document']['lease']['active']);
        [$s] = $this->call($k, 'POST', 'renew-document-lease', ['id' => $id]);
        $this->assertSame(409, $s);
        [$s, $b2] = $this->call($bob, 'POST', 'acquire-document-lease', ['id' => $id]);
        $this->assertSame(200, $s);
        [$s, $rel] = $this->call($bob, 'POST', 'release-document-lease', ['id' => $id]);
        $this->assertSame(200, $s);
        $this->assertFalse($rel['data']['lease']['active']);
        [$s] = $this->call($k, 'POST', 'acquire-document-lease', ['id' => 9999]);
        $this->assertSame(404, $s);
    }

    public function testAgentPolicies(): void
    {
        $k = $this->adminKey;
        [, $c] = $this->call($k, 'POST', 'create-document', ['title' => 'Canon', 'body_md' => 'orig']);
        $id = $c['data']['document']['id'];
        $folderId = $c['data']['document']['folder_id'];

        $propose = $this->mkUserKey(['username' => 'bot1', 'email' => 'bot1@example.com', 'account_type' => 'agent']);
        $readOnly = $this->mkUserKey(['username' => 'bot2', 'email' => 'bot2@example.com', 'account_type' => 'agent'], 'read_only');
        $full = $this->mkUserKey(['username' => 'bot3', 'email' => 'bot3@example.com', 'account_type' => 'agent'], 'full_manage');

        foreach ([$propose, $readOnly] as $key) {
            // reads allowed
            $this->assertSame(200, $this->call($key, 'GET', 'get-document', ['id' => $id])[0]);
            $this->assertSame(200, $this->call($key, 'GET', 'list-documents')[0]);
            $this->assertSame(200, $this->call($key, 'GET', 'list-folders')[0]);
            $this->assertSame(200, $this->call($key, 'GET', 'list-document-revisions', ['id' => $id])[0]);
            $this->assertSame(200, $this->call($key, 'GET', 'diff-document-revisions', ['id' => $id])[0]);
            // canonical writes denied
            [$s, $b] = $this->call($key, 'POST', 'update-document', ['id' => $id, 'expected_version' => 1, 'body_md' => 'agent edit']);
            $this->assertSame(403, $s);
            $this->assertSame('policy.write_denied', $b['error_object']['code']);
            foreach ([['create-document', ['title' => 'x']], ['delete-document', ['id' => $id]], ['restore-document', ['id' => $id]],
                ['create-folder', ['name' => 'x']], ['update-folder', ['id' => $folderId, 'name' => 'x']], ['delete-folder', ['id' => $folderId]],
                ['restore-document-revision', ['id' => $id, 'version' => 1]]] as [$ep, $data]) {
                $this->assertSame(403, $this->call($key, 'POST', $ep, $data)[0], $ep);
            }
        }
        [, $g] = $this->call($k, 'GET', 'get-document', ['id' => $id]);
        $this->assertSame('orig', $g['data']['document']['body_md']);

        [$s, $f] = $this->call($full, 'POST', 'update-document', ['id' => $id, 'expected_version' => 1, 'body_md' => 'agent edit']);
        $this->assertSame(200, $s, json_encode($f));
        $this->assertSame(2, $f['data']['document']['version']);

        // missing policy row => treated as propose
        $db = new PDO('sqlite:' . $this->dbPath);
        $db->exec("DELETE FROM agent_policies WHERE agent_user_id = (SELECT id FROM users WHERE username = 'bot3')");
        [$s] = $this->call($full, 'POST', 'update-document', ['id' => $id, 'expected_version' => 2, 'body_md' => 'again']);
        $this->assertSame(403, $s);
    }

    public function testBootstrapUnfiledFolderIsIdempotent(): void
    {
        [$code] = $this->runCli(
            ['--username=admin', '--email=admin@example.com', '--password=' . $this->adminPw],
            ['DOCS_DB_PATH' => $this->dbPath]
        );
        $this->assertSame(0, $code);
        $db = new PDO('sqlite:' . $this->dbPath);
        $this->assertSame(1, (int)$db->query("SELECT COUNT(*) FROM folders WHERE slug = 'unfiled' AND parent_id IS NULL AND directory_path = '/unfiled'")->fetchColumn());
        $this->assertSame(0, (int)$db->query("SELECT COUNT(*) FROM folders WHERE slug = 'root'")->fetchColumn());
    }
}
