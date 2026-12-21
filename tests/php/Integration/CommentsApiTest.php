<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PDO;
use SanctumDocs\Tests\TestCase;
use Symfony\Component\Process\Process;

final class CommentsApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $key = '';
    private Client $sess;
    private string $csrf = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/api.db';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=admin-pass-123'], ['DOCS_DB_PATH' => $this->dbPath]);
        $this->assertSame(0, $code);
        [$this->server, $this->base] = $this->startPublicPhpServer(['DOCS_DB_PATH' => $this->dbPath]);
        $this->sess = $this->client(new CookieJar());
        $res = $this->sess->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'admin-pass-123']]);
        $this->csrf = $this->j($res)['data']['csrf_token'];
        $res = $this->sess->post('/api/create-api-key.php', ['json' => ['name' => 'k'], 'headers' => ['X-CSRF-Token' => $this->csrf]]);
        $this->key = $this->j($res)['data']['api_key']['api_key'];
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            $this->server->stop(2, SIGKILL);
            $this->server = null;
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
        $this->assertIsArray($d, (string)$res->getBody());
        return $d;
    }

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

    private function agentKey(string $name, ?string $policy): string
    {
        [$s, $b] = $this->call($this->key, 'POST', 'create-user', ['username' => $name, 'email' => "$name@example.com", 'password' => 'password-123', 'account_type' => 'agent']);
        $this->assertSame(201, $s, json_encode($b));
        $uid = $b['data']['user']['id'];
        $db = new PDO('sqlite:' . $this->dbPath);
        if ($policy === null) {
            $db->prepare('DELETE FROM agent_policies WHERE agent_user_id = :u')->execute([':u' => $uid]);
        } else {
            $db->prepare('UPDATE agent_policies SET level = :l WHERE agent_user_id = :u AND folder_id IS NULL')->execute([':l' => $policy, ':u' => $uid]);
        }
        [$s, $k] = $this->call($this->key, 'POST', 'create-api-key', ['name' => 'ak', 'user_id' => $uid]);
        $this->assertSame(201, $s, json_encode($k));
        return $k['data']['api_key']['api_key'];
    }

    private function mkDoc(string $body = 'plain body'): int
    {
        [$s, $d] = $this->call($this->key, 'POST', 'create-document', ['title' => 'Doc', 'body_md' => $body]);
        $this->assertSame(201, $s, json_encode($d));
        return $d['data']['document']['id'];
    }

    public function testUnauthenticatedAndMethods(): void
    {
        $c = $this->client();
        $this->assertSame(401, $c->get('/api/list-document-comments.php?document_id=1')->getStatusCode());
        foreach (['create', 'delete', 'resolve', 'reopen'] as $n) {
            $r = $c->post("/api/$n-document-comment.php", ['json' => []]);
            $this->assertSame(401, $r->getStatusCode(), $n);
            $this->assertSame('auth.required', $this->j($r)['error_object']['code']);
        }
        $this->assertSame(405, $c->get('/api/create-document-comment.php', ['headers' => ['X-API-Key' => $this->key]])->getStatusCode());
    }

    public function testCsrfRequiredForSessionWrites(): void
    {
        $id = $this->mkDoc();
        $r = $this->sess->post('/api/create-document-comment.php', ['json' => ['document_id' => $id, 'body_md' => 'x']]);
        $this->assertSame(403, $r->getStatusCode());
        $r = $this->sess->post('/api/create-document-comment.php', ['json' => ['document_id' => $id, 'body_md' => 'via session'], 'headers' => ['X-CSRF-Token' => $this->csrf]]);
        $this->assertSame(201, $r->getStatusCode());
        $this->assertSame(200, $this->sess->get("/api/list-document-comments.php?document_id=$id")->getStatusCode());
    }

    public function testLifecycle(): void
    {
        $id = $this->mkDoc();
        [$s, $a] = $this->call($this->key, 'POST', 'create-document-comment', ['document_id' => $id, 'body_md' => 'first **note**']);
        $this->assertSame(201, $s, json_encode($a));
        $cid = $a['data']['comment']['id'];
        $this->assertSame('admin', $a['data']['comment']['author_username']);
        [, $b] = $this->call($this->key, 'POST', 'create-document-comment', ['document_id' => $id, 'body_md' => 'second']);
        $bid = $b['data']['comment']['id'];

        [$s, $l] = $this->call($this->key, 'GET', 'list-document-comments', ['document_id' => $id, 'html' => 1]);
        $this->assertSame(200, $s);
        $this->assertSame([$bid, $cid], array_column($l['data']['comments'], 'id'));
        $this->assertStringContainsString('<strong>note</strong>', $l['data']['comments'][1]['html']);
        $this->assertSame(2, $l['meta']['count']);

        [$s, $r] = $this->call($this->key, 'POST', 'resolve-document-comment', ['id' => $cid]);
        $this->assertSame(200, $s);
        $this->assertNotNull($r['data']['comment']['resolved_at']);
        [, $l] = $this->call($this->key, 'GET', 'list-document-comments', ['document_id' => $id]);
        $this->assertSame([$bid], array_column($l['data']['comments'], 'id'));
        [, $l] = $this->call($this->key, 'GET', 'list-document-comments', ['document_id' => $id, 'include_resolved' => 1]);
        $this->assertCount(2, $l['data']['comments']);
        [, $r] = $this->call($this->key, 'POST', 'reopen-document-comment', ['id' => $cid]);
        $this->assertNull($r['data']['comment']['resolved_at']);

        [$s] = $this->call($this->key, 'POST', 'delete-document-comment', ['id' => $cid]);
        $this->assertSame(200, $s);
        [$s, $e] = $this->call($this->key, 'POST', 'delete-document-comment', ['id' => $cid]);
        $this->assertSame(404, $s);
        $this->assertSame('comment.not_found', $e['error_object']['code']);

        $db = new PDO('sqlite:' . $this->dbPath);
        $actions = $db->query("SELECT action FROM audit_logs WHERE action LIKE 'comment.%'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['comment.create', 'comment.resolve', 'comment.reopen', 'comment.delete'] as $a) {
            $this->assertContains($a, $actions);
        }
        $details = implode(' ', $db->query("SELECT details_json FROM audit_logs WHERE action LIKE 'comment.%'")->fetchAll(PDO::FETCH_COLUMN));
        $this->assertStringNotContainsString('second', $details);
        $this->assertStringNotContainsString('note', $details);
    }

    public function testValidation(): void
    {
        $id = $this->mkDoc();
        foreach ([['document_id' => $id, 'body_md' => ''], ['document_id' => $id, 'body_md' => '   '], ['document_id' => $id]] as $p) {
            [$s, $e] = $this->call($this->key, 'POST', 'create-document-comment', $p);
            $this->assertSame(400, $s);
            $this->assertSame('validation.missing_body', $e['error_object']['code']);
        }
        [$s] = $this->call($this->key, 'POST', 'create-document-comment', ['body_md' => 'x']);
        $this->assertSame(400, $s);
        [$s] = $this->call($this->key, 'POST', 'create-document-comment', ['document_id' => $id, 'body_md' => str_repeat('a', 20001)]);
        $this->assertSame(400, $s);
        [$s] = $this->call($this->key, 'POST', 'create-document-comment', ['document_id' => 99999, 'body_md' => 'x']);
        $this->assertSame(404, $s);
    }

    public function testTrashedDocument(): void
    {
        $id = $this->mkDoc();
        $this->call($this->key, 'POST', 'create-document-comment', ['document_id' => $id, 'body_md' => 'kept']);
        $this->call($this->key, 'POST', 'delete-document', ['id' => $id]);
        [$s, $e] = $this->call($this->key, 'POST', 'create-document-comment', ['document_id' => $id, 'body_md' => 'x']);
        $this->assertSame(409, $s);
        $this->assertSame('document.trashed', $e['error_object']['code']);
        $this->assertSame(404, $this->call($this->key, 'GET', 'list-document-comments', ['document_id' => $id])[0]);
        [$s, $l] = $this->call($this->key, 'GET', 'list-document-comments', ['document_id' => $id, 'include_trashed' => 1]);
        $this->assertSame(200, $s);
        $this->assertCount(1, $l['data']['comments']);
    }

    public function testAgentPoliciesAndAuthorOnlyDelete(): void
    {
        $id = $this->mkDoc();
        $propose = $this->agentKey('bot1', 'propose');
        $readOnly = $this->agentKey('bot2', 'read_only');
        $full = $this->agentKey('bot3', 'full_manage');
        $none = $this->agentKey('bot4', null);

        [$s, $c] = $this->call($this->key, 'POST', 'create-document-comment', ['document_id' => $id, 'body_md' => 'human']);
        $humanId = $c['data']['comment']['id'];

        [$s, $e] = $this->call($readOnly, 'POST', 'create-document-comment', ['document_id' => $id, 'body_md' => 'nope']);
        $this->assertSame(403, $s);
        $this->assertSame('policy.comment_denied', $e['error_object']['code']);
        foreach (['resolve', 'reopen', 'delete'] as $n) {
            $this->assertSame(403, $this->call($readOnly, 'POST', "$n-document-comment", ['id' => $humanId])[0], $n);
        }
        [$s, $l] = $this->call($readOnly, 'GET', 'list-document-comments', ['document_id' => $id]);
        $this->assertSame(200, $s);
        $this->assertCount(1, $l['data']['comments']);

        foreach ([$propose, $full, $none] as $k) {
            [$s, $r] = $this->call($k, 'POST', 'create-document-comment', ['document_id' => $id, 'body_md' => 'agent note']);
            $this->assertSame(201, $s, json_encode($r));
        }
        [, $r] = $this->call($propose, 'POST', 'create-document-comment', ['document_id' => $id, 'body_md' => 'mine']);
        $agentComment = $r['data']['comment']['id'];

        // author-only: admin (human) cannot delete an agent's comment; agent cannot delete the human's
        [$s, $e] = $this->call($this->key, 'POST', 'delete-document-comment', ['id' => $agentComment]);
        $this->assertSame(403, $s);
        $this->assertSame('comment.author_only', $e['error_object']['code']);
        $this->assertSame(403, $this->call($propose, 'POST', 'delete-document-comment', ['id' => $humanId])[0]);
        $this->assertSame(200, $this->call($propose, 'POST', 'delete-document-comment', ['id' => $agentComment])[0]);
        // anyone with comment rights may resolve
        $this->assertSame(200, $this->call($propose, 'POST', 'resolve-document-comment', ['id' => $humanId])[0]);

        [$s, $folder] = $this->call($this->key, 'POST', 'create-folder', ['name' => 'Locked']);
        $this->assertSame(201, $s, json_encode($folder));
        $fid = $folder['data']['folder']['id'];
        [$s, $doc] = $this->call($this->key, 'POST', 'create-document', ['title' => 'In locked', 'folder_id' => $fid]);
        $this->assertSame(201, $s, json_encode($doc));
        $lockedDoc = $doc['data']['document']['id'];
        [$s, $bot] = $this->call($this->key, 'POST', 'create-user', ['username' => 'bot5', 'email' => 'bot5@example.com', 'password' => 'password-123', 'account_type' => 'agent']);
        $this->assertSame(201, $s, json_encode($bot));
        $botId = $bot['data']['user']['id'];
        [$s] = $this->call($this->key, 'POST', 'set-agent-policy', ['agent_user_id' => $botId, 'folder_id' => $fid, 'level' => 'read_only']);
        $this->assertSame(200, $s);
        [$s, $k] = $this->call($this->key, 'POST', 'create-api-key', ['name' => 'ak5', 'user_id' => $botId]);
        $botKey = $k['data']['api_key']['api_key'];
        $this->assertSame(403, $this->call($botKey, 'POST', 'create-document-comment', ['document_id' => $lockedDoc, 'body_md' => 'no'])[0]);
        $this->assertSame(201, $this->call($botKey, 'POST', 'create-document-comment', ['document_id' => $id, 'body_md' => 'yes'])[0]);
    }

    public function testCommentsNotSearchableAndBodyUntouched(): void
    {
        $id = $this->mkDoc('searchable ordinary text');
        $this->call($this->key, 'POST', 'create-document-comment', ['document_id' => $id, 'body_md' => 'xylophonic secretword']);
        [$s, $r] = $this->call($this->key, 'GET', 'search', ['q' => 'secretword']);
        $this->assertSame(200, $s);
        $this->assertSame([], $r['data']['items'] ?? $r['data']['results'] ?? []);
        [, $r] = $this->call($this->key, 'GET', 'search', ['q' => 'ordinary']);
        $this->assertNotEmpty(json_encode($r['data']));
        $this->assertStringContainsString('ordinary', json_encode($r['data']));
        [, $d] = $this->call($this->key, 'GET', 'get-document', ['id' => $id]);
        $this->assertSame('searchable ordinary text', $d['data']['document']['body_md']);
        $this->assertSame(1, $d['data']['document']['version']);
    }
}
