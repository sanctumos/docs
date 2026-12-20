<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumDocs\Tests\TestCase;
use Symfony\Component\Process\Process;

final class RenderMarkdownApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $pw = 'admin-pass-123';
    private string $adminKey = '';
    private string $agentKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->tmpDir . '/r.db';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=' . $this->pw], ['DOCS_DB_PATH' => $db]);
        $this->assertSame(0, $code);
        [$this->server, $this->base] = $this->startPublicPhpServer(['DOCS_DB_PATH' => $db]);
        $jar = new CookieJar();
        $c = $this->client($jar);
        $login = $this->j($c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => $this->pw]]));
        $csrf = $login['data']['csrf_token'];
        $this->adminKey = $this->j($c->post('/api/create-api-key.php', ['json' => ['name' => 'k'], 'headers' => ['X-CSRF-Token' => $csrf]]))['data']['api_key']['api_key'];
        $u = $this->j($this->client()->post('/api/create-user.php', ['headers' => ['X-API-Key' => $this->adminKey],
            'json' => ['username' => 'bot', 'email' => 'bot@example.com', 'password' => 'password-123', 'account_type' => 'agent']]));
        $k = $this->j($this->client()->post('/api/create-api-key.php', ['headers' => ['X-API-Key' => $this->adminKey],
            'json' => ['name' => 'agent', 'user_id' => $u['data']['user']['id']]]));
        $this->agentKey = $k['data']['api_key']['api_key'];
        $this->jar = $jar;
        $this->csrf = $csrf;
    }

    private CookieJar $jar;
    private string $csrf = '';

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
        $this->assertIsArray($d, 'non-JSON: ' . $res->getBody());
        return $d;
    }

    private function render(?string $key, array $json): array
    {
        $res = $this->client()->post('/api/render-markdown.php', ['json' => $json, 'headers' => $key ? ['X-API-Key' => $key] : []]);
        return [$res->getStatusCode(), $this->j($res)];
    }

    public function testRendersWithTocAndModes(): void
    {
        [$s, $b] = $this->render($this->adminKey, ['body_md' => "# Hi\n\n## There\n\n```mermaid\ngraph TD;A-->B\n```\n\n\$x\$", 'collect_toc' => true]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertStringContainsString('<h1 id="h-hi">Hi</h1>', $b['data']['html']);
        $this->assertStringContainsString('doc-mermaid', $b['data']['html']);
        $this->assertStringContainsString('doc-math', $b['data']['html']);
        $this->assertSame(['h-hi', 'h-there'], array_column($b['data']['toc'], 'id'));
        [$s, $b] = $this->render($this->adminKey, ['body_md' => 'x', 'mode' => 'public']);
        $this->assertSame(200, $s);
        $this->assertArrayNotHasKey('toc', $b['data']);
        [$s, $b] = $this->render($this->adminKey, ['mode' => 'weird']);
        $this->assertSame('', $b['data']['html']);
    }

    public function testXssEscaped(): void
    {
        [, $b] = $this->render($this->adminKey, ['body_md' => "<script>alert(1)</script> [x](javascript:alert(1)) ![i](data:text/html,x)"]);
        $this->assertStringNotContainsString('<script', $b['data']['html']);
        $this->assertStringNotContainsString('<a ', $b['data']['html']);
        $this->assertStringNotContainsString('<img', $b['data']['html']);
    }

    public function testValidation(): void
    {
        [$s, $b] = $this->render($this->adminKey, ['body_md' => str_repeat('a', 2000001)]);
        $this->assertSame(400, $s);
        $this->assertSame('validation.body_too_large', $b['error_object']['code']);
        [$s, $b] = $this->render($this->adminKey, ['body_md' => ['x']]);
        $this->assertSame(400, $s);
        $this->assertSame('validation.invalid_body', $b['error_object']['code']);
    }

    public function testAuth(): void
    {
        [$s, $b] = $this->render(null, ['body_md' => 'x']);
        $this->assertSame(401, $s);
        $this->assertSame('auth.required', $b['error_object']['code']);
        $this->assertSame(405, $this->client()->get('/api/render-markdown.php', ['headers' => ['X-API-Key' => $this->adminKey]])->getStatusCode());
    }

    public function testAgentProposeCanRender(): void
    {
        [$s, $b] = $this->render($this->agentKey, ['body_md' => '**ok**']);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertStringContainsString('<strong>ok</strong>', $b['data']['html']);
    }

    public function testSessionPostNeedsCsrf(): void
    {
        $c = $this->client($this->jar);
        $this->assertSame(403, $c->post('/api/render-markdown.php', ['json' => ['body_md' => 'x']])->getStatusCode());
        $res = $c->post('/api/render-markdown.php', ['json' => ['body_md' => 'x'], 'headers' => ['X-CSRF-Token' => $this->csrf]]);
        $this->assertSame(200, $res->getStatusCode());
    }
}
