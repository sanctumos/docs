<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PDO;
use SanctumDocs\Tests\TestCase;
use Symfony\Component\Process\Process;

final class ProposalsOutboxApiTest extends TestCase
{
    private ?Process $server = null;
    private ?Process $stub = null;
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
        [$this->server, $this->base] = $this->startPublicPhpServer(['DOCS_DB_PATH' => $this->dbPath, 'DOCS_ALLOW_LOCAL_WEBHOOKS' => '1']);
        $this->sess = $this->client(new CookieJar());
        $res = $this->sess->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'admin-pass-123']]);
        $this->csrf = $this->j($res)['data']['csrf_token'];
        $res = $this->sess->post('/api/create-api-key.php', ['json' => ['name' => 'k'], 'headers' => ['X-CSRF-Token' => $this->csrf]]);
        $this->key = $this->j($res)['data']['api_key']['api_key'];
    }

    protected function tearDown(): void
    {
        foreach ([$this->server, $this->stub] as $p) {
            $p?->stop(2, SIGKILL);
        }
        $this->server = $this->stub = null;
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

    private function agentKey(string $name, ?string $policy, ?int $max = null): array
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
        if ($max !== null) {
            $db->prepare('UPDATE agent_policies SET max_proposals_per_hour = :m WHERE agent_user_id = :u AND folder_id IS NULL')->execute([':m' => $max, ':u' => $uid]);
        }
        [$s, $k] = $this->call($this->key, 'POST', 'create-api-key', ['name' => 'ak', 'user_id' => $uid]);
        $this->assertSame(201, $s, json_encode($k));
        return [$k['data']['api_key']['api_key'], $uid];
    }

    private function mkDoc(string $body = "a\nb\nc\n", ?int $folderId = null): array
    {
        [$s, $d] = $this->call($this->key, 'POST', 'create-document', ['title' => 'Doc', 'body_md' => $body] + ($folderId ? ['folder_id' => $folderId] : []));
        $this->assertSame(201, $s, json_encode($d));
        return $d['data']['document'];
    }

    private function propose(string $key, int $docId, array $over = []): array
    {
        return $this->call($key, 'POST', 'create-proposal', $over + ['document_id' => $docId, 'proposal_type' => 'replace', 'base_version' => 1, 'proposed_body_md' => "a\nB\nc\n", 'rationale' => 'typo']);
    }

    public function testAuthMethodsAndNoBulkRoute(): void
    {
        $c = $this->client();
        foreach (['list-proposals', 'get-proposal', 'list-outbox', 'list-webhooks'] as $n) {
            $r = $c->get("/api/$n.php");
            $this->assertSame(401, $r->getStatusCode(), $n);
            $this->assertSame('auth.required', $this->j($r)['error_object']['code']);
        }
        foreach (['create-proposal', 'accept-proposal', 'reject-proposal', 'withdraw-proposal', 'ack-outbox', 'create-webhook', 'update-webhook', 'delete-webhook'] as $n) {
            $this->assertSame(401, $c->post("/api/$n.php", ['json' => []])->getStatusCode(), $n);
        }
        $this->assertSame(405, $c->get('/api/create-proposal.php', ['headers' => ['X-API-Key' => $this->key]])->getStatusCode());
        $this->assertSame(405, $c->post('/api/list-proposals.php', ['headers' => ['X-API-Key' => $this->key], 'json' => []])->getStatusCode());
        foreach (['bulk-accept-proposals', 'bulk-reject-proposals', 'accept-proposals', 'reject-proposals', 'bulk-proposals'] as $n) {
            $this->assertFileDoesNotExist(__DIR__ . "/../../../public/api/$n.php");
            $this->assertSame(404, $c->post("/api/$n.php", ['headers' => ['X-API-Key' => $this->key], 'json' => ['ids' => [1, 2]]])->getStatusCode());
        }
    }

    public function testCsrfRequiredForSessionWrites(): void
    {
        $doc = $this->mkDoc();
        $body = ['document_id' => $doc['id'], 'proposal_type' => 'replace', 'base_version' => 1, 'proposed_body_md' => 'x'];
        $this->assertSame(403, $this->sess->post('/api/create-proposal.php', ['json' => $body])->getStatusCode());
        $r = $this->sess->post('/api/create-proposal.php', ['json' => $body, 'headers' => ['X-CSRF-Token' => $this->csrf]]);
        $this->assertSame(201, $r->getStatusCode());
        $this->assertSame(403, $this->sess->post('/api/create-webhook.php', ['json' => ['url' => 'http://127.0.0.1:9/h']])->getStatusCode());
        $this->assertSame(403, $this->sess->post('/api/ack-outbox.php', ['json' => ['event_id' => 1]])->getStatusCode());
        $this->assertSame(200, $this->sess->get('/api/list-proposals.php')->getStatusCode());
    }

    public function testSubmitPoliciesAndErrors(): void
    {
        $doc = $this->mkDoc();
        [$prop] = $this->agentKey('prop', 'propose');
        [$ro] = $this->agentKey('ro', 'read_only');
        [$none] = $this->agentKey('none', null);
        [$s, $b] = $this->propose($prop, $doc['id']);
        $this->assertSame(201, $s, json_encode($b));
        $this->assertSame('pending', $b['data']['proposal']['status']);
        $this->assertSame(403, $this->propose($ro, $doc['id'])[0]);
        $this->assertSame(201, $this->propose($none, $doc['id'])[0]);
        $this->assertSame(201, $this->propose($this->key, $doc['id'])[0]);
        [$s, $b] = $this->propose($prop, $doc['id'], ['proposal_type' => 'comment']);
        $this->assertSame(400, $s);
        $this->assertSame('proposal.type_not_allowed', $b['error_object']['code']);
        [$s, $b] = $this->propose($prop, $doc['id'], ['base_version' => 9]);
        $this->assertSame(409, $s);
        $this->assertSame('proposal.stale', $b['error_object']['code']);
        $this->assertSame(404, $this->propose($prop, 9999)[0]);
        $this->assertSame(400, $this->propose($prop, $doc['id'], ['proposed_body_md' => null])[0]);
        [$s, $b] = $this->propose($prop, $doc['id'], ['proposal_type' => 'patch', 'proposed_body_md' => "@@ -1 +1 @@\n-nope\n+x\n"]);
        $this->assertSame(409, $s);
        $this->assertSame('proposal.patch_failed', $b['error_object']['code']);
        $this->call($this->key, 'POST', 'delete-document', ['id' => $doc['id']]);
        [$s, $b] = $this->propose($prop, $doc['id']);
        $this->assertSame(409, $s);
        $this->assertSame('document.trashed', $b['error_object']['code']);
    }

    public function testFolderOverrideGrantAndDeny(): void
    {
        [$s, $f] = $this->call($this->key, 'POST', 'create-folder', ['name' => 'Locked']);
        $this->assertSame(201, $s, json_encode($f));
        $fid = $f['data']['folder']['id'];
        $inFolder = $this->mkDoc('a', $fid);
        $outside = $this->mkDoc('a');
        [$k, $uid] = $this->agentKey('ov', 'propose');
        $db = new PDO('sqlite:' . $this->dbPath);
        $now = '2026-01-01T00:00:00Z';
        $db->prepare('INSERT INTO agent_policies (agent_user_id, folder_id, level, created_at, updated_at) VALUES (:u, :f, :l, :n, :n)')
            ->execute([':u' => $uid, ':f' => $fid, ':l' => 'read_only', ':n' => $now]);
        $this->assertSame(403, $this->propose($k, $inFolder['id'], ['proposed_body_md' => 'b'])[0]);
        $this->assertSame(201, $this->propose($k, $outside['id'], ['proposed_body_md' => 'b'])[0]);
        $db->exec("UPDATE agent_policies SET level = 'propose' WHERE folder_id = $fid");
        $db->exec("UPDATE agent_policies SET level = 'read_only' WHERE folder_id IS NULL AND agent_user_id = $uid");
        $this->assertSame(201, $this->propose($k, $inFolder['id'], ['proposed_body_md' => 'b'])[0]);
        $this->assertSame(403, $this->propose($k, $outside['id'], ['proposed_body_md' => 'c'])[0]);
    }

    public function testRateLimit(): void
    {
        $doc = $this->mkDoc();
        [$k] = $this->agentKey('rl', 'propose', 2);
        $this->assertSame(201, $this->propose($k, $doc['id'])[0]);
        $this->assertSame(201, $this->propose($k, $doc['id'])[0]);
        [$s, $b] = $this->propose($k, $doc['id']);
        $this->assertSame(429, $s);
        $this->assertSame('proposal.rate_limited', $b['error_object']['code']);
    }

    public function testQueueAcceptRejectWithdrawLifecycle(): void
    {
        $doc = $this->mkDoc();
        [$k, $uid] = $this->agentKey('writer', 'propose');
        [, $p1] = $this->propose($k, $doc['id']);
        [, $p2] = $this->propose($k, $doc['id'], ['proposed_body_md' => 'two']);
        [, $p3] = $this->propose($k, $doc['id'], ['proposed_body_md' => 'three']);
        $id1 = $p1['data']['proposal']['id'];
        $id2 = $p2['data']['proposal']['id'];
        $id3 = $p3['data']['proposal']['id'];

        [$s, $l] = $this->call($this->key, 'GET', 'list-proposals', ['status' => 'pending', 'document_id' => $doc['id']]);
        $this->assertSame(200, $s);
        $this->assertSame([$id1, $id2, $id3], array_column($l['data']['proposals'], 'id'));
        [, $g] = $this->call($this->key, 'GET', 'get-proposal', ['id' => $id1]);
        $this->assertFalse($g['data']['proposal']['stale']);
        $this->assertSame("a\nB\nc\n", $g['data']['proposal']['proposed_body_md']);
        $this->assertSame(404, $this->call($this->key, 'GET', 'get-proposal', ['id' => 999])[0]);
        $this->assertSame(400, $this->call($this->key, 'GET', 'get-proposal')[0]);

        // Agents cannot accept or reject; only the author may withdraw.
        $this->assertSame(403, $this->call($k, 'POST', 'accept-proposal', ['id' => $id1])[0]);
        $this->assertSame(403, $this->call($k, 'POST', 'reject-proposal', ['id' => $id1])[0]);
        $this->assertSame(403, $this->call($this->key, 'POST', 'withdraw-proposal', ['id' => $id3])[0]);

        // Human accept -> next version, authored by the human, even while an agent holds the lease.
        $this->call($k, 'POST', 'acquire-document-lease', ['id' => $doc['id']]);
        [$s, $a] = $this->call($this->key, 'POST', 'accept-proposal', ['id' => $id1]);
        $this->assertSame(200, $s, json_encode($a));
        $this->assertSame(2, $a['data']['document']['version']);
        $this->assertSame("a\nB\nc\n", $a['data']['document']['body_md']);
        $this->assertSame('accepted', $a['data']['proposal']['status']);
        [, $revs] = $this->call($this->key, 'GET', 'list-document-revisions', ['id' => $doc['id']]);
        $this->assertSame("Accepted writer's replace", $revs['data']['revisions'][0]['change_summary']);
        $this->assertSame(1, $revs['data']['revisions'][0]['created_by']);

        // Stale accept, and the stale flag in the queue.
        [$s, $b] = $this->call($this->key, 'POST', 'accept-proposal', ['id' => $id2]);
        $this->assertSame(409, $s);
        $this->assertSame('proposal.stale', $b['error_object']['code']);
        [, $g] = $this->call($this->key, 'GET', 'get-proposal', ['id' => $id2]);
        $this->assertTrue($g['data']['proposal']['stale']);

        [$s, $r] = $this->call($this->key, 'POST', 'reject-proposal', ['id' => $id2, 'review_note' => 'outdated']);
        $this->assertSame(200, $s);
        $this->assertSame('outdated', $r['data']['proposal']['review_note']);
        [$s, $w] = $this->call($k, 'POST', 'withdraw-proposal', ['id' => $id3]);
        $this->assertSame('withdrawn', $w['data']['proposal']['status']);
        $this->assertSame(409, $this->call($k, 'POST', 'withdraw-proposal', ['id' => $id3])[0]);
        $this->assertSame(409, $this->call($this->key, 'POST', 'accept-proposal', ['id' => $id1])[0]);
        $this->assertSame(0, $this->call($this->key, 'GET', 'list-proposals', ['status' => 'pending'])[1]['meta']['count']);

        // Audit trail never contains proposed bodies.
        [, $audit] = $this->call($this->key, 'GET', 'list-audit-logs', ['limit' => 200]);
        $actions = array_column($audit['data']['logs'] ?? $audit['data']['audit_logs'] ?? [], 'action');
        foreach (['proposal.submit', 'proposal.accept', 'proposal.reject', 'proposal.withdraw'] as $act) {
            $this->assertContains($act, $actions);
        }
        $this->assertStringNotContainsString('three', json_encode($audit));
    }

    public function testPatchProposalThroughApi(): void
    {
        $doc = $this->mkDoc("one\ntwo\nthree\n");
        [$k] = $this->agentKey('patcher', 'propose');
        $diff = "--- a\n+++ b\n@@ -1,3 +1,3 @@\n one\n-two\n+TWO\n three\n";
        [$s, $p] = $this->propose($k, $doc['id'], ['proposal_type' => 'patch', 'proposed_body_md' => $diff]);
        $this->assertSame(201, $s, json_encode($p));
        $this->assertSame("one\nTWO\nthree\n", $p['data']['proposal']['proposed_body_md']);
        [$s, $a] = $this->call($this->key, 'POST', 'accept-proposal', ['id' => $p['data']['proposal']['id'], 'change_summary' => 'merged']);
        $this->assertSame("one\nTWO\nthree\n", $a['data']['document']['body_md']);
    }

    /** Edit & Accept (§6.3): body_md + expected_version accept the human's reviewed text, even when stale. */
    public function testEditAndAcceptThroughApi(): void
    {
        $doc = $this->mkDoc();
        [$k] = $this->agentKey('editor', 'propose');
        [, $p] = $this->propose($k, $doc['id'], ['proposed_title' => 'Agent title']);
        $id = $p['data']['proposal']['id'];
        $this->call($this->key, 'POST', 'update-document', ['id' => $doc['id'], 'body_md' => "moved\n", 'expected_version' => 1]);
        $this->assertSame('proposal.stale', $this->call($this->key, 'POST', 'accept-proposal', ['id' => $id])[1]['error_object']['code']);

        [$s, $c] = $this->call($this->key, 'POST', 'accept-proposal', ['id' => $id, 'body_md' => "mine\n", 'expected_version' => 1]);
        $this->assertSame(409, $s);
        $this->assertSame('document.version_conflict', $c['error_object']['code']);
        $this->assertSame(2, $c['current_version']);

        [$s, $a] = $this->call($this->key, 'POST', 'accept-proposal', ['id' => $id, 'title' => 'Reviewed', 'body_md' => "mine\n", 'expected_version' => 2, 'change_summary' => "Accepted Editor's replace"]);
        $this->assertSame(200, $s, json_encode($a));
        $this->assertSame(3, $a['data']['document']['version']);
        $this->assertSame('Reviewed', $a['data']['document']['title']);
        $this->assertSame("mine\n", $a['data']['document']['body_md']);
        $this->assertSame('accepted', $a['data']['proposal']['status']);
        [, $audit] = $this->call($this->key, 'GET', 'list-audit-logs', ['action' => 'proposal.accept']);
        $logs = $audit['data']['logs'] ?? $audit['data']['audit_logs'] ?? [];
        $this->assertTrue((bool)($logs[0]['details']['edited'] ?? json_decode((string)($logs[0]['details_json'] ?? '{}'), true)['edited'] ?? false));
    }

    public function testOutboxListAndAck(): void
    {
        $doc = $this->mkDoc();
        [, $p] = $this->propose($this->key, $doc['id']);
        $this->call($this->key, 'POST', 'accept-proposal', ['id' => $p['data']['proposal']['id']]);
        $this->call($this->key, 'POST', 'delete-document', ['id' => $doc['id']]);
        $this->call($this->key, 'POST', 'restore-document', ['id' => $doc['id']]);
        [$s, $l] = $this->call($this->key, 'GET', 'list-outbox');
        $this->assertSame(200, $s);
        $types = array_column($l['data']['events'], 'event_type');
        $this->assertSame(['document.created', 'proposal.submitted', 'document.updated', 'proposal.accepted', 'document.trashed', 'document.restored'], $types);
        $this->assertArrayNotHasKey('body_md', $l['data']['events'][0]['payload']);
        $first = $l['data']['events'][0]['id'];
        [, $l2] = $this->call($this->key, 'GET', 'list-outbox', ['since_id' => $first, 'event_type' => 'proposal.accepted', 'limit' => 5]);
        $this->assertCount(1, $l2['data']['events']);
        [$s, $ack] = $this->call($this->key, 'POST', 'ack-outbox', ['event_id' => $first]);
        $this->assertSame(200, $s);
        $this->assertNotNull($ack['data']['event']['acked_at']);
        $this->assertSame(404, $this->call($this->key, 'POST', 'ack-outbox', ['id' => 9999])[0]);
        $this->assertCount(5, $this->call($this->key, 'GET', 'list-outbox', ['unacked' => 1])[1]['data']['events']);
    }

    public function testWebhookCrudSecretOnceAndAdminOnly(): void
    {
        [$agent] = $this->agentKey('hooker', 'propose');
        $this->assertSame(403, $this->call($agent, 'POST', 'create-webhook', ['url' => 'http://127.0.0.1:9/h'])[0]);
        $this->assertSame(403, $this->call($agent, 'GET', 'list-webhooks')[0]);
        [$s, $c] = $this->call($this->key, 'POST', 'create-webhook', ['url' => 'http://127.0.0.1:9/h', 'events' => ['proposal.*'], 'name' => 'stub']);
        $this->assertSame(201, $s, json_encode($c));
        $secret = $c['data']['webhook']['secret'];
        $this->assertStringStartsWith('whsec_', $secret);
        [, $l] = $this->call($this->key, 'GET', 'list-webhooks');
        $this->assertCount(1, $l['data']['webhooks']);
        $this->assertStringNotContainsString($secret, json_encode($l));
        [$s, $u] = $this->call($this->key, 'POST', 'update-webhook', ['id' => $c['data']['webhook']['id'], 'is_active' => false]);
        $this->assertSame(200, $s);
        $this->assertFalse($u['data']['webhook']['is_active']);
        $this->assertStringNotContainsString($secret, json_encode($u));
        $this->assertSame(400, $this->call($this->key, 'POST', 'create-webhook', ['url' => 'nope'])[0]);
        $this->assertSame(200, $this->call($this->key, 'POST', 'delete-webhook', ['id' => $c['data']['webhook']['id']])[0]);
        $this->assertSame(404, $this->call($this->key, 'POST', 'delete-webhook', ['id' => $c['data']['webhook']['id']])[0]);
    }

    public function testCliDispatchSignsAgainstLocalStub(): void
    {
        $capture = $this->tmpDir . '/capture.jsonl';
        $router = $this->tmpDir . '/stub.php';
        file_put_contents($router, '<?php file_put_contents(' . var_export($capture, true) . ', json_encode(["sig" => $_SERVER["HTTP_X_DOCS_SIGNATURE"] ?? null, "event" => $_SERVER["HTTP_X_DOCS_EVENT"] ?? null, "body" => file_get_contents("php://input")]) . "\n", FILE_APPEND); http_response_code(200); echo "ok";');
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr((string)stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);
        $this->stub = new Process([PHP_BINARY, '-S', "127.0.0.1:$port", $router]);
        $this->stub->start();
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline && @fsockopen('127.0.0.1', $port) === false) {
            usleep(100000);
        }

        [$s, $c] = $this->call($this->key, 'POST', 'create-webhook', ['url' => "http://127.0.0.1:$port/hook", 'events' => ['document.*']]);
        $this->assertSame(201, $s, json_encode($c));
        $secret = $c['data']['webhook']['secret'];
        $this->mkDoc();

        $env = ['DOCS_DB_PATH' => $this->dbPath, 'DOCS_ALLOW_LOCAL_WEBHOOKS' => '1'];
        [$code, $out] = $this->runPhp(__DIR__ . '/../../../tools/dispatch-outbox.php', ['--limit=10'], $env);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('1 delivered', $out);
        $lines = array_filter(explode("\n", (string)file_get_contents($capture)));
        $this->assertCount(1, $lines);
        $got = json_decode(array_values($lines)[0], true);
        $this->assertSame('document.created', $got['event']);
        $this->assertSame('sha256=' . hash_hmac('sha256', $got['body'], $secret), $got['sig']);
        $this->assertSame('document.created', json_decode($got['body'], true)['event']);
        $this->assertStringNotContainsString('body_md', $got['body']);

        // Second run has nothing left; blocked without the local-webhook opt-in is exercised in unit tests.
        [$code, $out] = $this->runPhp(__DIR__ . '/../../../tools/dispatch-outbox.php', [], $env);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Processed 0', $out);
        $this->assertSame(200, $this->call($this->key, 'GET', 'list-webhooks')[1]['data']['webhooks'][0]['last_status_code']);
    }

    public function testDispatcherLockAndWebGuard(): void
    {
        $lockFile = sys_get_temp_dir() . '/sanctum-docs-dispatch-' . md5($this->tmpDir . '/cli.db') . '.lock';
        $fh = fopen($lockFile, 'c');
        flock($fh, LOCK_EX | LOCK_NB);
        [$code, $out] = $this->runPhp(__DIR__ . '/../../../tools/dispatch-outbox.php');
        flock($fh, LOCK_UN);
        fclose($fh);
        @unlink($lockFile);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Another dispatcher is running', $out);
        $this->assertSame(404, $this->client()->get('/tools/dispatch-outbox.php')->getStatusCode());
    }
}
