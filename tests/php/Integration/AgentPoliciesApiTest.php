<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumDocs\Tests\TestCase;
use Symfony\Component\Process\Process;

final class AgentPoliciesApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $adminKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/api.db';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=admin-pass-123'], ['DOCS_DB_PATH' => $this->dbPath]);
        $this->assertSame(0, $code);
        [$this->server, $this->base] = $this->startPublicPhpServer(['DOCS_DB_PATH' => $this->dbPath]);
        $c = new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10, 'cookies' => new CookieJar()]);
        $res = $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'admin-pass-123']]);
        $csrf = json_decode((string)$res->getBody(), true)['data']['csrf_token'];
        $k = $c->post('/api/create-api-key.php', ['json' => ['name' => 'k'], 'headers' => ['X-CSRF-Token' => $csrf]]);
        $this->adminKey = json_decode((string)$k->getBody(), true)['data']['api_key']['api_key'];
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

    /** @return array{0:int,1:array} */
    private function call(?string $key, string $method, string $name, array $data = []): array
    {
        $opts = ['headers' => $key === null ? [] : ['X-API-Key' => $key]];
        $url = "/api/$name.php";
        if ($method === 'GET') {
            $url .= $data ? '?' . http_build_query($data) : '';
        } else {
            $opts['json'] = $data;
        }
        $res = (new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10]))->request($method, $url, $opts);
        $d = json_decode((string)$res->getBody(), true);
        $this->assertIsArray($d, (string)$res->getBody());
        return [$res->getStatusCode(), $d];
    }

    /** @return array{0:int,1:string} agent id + key */
    private function agent(string $name): array
    {
        [$s, $b] = $this->call($this->adminKey, 'POST', 'create-user', ['username' => $name, 'email' => "$name@example.com", 'account_type' => 'agent']);
        $this->assertSame(201, $s, json_encode($b));
        $id = $b['data']['user']['id'];
        [$s, $k] = $this->call($this->adminKey, 'POST', 'create-api-key', ['name' => 'ak', 'user_id' => $id]);
        $this->assertSame(201, $s, json_encode($k));
        return [$id, $k['data']['api_key']['api_key']];
    }

    private function mkDoc(?int $folderId = null): array
    {
        [$s, $b] = $this->call($this->adminKey, 'POST', 'create-document', ['title' => 'Doc', 'body_md' => 'orig'] + ($folderId ? ['folder_id' => $folderId] : []));
        $this->assertSame(201, $s, json_encode($b));
        return $b['data']['document'];
    }

    private function mkFolder(string $name): int
    {
        [$s, $b] = $this->call($this->adminKey, 'POST', 'create-folder', ['name' => $name]);
        $this->assertSame(201, $s);
        return $b['data']['folder']['id'];
    }

    public function testUnauthenticated401(): void
    {
        foreach ([['GET', 'get-agent-policy'], ['GET', 'list-agent-policies'], ['POST', 'set-agent-policy']] as [$m, $n]) {
            $this->assertSame(401, $this->call(null, $m, $n)[0], $n);
        }
    }

    public function testNonAdminAndAgentCannotManagePolicies(): void
    {
        [$id, $key] = $this->agent('bot1');
        foreach ([['GET', 'get-agent-policy'], ['GET', 'list-agent-policies'], ['POST', 'set-agent-policy']] as [$m, $n]) {
            $this->assertSame(403, $this->call($key, $m, $n, ['agent_user_id' => $id, 'level' => 'full_manage'])[0], $n);
        }
        $this->assertSame(405, $this->call($this->adminKey, 'GET', 'set-agent-policy')[0]);
    }

    public function testAdminSetGetListAndValidation(): void
    {
        [$id] = $this->agent('bot2');
        $fid = $this->mkFolder('Area');
        [$s, $b] = $this->call($this->adminKey, 'GET', 'get-agent-policy', ['agent_user_id' => $id]);
        $this->assertSame(200, $s);
        $this->assertSame('propose', $b['data']['effective_level']);
        $this->assertSame('propose', $b['data']['policy']['level']);

        [$s, $b] = $this->call($this->adminKey, 'POST', 'set-agent-policy', ['agent_user_id' => $id, 'folder_id' => $fid, 'level' => 'full_manage']);
        $this->assertSame(200, $s, json_encode($b));
        $pid = $b['data']['policy']['id'];
        [$s, $b] = $this->call($this->adminKey, 'POST', 'set-agent-policy', ['agent_user_id' => $id, 'folder_id' => $fid, 'level' => 'full_manage']);
        $this->assertSame($pid, $b['data']['policy']['id'], 'idempotent');

        [, $g] = $this->call($this->adminKey, 'GET', 'get-agent-policy', ['agent_user_id' => $id, 'folder_id' => $fid]);
        $this->assertSame('full_manage', $g['data']['effective_level']);
        [, $g] = $this->call($this->adminKey, 'GET', 'get-agent-policy', ['agent_user_id' => $id]);
        $this->assertSame('propose', $g['data']['effective_level']);

        [$s, $l] = $this->call($this->adminKey, 'GET', 'list-agent-policies', ['agent_user_id' => $id]);
        $this->assertSame(200, $s);
        $this->assertSame(2, $l['meta']['count'] ?? count($l['data']['policies']));
        [, $all] = $this->call($this->adminKey, 'GET', 'list-agent-policies');
        $this->assertGreaterThanOrEqual(2, count($all['data']['policies']));

        // validation
        $this->assertSame(400, $this->call($this->adminKey, 'POST', 'set-agent-policy', ['agent_user_id' => $id, 'level' => 'inbox_capture'])[0]);
        $this->assertSame(400, $this->call($this->adminKey, 'POST', 'set-agent-policy', ['agent_user_id' => $id])[0]);
        $this->assertSame(400, $this->call($this->adminKey, 'POST', 'set-agent-policy', ['level' => 'propose'])[0]);
        $this->assertSame(400, $this->call($this->adminKey, 'POST', 'set-agent-policy', ['agent_user_id' => $id, 'folder_id' => 'abc', 'level' => 'propose'])[0]);
        $this->assertSame(400, $this->call($this->adminKey, 'POST', 'set-agent-policy', ['agent_user_id' => 1, 'level' => 'propose'])[0], 'human target');
        $this->assertSame(404, $this->call($this->adminKey, 'POST', 'set-agent-policy', ['agent_user_id' => 99999, 'level' => 'propose'])[0]);
        $this->assertSame(404, $this->call($this->adminKey, 'POST', 'set-agent-policy', ['agent_user_id' => $id, 'folder_id' => 99999, 'level' => 'propose'])[0]);
        $this->assertSame(400, $this->call($this->adminKey, 'GET', 'get-agent-policy', ['agent_user_id' => 1])[0]);
        $this->assertSame(404, $this->call($this->adminKey, 'GET', 'get-agent-policy', ['agent_user_id' => 99999])[0]);
        $this->assertSame(404, $this->call($this->adminKey, 'GET', 'get-agent-policy', ['agent_user_id' => $id, 'folder_id' => 99999])[0]);
        $this->assertSame(400, $this->call($this->adminKey, 'GET', 'get-agent-policy')[0]);

        [, $audit] = $this->call($this->adminKey, 'GET', 'list-audit-logs', ['action' => 'agent_policy.set']);
        $this->assertNotEmpty($audit['data']['audit_logs'] ?? $audit['data']['logs'] ?? $audit['data']);
    }

    public function testDefaultProposeCannotWriteFullManageCan(): void
    {
        [$id, $key] = $this->agent('bot3');
        $doc = $this->mkDoc();
        $upd = ['id' => $doc['id'], 'expected_version' => 1, 'body_md' => 'x'];
        $this->assertSame(403, $this->call($key, 'POST', 'update-document', $upd)[0]);
        $this->call($this->adminKey, 'POST', 'set-agent-policy', ['agent_user_id' => $id, 'level' => 'full_manage']);
        $this->assertSame(200, $this->call($key, 'POST', 'update-document', $upd)[0]);
        $this->call($this->adminKey, 'POST', 'set-agent-policy', ['agent_user_id' => $id, 'level' => 'read_only']);
        $this->assertSame(403, $this->call($key, 'POST', 'update-document', ['expected_version' => 2] + $upd)[0]);
        $this->assertSame(200, $this->call($key, 'GET', 'get-document', ['id' => $doc['id']])[0], 'read_only can read');
        $this->assertSame(200, $this->call($key, 'GET', 'search', ['q' => 'Doc'])[0], 'read_only can search');
    }

    public function testFolderOverrideGrantsAndDenies(): void
    {
        [$id, $key] = $this->agent('bot4');
        $open = $this->mkFolder('Open');
        $shut = $this->mkFolder('Shut');
        $dOpen = $this->mkDoc($open);
        $dShut = $this->mkDoc($shut);

        // grant: global propose, folder full_manage
        $this->call($this->adminKey, 'POST', 'set-agent-policy', ['agent_user_id' => $id, 'folder_id' => $open, 'level' => 'full_manage']);
        $this->assertSame(200, $this->call($key, 'POST', 'update-document', ['id' => $dOpen['id'], 'expected_version' => 1, 'body_md' => 'a'])[0]);
        $this->assertSame(201, $this->call($key, 'POST', 'create-document', ['title' => 'N', 'folder_id' => $open])[0]);
        $this->assertSame(403, $this->call($key, 'POST', 'create-document', ['title' => 'N'])[0], 'Unfiled uses global propose');
        $this->assertSame(403, $this->call($key, 'POST', 'update-document', ['id' => $dShut['id'], 'expected_version' => 1, 'body_md' => 'a'])[0]);
        // moving a doc out of the granted folder into a non-granted one is denied
        $this->assertSame(403, $this->call($key, 'POST', 'update-document', ['id' => $dOpen['id'], 'expected_version' => 2, 'folder_id' => $shut])[0]);
        $this->assertSame(200, $this->call($key, 'POST', 'delete-document', ['id' => $dOpen['id']])[0]);
        $this->assertSame(200, $this->call($key, 'POST', 'restore-document', ['id' => $dOpen['id']])[0]);
        $this->assertSame(200, $this->call($key, 'POST', 'restore-document-revision', ['id' => $dOpen['id'], 'version' => 1])[0]);
        $this->assertSame(201, $this->call($key, 'POST', 'create-folder', ['name' => 'Sub', 'parent_id' => $open])[0]);
        $this->assertSame(200, $this->call($key, 'POST', 'update-folder', ['id' => $open, 'name' => 'Open2'])[0]);
        $this->assertSame(403, $this->call($key, 'POST', 'create-folder', ['name' => 'Top'])[0]);
        $this->assertSame(403, $this->call($key, 'POST', 'delete-document', ['id' => $dShut['id']])[0]);
        $this->assertSame(403, $this->call($key, 'POST', 'delete-folder', ['id' => $shut])[0]);

        // deny: global full_manage, folder read_only
        $this->call($this->adminKey, 'POST', 'set-agent-policy', ['agent_user_id' => $id, 'level' => 'full_manage']);
        $this->call($this->adminKey, 'POST', 'set-agent-policy', ['agent_user_id' => $id, 'folder_id' => $shut, 'level' => 'read_only']);
        $this->assertSame(403, $this->call($key, 'POST', 'update-document', ['id' => $dShut['id'], 'expected_version' => 1, 'body_md' => 'a'])[0]);
        $this->assertSame(403, $this->call($key, 'POST', 'create-document', ['title' => 'N', 'folder_id' => $shut])[0]);
        $this->assertSame(403, $this->call($key, 'POST', 'delete-document', ['id' => $dShut['id']])[0]);
        $this->assertSame(403, $this->call($key, 'POST', 'update-folder', ['id' => $shut, 'name' => 'z'])[0]);
        $this->assertSame(201, $this->call($key, 'POST', 'create-document', ['title' => 'Elsewhere'])[0]);
        $this->assertSame(200, $this->call($key, 'GET', 'get-document', ['id' => $dShut['id']])[0], 'read still allowed');
    }
}
