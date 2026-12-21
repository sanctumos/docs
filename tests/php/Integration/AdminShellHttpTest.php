<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PDO;
use Psr\Http\Message\ResponseInterface;
use SanctumDocs\Tests\TestCase;
use Symfony\Component\Process\Process;

/** P5-1 admin shell over real HTTP (php -S): redirects, login/CSRF/session cookie, pages, skins, logout, share skinless. */
final class AdminShellHttpTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private PDO $db;
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/skin.php';
        $this->dbPath = $this->tmpDir . '/shell.db';
        $this->db = docsOpenDb($this->dbPath);
        docsEnsureUnfiledFolder($this->db);
        $this->admin = docsCreateUser(['username' => 'mark', 'email' => 'mark@example.com', 'password' => 'password-123', 'role' => 'admin', 'display_name' => 'Mark'], $this->db);
        $this->boot([]);
    }

    protected function tearDown(): void
    {
        $this->stop();
        foreach (['-wal', '-shm'] as $sfx) {
            @unlink($this->dbPath . $sfx);
        }
        parent::tearDown();
    }

    private function boot(array $env): void
    {
        $this->stop();
        [$this->server, $this->base] = $this->startPublicPhpServer($env + ['DOCS_DB_PATH' => $this->dbPath]);
    }

    private function stop(): void
    {
        if ($this->server !== null) {
            $this->server->stop(2, SIGKILL);
            $this->server = null;
        }
    }

    private function http(?CookieJar $jar = null): Client
    {
        return new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10, 'allow_redirects' => false, 'cookies' => $jar ?? new CookieJar()]);
    }

    private function csrfFrom(ResponseInterface $r): string
    {
        $this->assertSame(1, preg_match('/name="csrf_token" value="([0-9a-f]+)"/', (string)$r->getBody(), $m));
        return $m[1];
    }

    /** Sign in through the HTML form; returns the jar holding the session cookie. */
    private function login(string $user = 'mark', string $pass = 'password-123', ?ResponseInterface &$res = null): CookieJar
    {
        $jar = new CookieJar();
        $c = $this->http($jar);
        $token = $this->csrfFrom($c->get('/admin/login.php'));
        $res = $c->post('/admin/login.php', ['form_params' => ['csrf_token' => $token, 'username' => $user, 'password' => $pass]]);
        return $jar;
    }

    public function testRootAndUnauthenticatedAdminRedirectToLogin(): void
    {
        $c = $this->http();
        $r = $c->get('/');
        $this->assertSame(302, $r->getStatusCode());
        $this->assertSame('/admin/', $r->getHeaderLine('Location'));
        foreach (['/admin/', '/admin/index.php', '/admin/settings.php?tab=share', '/admin/proposals.php', '/admin/agents.php', '/admin/doc.php?id=1', '/admin/history.php?doc=1'] as $path) {
            $r = $c->get($path);
            $this->assertSame(302, $r->getStatusCode(), $path);
            $this->assertStringStartsWith('/admin/login.php?next=', $r->getHeaderLine('Location'), $path);
        }
        $r = $this->http()->get('/admin/login.php');
        $this->assertSame(200, $r->getStatusCode());
        $this->assertStringContainsString('sanctum_docs_session=', $r->getHeaderLine('Set-Cookie'));
        $this->assertStringContainsString('HttpOnly', $r->getHeaderLine('Set-Cookie'));
        $this->assertStringContainsString('data-skin-comp="hey"', (string)$r->getBody());
        $this->assertSame('SAMEORIGIN', $r->getHeaderLine('X-Frame-Options'));
        $this->assertSame('no-store', $r->getHeaderLine('Cache-Control'));
    }

    public function testLoginCsrfFailureSuccessAndAgentRefusal(): void
    {
        $jar = new CookieJar();
        $c = $this->http($jar);
        $c->get('/admin/login.php');
        $r = $c->post('/admin/login.php', ['form_params' => ['csrf_token' => 'forged', 'username' => 'mark', 'password' => 'password-123']]);
        $this->assertSame(403, $r->getStatusCode());
        $this->assertSame(302, $c->get('/admin/index.php')->getStatusCode(), 'forged CSRF does not sign in');

        $this->login('mark', 'nope-nope', $res);
        $this->assertSame(401, $res->getStatusCode());

        $agent = docsCreateUser(['username' => 'scout', 'email' => 'scout@example.com', 'account_type' => 'agent'], $this->db);
        $this->db->prepare('UPDATE users SET password_hash = :h WHERE id = :id')->execute([':h' => password_hash('agent-pass-123', PASSWORD_DEFAULT), ':id' => $agent['id']]);
        $jarAgent = $this->login('scout', 'agent-pass-123', $res);
        $this->assertSame(401, $res->getStatusCode(), 'agents cannot use the HTML login');
        $this->assertSame(302, $this->http($jarAgent)->get('/admin/index.php')->getStatusCode());

        $jar = $this->login('mark', 'password-123', $res);
        $this->assertSame(303, $res->getStatusCode());
        $this->assertSame('/admin/index.php', $res->getHeaderLine('Location'));
        $c = $this->http($jar);
        $home = $c->get('/admin/index.php');
        $this->assertSame(200, $home->getStatusCode());
        $html = (string)$home->getBody();
        $this->assertStringContainsString('<html lang="en" data-bs-theme="light" data-skin-comp="hey">', $html);
        $this->assertStringContainsString('data-doc-overlay="closed" data-doc-mode="none"', $html);
        $this->assertMatchesRegularExpression('/<main id="doc-main"[^>]*data-companion-context=/', $html);
        $this->assertStringContainsString('<h1 class="page-header__title">Docs</h1>', $html);
        $this->assertStringNotContainsString('doc-companion-bubble', $html, 'companion hidden by default');
        $this->assertStringContainsString('id="cmdk-modal"', $html);
    }

    public function testEveryShellPageRendersAndSkinsResolve(): void
    {
        $doc = docsCreateDocument(['title' => 'Runbook', 'body_md' => "# Hi\n\n**bold**\n"], $this->admin['id'], $this->db);
        $c = $this->http($this->login());
        foreach (['/admin/', '/admin/index.php?folder=' . $doc['folder_id'], '/admin/settings.php', '/admin/settings.php?tab=share', '/admin/settings.php?tab=webhooks',
            '/admin/proposals.php', '/admin/agents.php', '/admin/doc.php?id=' . $doc['id'], '/admin/doc.php?new=1', '/admin/history.php?doc=' . $doc['id']] as $path) {
            $r = $c->get($path);
            $this->assertSame(200, $r->getStatusCode(), $path);
            $this->assertStringContainsString('data-skin-comp="hey"', (string)$r->getBody(), $path);
        }
        $this->assertSame(404, $c->get('/admin/companion.php')->getStatusCode(), 'companion page off by default');
        $this->assertSame(404, $c->get('/admin/doc.php?id=999')->getStatusCode());

        $r = $c->get('/admin/settings.php?preview_skin=obsidian');
        $this->assertStringContainsString('data-bs-theme="dark" data-skin-comp="obsidian"', (string)$r->getBody());
        $this->assertStringContainsString('data-skin-comp="hey"', (string)$c->get('/admin/settings.php')->getBody(), 'preview is not persisted');

        $token = $this->csrfFrom($c->get('/admin/settings.php'));
        $r = $c->post('/admin/settings.php', ['form_params' => ['csrf_token' => $token, 'action' => 'save_skin', 'skin_slug' => 'brutalist']]);
        $this->assertSame(303, $r->getStatusCode());
        $this->assertStringContainsString('data-skin-comp="brutalist"', (string)$c->get('/admin/index.php')->getBody());

        foreach (['/assets/css/docs.css', '/assets/skins/brutalist.css', '/assets/fonts/brutalist.css', '/assets/vendor/bootstrap/5.3.3/bootstrap.bundle.min.js', '/assets/fonts/ibm-plex-mono-400-normal.woff2'] as $asset) {
            $this->assertSame(200, $c->get($asset)->getStatusCode(), $asset);
        }
    }

    public function testCompanionBubbleWhenEnabledUsesConfiguredName(): void
    {
        $this->boot(['DOCS_COMPANION_ENABLED' => '1', 'DOCS_COMPANION_NAME' => 'Zephyr']);
        $c = $this->http($this->login());
        $html = (string)$c->get('/admin/index.php')->getBody();
        $this->assertStringContainsString('aria-label="Ask Zephyr"', $html);
        $r = $c->get('/admin/companion.php');
        $this->assertSame(200, $r->getStatusCode());
        $this->assertStringContainsString('<title>Ask Zephyr · Docs</title>', (string)$r->getBody());
    }

    public function testMustChangePasswordBlocksTheShell(): void
    {
        $this->db->prepare('UPDATE users SET must_change_password = 1 WHERE id = :id')->execute([':id' => $this->admin['id']]);
        $jar = $this->login('mark', 'password-123', $res);
        $this->assertSame(303, $res->getStatusCode());
        $this->assertStringStartsWith('/admin/login.php?step=change-password', $res->getHeaderLine('Location'));
        $c = $this->http($jar);
        $r = $c->get('/admin/settings.php');
        $this->assertSame(302, $r->getStatusCode());
        $this->assertStringStartsWith('/admin/login.php?step=change-password', $r->getHeaderLine('Location'));
        $page = $c->get('/admin/login.php?step=change-password');
        $token = $this->csrfFrom($page);
        $r = $c->post('/admin/login.php', ['form_params' => ['csrf_token' => $token, 'new_password' => 'brand-new-pass', 'confirm_password' => 'brand-new-pass']]);
        $this->assertSame(303, $r->getStatusCode());
        $this->assertSame(200, $c->get('/admin/settings.php')->getStatusCode());
    }

    public function testLogoutIsPostWithCsrf(): void
    {
        $c = $this->http($this->login());
        $html = (string)$c->get('/admin/index.php')->getBody();
        $token = $this->csrfFrom($c->get('/admin/index.php'));
        $this->assertStringContainsString('action="/admin/logout.php"', $html);

        $r = $c->get('/admin/logout.php');
        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame(200, $c->get('/admin/index.php')->getStatusCode(), 'GET does not sign out');
        $this->assertSame(403, $c->post('/admin/logout.php', ['form_params' => ['csrf_token' => 'forged']])->getStatusCode());
        $this->assertSame(200, $c->get('/admin/index.php')->getStatusCode());

        $r = $c->post('/admin/logout.php', ['form_params' => ['csrf_token' => $token]]);
        $this->assertSame(303, $r->getStatusCode());
        $this->assertSame('/admin/login.php?signed_out=1', $r->getHeaderLine('Location'));
        $this->assertSame(302, $c->get('/admin/index.php')->getStatusCode());
    }

    public function testSharePageStaysSkinlessEvenWithASavedSkin(): void
    {
        docsSaveUserSkin($this->admin['id'], 'obsidian', $this->db);
        docsSetDefaultSkin('brutalist', $this->db);
        $doc = docsCreateDocument(['title' => 'Public', 'body_md' => "# Public\n"], $this->admin['id'], $this->db);
        $token = docsEnableShare($this->db, docsGetUserById($this->admin['id'], $this->db), $doc['id'])['share_token'];
        $c = $this->http($this->login());
        $r = $c->get('/share.php?token=' . $token);
        $this->assertSame(200, $r->getStatusCode());
        $body = (string)$r->getBody();
        foreach (['data-skin-comp', '/assets/skins/', '/assets/fonts/', '/assets/css/docs.css', 'doc-navbar'] as $leak) {
            $this->assertStringNotContainsString($leak, $body, $leak);
        }
    }
}
