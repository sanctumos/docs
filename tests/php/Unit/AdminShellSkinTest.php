<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Unit;

use DocsPageRedirect;
use InvalidArgumentException;
use PDO;
use SanctumDocs\Tests\TestCase;

/** P5-1: skins, resolution chain, contrast audit, the admin shell, auth pages, home/folders/trash, Settings, stubs. */
final class AdminShellSkinTest extends TestCase
{
    private const SKINS = ['hey', 'ledger', 'brutalist', 'obsidian'];

    /** VISUAL-SPEC §13.1–13.3, verbatim (hey, ledger, brutalist, obsidian). */
    private const SPEC_TOKENS = [
        'doc-bg-app' => ['#e9edf3', '#faf6ef', '#d8d8d6', '#0a0b0f'],
        'doc-bg-surface' => ['#ffffff', '#fffdf8', '#ececea', '#14161c'],
        'doc-bg-soft' => ['#ffffff', '#f5f0e6', '#cfcfcf', '#101218'],
        'doc-bg-elevated' => ['#ffffff', '#fffdf8', '#f2f2f0', '#1a1d24'],
        'doc-bg-input' => ['#ffffff', '#ffffff', '#ffffff', '#0d1117'],
        'doc-border-subtle' => ['#000000', 'rgba(26,24,20,.14)', '#000000', 'rgba(242,235,227,.10)'],
        'doc-border-strong' => ['#000000', 'rgba(26,24,20,.28)', '#000000', 'rgba(242,235,227,.20)'],
        'doc-text-primary' => ['#000000', '#1a1814', '#000000', '#f2ebe3'],
        'doc-text-secondary' => ['#111111', '#3d3830', '#111111', '#cfc5b8'],
        'doc-text-muted' => ['#444444', '#6b6458', '#333333', '#8f877c'],
        'doc-accent' => ['#0047ff', '#1a1814', '#000000', '#e8a838'],
        'doc-accent-soft' => ['#e8f0ff', '#efe9dc', '#c8c8c6', 'rgba(232,168,56,.12)'],
        'doc-accent-hover' => ['#0036cc', '#000000', '#000000', '#f0b84a'],
        'doc-on-accent' => ['#ffffff', '#fffdf8', '#ffffff', '#0a0b0f'],
        'doc-shadow-sm' => ['2px 2px 0 rgba(0,0,0,.12)', '0 1px 2px rgba(26,24,20,.08), 0 5px 14px rgba(26,24,20,.05)', 'none', '0 1px 2px rgba(0,0,0,.55), 0 7px 18px rgba(0,0,0,.28)'],
        'doc-shadow-md' => ['3px 3px 0 rgba(0,0,0,.14)', '0 2px 4px rgba(26,24,20,.1), 0 8px 20px rgba(26,24,20,.06)', 'none', '0 12px 32px rgba(0,0,0,.55)'],
        'doc-radius' => ['12px', '0', '0', '10px'],
        'doc-radius-sm' => ['8px', '0', '0', '8px'],
        'doc-control-border' => ['#000000', '#8a8173', '#000000', '#7a7268'],
        'doc-focus-ring' => ['0 0 0 3px #e8f0ff, 0 0 0 5px #0047ff', '0 0 0 2px #1a1814', 'none', '0 0 0 2px #e8a838'],
        'doc-focus-outline' => ['none', 'none', '3px solid #000000', 'none'],
        'doc-link' => ['#0047ff', '#2b4c7e', '#0033cc', '#8fb3e8'],
        'doc-row-selected-bg' => ['#e8f0ff', '#efe9dc', '#c8c8c6', '#2d281f'],
        'doc-mark-bg' => ['#fff1a8', '#f1e2a6', '#ffe500', '#544224'],
        'doc-code-bg' => ['#f3f5f8', '#f5f0e6', '#dcdcda', '#0d1117'],
        'doc-ok' => ['#0a7a3d', '#2f5d3a', '#006b2e', '#6fcf8e'],
        'doc-warn' => ['#8a5300', '#7a5600', '#8a3d00', '#e0be7a'],
        'doc-danger' => ['#c8102e', '#9b1c1c', '#b00000', '#ff6b6b'],
        'doc-proposal-rail' => ['#0047ff', '#2b4c7e', '#000000', '#e8a838'],
        'doc-diff-add-bg' => ['#e6f4ea', '#e9efe1', '#c9e8d2', '#16291e'],
        'doc-diff-add-fg' => ['#0a5c2e', '#2f5d3a', '#004d21', '#8fe0a8'],
        'doc-diff-del-bg' => ['#fde8ea', '#f5e4e1', '#f2c9c9', '#2e1719'],
        'doc-diff-del-fg' => ['#a10e25', '#8a1a1a', '#8f0000', '#ff9a9a'],
        'doc-diff-hunk-bg' => ['var(--doc-code-bg)', 'var(--doc-code-bg)', 'var(--doc-code-bg)', 'var(--doc-code-bg)'],
        'doc-diff-hunk-fg' => ['var(--doc-text-muted)', 'var(--doc-text-muted)', 'var(--doc-text-muted)', 'var(--doc-text-muted)'],
        'doc-body-font' => ['"IBM Plex Sans", system-ui, sans-serif', '"Crimson Pro", Georgia, serif', '"IBM Plex Mono", ui-monospace, monospace', '"Source Sans 3", system-ui, sans-serif'],
        'doc-body-size' => ['1.0625rem', '1.1875rem', '1rem', '1.0625rem'],
        'doc-body-leading' => ['1.65', '1.6', '1.6', '1.65'],
    ];

    /** VISUAL-SPEC §13.3: identical in every skin. */
    private const DOCS_ONLY_TOKENS = [
        'doc-mono' => '"IBM Plex Mono", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace',
        'doc-source-size' => '.9375rem',
        'doc-source-leading' => '1.6',
        'doc-measure' => '72ch',
        'doc-contents-w' => '200px',
        'doc-rail-w' => '260px',
        'doc-strip-w' => '44px',
        'doc-drawer-w' => '420px',
        'doc-bottom-bar-h' => '56px',
    ];

    /** VISUAL-SPEC §13.4, every ratio as published (hey, ledger, brutalist, obsidian). */
    private const SPEC_CONTRAST = [
        'text-primary / bg-surface' => [21.00, 17.44, 17.75, 15.30],
        'text-primary / bg-app' => [17.87, 16.45, 14.71, 16.64],
        'text-primary / bg-soft' => [21.00, 15.61, 13.48, 15.84],
        'text-primary / bg-elevated' => [21.00, 17.44, 18.73, 14.27],
        'text-primary / bg-input' => [21.00, 17.73, 21.00, 16.01],
        'text-primary / code-bg' => [19.23, 15.61, 15.29, 16.01],
        'text-primary / row-selected-bg' => [18.34, 14.65, 12.53, 12.38],
        'text-primary / mark-bg' => [18.40, 13.65, 16.46, 8.14],
        'text-secondary / bg-surface' => [18.88, 11.43, 15.96, 10.62],
        'text-secondary / bg-soft' => [18.88, 10.23, 12.12, 10.99],
        'text-secondary / code-bg' => [17.29, 10.23, 13.75, 11.11],
        'text-muted / bg-surface' => [9.74, 5.76, 10.68, 5.10],
        'text-muted / bg-app' => [8.29, 5.43, 8.85, 5.55],
        'text-muted / bg-soft' => [9.74, 5.15, 8.11, 5.28],
        'text-muted / bg-elevated' => [9.74, 5.76, 11.27, 4.76],
        'text-muted / code-bg' => [8.92, 5.15, 9.20, 5.34],
        'link / bg-surface' => [6.28, 8.47, 7.57, 8.42],
        'link / bg-elevated' => [6.28, 8.47, 7.99, 7.86],
        'on-accent / accent' => [6.28, 17.44, 21.00, 9.45],
        'ok / bg-surface' => [5.43, 7.52, 5.65, 9.47],
        'warn / bg-surface' => [6.33, 6.54, 6.46, 10.17],
        'warn / bg-soft' => [6.33, 5.85, 4.90, 10.53],
        'danger / bg-surface' => [5.88, 8.02, 6.24, 6.52],
        'on-accent / danger' => [5.88, 8.02, 7.38, 7.09],
        'diff-add-fg / diff-add-bg' => [7.16, 6.51, 7.66, 9.78],
        'diff-del-fg / diff-del-bg' => [6.87, 7.61, 6.45, 8.25],
        'control-border / bg-surface' => [21.00, 3.78, 17.75, 3.82],
        'control-border / bg-input' => [21.00, 3.84, 21.00, 4.00],
        'control-border / bg-soft' => [21.00, 3.38, 13.48, 3.95],
        'control-border / bg-elevated' => [21.00, 3.78, 18.73, 3.56],
        'focus-ring / bg-surface' => [6.28, 17.44, 17.75, 8.69],
        'accent / bg-surface' => [6.28, 17.44, 17.75, 8.69],
        'accent / bg-elevated' => [6.28, 17.44, 18.73, 8.10],
        'proposal-rail / bg-surface' => [6.28, 8.47, 17.75, 8.69],
        'diff-add-fg / bg-surface' => [8.13, 7.52, 8.52, 11.54],
        'diff-del-fg / bg-surface' => [8.06, 9.21, 8.19, 8.90],
    ];

    private const SPEC_SHARE_CONTRAST = [
        '--share-text / --share-surface' => 18.47, '--share-text / --share-bg' => 17.23, '--share-text / --share-code-bg' => 16.78,
        '--share-muted / --share-surface' => 6.00, '--share-muted / --share-bg' => 5.59, '--share-muted / --share-code-bg' => 5.45,
        '--share-accent / --share-surface' => 6.28, '--share-accent / --share-bg' => 5.86,
    ];

    private PDO $db;
    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/layout.php';
        require_once __DIR__ . '/../../../public/includes/outbox.php';
        require_once __DIR__ . '/../../../public/includes/comments.php';
        require_once __DIR__ . '/../../../public/includes/proposals.php';
        $GLOBALS['__docs_test_mode'] = true;
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1'];
        $_GET = $_POST = [];
        unset($GLOBALS['__docs_layout'], $GLOBALS['__docs_page_status'], $GLOBALS['__docs_companion_enabled'], $GLOBALS['__docs_companion_name'], $GLOBALS['__docs_http_sender']);
        $this->db = $this->memDb();
        $GLOBALS['__docs_db'] = $this->db;
        $this->publicDir = (string)realpath(__DIR__ . '/../../../public');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__docs_test_mode'], $GLOBALS['__docs_layout'], $GLOBALS['__docs_page_status'], $GLOBALS['__docs_companion_enabled'],
            $GLOBALS['__docs_companion_name'], $GLOBALS['__docs_http_sender']);
        $_SESSION = [];
        $_SERVER = [];
        $_GET = $_POST = [];
        parent::tearDown();
    }

    // ------------------------------------------------------------ helpers

    private function user(string $name = 'alice', array $extra = []): array
    {
        return docsCreateUser(array_merge(['username' => $name, 'email' => "$name@example.com", 'password' => 'password-123'], $extra), $this->db);
    }

    private function admin(string $name = 'root', array $extra = []): array
    {
        return $this->user($name, ['role' => 'admin'] + $extra);
    }

    private function agent(string $name = 'scout'): array
    {
        return docsCreateUser(['username' => $name, 'email' => "$name@example.com", 'account_type' => 'agent', 'display_name' => ucfirst($name)], $this->db);
    }

    private function render(callable $fn): string
    {
        ob_start();
        try {
            $fn();
        } finally {
            $out = (string)ob_get_clean();
        }
        return $out;
    }

    /** @return array{0:string,1:?DocsPageRedirect} */
    private function page(string $file, string $method = 'GET', array $get = [], array $post = []): array
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = '/' . $file . ($get ? '?' . http_build_query($get) : '');
        $_GET = $get;
        $_POST = $post;
        unset($GLOBALS['__docs_layout'], $GLOBALS['__docs_page_status']);
        $redirect = null;
        ob_start();
        try {
            include $this->publicDir . '/' . $file;
        } catch (DocsPageRedirect $r) {
            $redirect = $r;
        } finally {
            $out = (string)ob_get_clean();
        }
        return [$out, $redirect];
    }

    /** POST with a valid CSRF token. */
    private function post(string $file, array $post, array $get = []): array
    {
        return $this->page($file, 'POST', $get, $post + ['csrf_token' => docsCsrfToken()]);
    }

    private function signIn(array $user): void
    {
        $_SESSION['docs_user_id'] = $user['id'];
        unset($_SESSION['docs_flash']);
    }

    private function contextFrom(string $html): array
    {
        $this->assertSame(1, preg_match("/<main id=\"doc-main\"[^>]*data-companion-context='([^']*)'/", $html, $m));
        $ctx = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        $this->assertIsArray($ctx);
        return $ctx;
    }

    private function flashes(): array
    {
        return array_column(is_array($_SESSION['docs_flash'] ?? null) ? $_SESSION['docs_flash'] : [], 'message', null);
    }

    private function doc(int $userId, string $title, ?int $folderId = null, string $body = 'Body'): array
    {
        return docsCreateDocument(['title' => $title, 'body_md' => $body] + ($folderId !== null ? ['folder_id' => $folderId] : []), $userId, $this->db);
    }

    // ------------------------------------------------------------ catalog & resolver (§2.1)

    public function testCatalogHasExactlyTheFourSanctumSkinsWithSelfHostedFonts(): void
    {
        $cat = docsSkinCatalog();
        $this->assertSame(self::SKINS, array_keys($cat));
        $this->assertSame(self::SKINS, docsSkinSlugs());
        $this->assertSame(['HEY Bold', 'Ledger & Ink', 'Brutalist Signal', 'Obsidian Focus'], array_column($cat, 'label'));
        $this->assertSame(['light', 'light', 'light', 'dark'], array_column($cat, 'theme'));
        foreach ($cat as $slug => $meta) {
            $this->assertSame($slug, $meta['slug']);
            $this->assertStringStartsWith('/assets/fonts/' . $slug . '.css', $meta['fonts_href'], 'fonts are self-hosted, never a CDN');
            $css = (string)file_get_contents($this->publicDir . '/assets/fonts/' . $slug . '.css');
            $this->assertStringContainsString('font-family: "IBM Plex Mono"', $css, 'every skin carries --doc-mono');
            $this->assertDoesNotMatchRegularExpression('#https?://#', $css);
            preg_match_all('#url\("(/assets/fonts/[^"]+)"\)#', $css, $m);
            $this->assertNotEmpty($m[1]);
            foreach ($m[1] as $url) {
                $this->assertFileExists($this->publicDir . $url);
            }
        }
        $this->assertFileExists($this->publicDir . '/assets/fonts/licenses/ibm-plex-mono-OFL.txt');
        $this->assertFileExists($this->publicDir . '/assets/vendor/bootstrap/5.3.3/bootstrap.bundle.min.js');
    }

    public function testNormalizeMetaLabelAndTheme(): void
    {
        $this->assertSame('ledger', docsSkinNormalizeSlug('  LEDGER '));
        $this->assertNull(docsSkinNormalizeSlug('neon'));
        $this->assertNull(docsSkinNormalizeSlug(''));
        $this->assertNull(docsSkinNormalizeSlug(['hey']));
        $this->assertSame('hey', docsSkinMeta('nope')['slug']);
        $this->assertSame('Obsidian Focus', docsSkinLabel('obsidian'));
        $this->assertSame('dark', docsSkinBootstrapTheme('obsidian'));
        foreach (['hey', 'ledger', 'brutalist', 'bogus'] as $s) {
            $this->assertSame('light', docsSkinBootstrapTheme($s));
        }
        $this->assertSame('/assets/skins/brutalist.css?v=1', docsSkinStylesheetHref('brutalist'));
        $this->assertStringEndsWith('/assets/skins/obsidian.css', docsSkinCssPath('obsidian'));
    }

    public function testResolutionChainAndPreviewIsAdminOnly(): void
    {
        $member = $this->user('mem', ['skin_slug' => 'ledger']);
        $admin = $this->admin('adm', ['skin_slug' => 'brutalist']);
        $agent = docsCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent', 'skin_slug' => 'ledger'], $this->db);
        $plain = $this->user('plain');

        $this->assertSame('obsidian', docsResolveSkin($admin, ['preview_skin' => 'obsidian'], $this->db));
        $this->assertSame('brutalist', docsResolveSkin($admin, ['preview_skin' => 'neon'], $this->db), 'unknown preview falls through');
        $this->assertSame('ledger', docsResolveSkin($member, ['preview_skin' => 'obsidian'], $this->db), 'members cannot preview');
        $this->assertSame('ledger', docsResolveSkin($agent, ['preview_skin' => 'obsidian'], $this->db), 'agents cannot preview');
        $disabled = $admin + [];
        $disabled['status'] = 'disabled';
        $this->assertSame('brutalist', docsResolveSkin($disabled, ['preview_skin' => 'obsidian'], $this->db));

        $this->assertSame('hey', docsResolveSkin($plain, [], $this->db), 'nothing set -> hey');
        docsSetSetting('default_skin_slug', 'ledger', $this->db);
        $this->assertSame('ledger', docsResolveSkin($plain, [], $this->db), 'site default');
        docsSetSetting('default_skin_slug', 'neon', $this->db);
        $this->assertSame('hey', docsResolveSkin($plain, [], $this->db), 'unknown default falls through to hey');
        $this->assertSame('hey', docsResolveSkin(null, [], $this->db));
        $weird = $plain;
        $weird['skin_slug'] = 'neon';
        docsSetSetting('default_skin_slug', 'obsidian', $this->db);
        $this->assertSame('obsidian', docsResolveSkin($weird, [], $this->db), 'unknown user skin falls through');

        $_GET = ['preview_skin' => 'ledger'];
        $this->assertSame('ledger', docsResolveSkin($admin, null, $this->db), 'reads $_GET by default');
        $this->assertSame('brutalist', docsResolveSkin($admin, [], $this->db), 'preview is never persisted');
        $this->assertSame('brutalist', docsGetUserById($admin['id'], $this->db)['skin_slug']);
    }

    public function testDefaultAndUserSkinPersistence(): void
    {
        $u = $this->user();
        $this->assertSame('obsidian', docsSetDefaultSkin(' Obsidian ', $this->db));
        $this->assertSame('obsidian', docsGetSetting('default_skin_slug', null, $this->db));
        $this->assertSame('ledger', docsSaveUserSkin($u['id'], 'LEDGER', $this->db));
        $this->assertSame('ledger', docsGetUserById($u['id'], $this->db)['skin_slug']);
        $this->assertNull(docsSaveUserSkin($u['id'], '', $this->db));
        $this->assertNull(docsGetUserById($u['id'], $this->db)['skin_slug']);
        foreach ([fn() => docsSetDefaultSkin('neon', $this->db), fn() => docsSaveUserSkin($u['id'], 'neon', $this->db), fn() => docsSaveUserSkin(99999, 'hey', $this->db)] as $bad) {
            try {
                $bad();
                $this->fail('expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $broken = new PDO('sqlite::memory:');
        $this->assertSame('hey', docsGetDefaultSkin($broken), 'unreadable settings fall back to hey');
    }

    // ------------------------------------------------------------ tokens & CSS guardrails (§13)

    public function testEverySkinDeclaresEverySpecTokenVerbatim(): void
    {
        $norm = static fn(string $v): string => strtolower((string)preg_replace('/\s+/', '', $v));
        foreach (self::SKINS as $i => $slug) {
            $tokens = docsSkinTokens($slug);
            foreach (self::SPEC_TOKENS as $name => $values) {
                $this->assertArrayHasKey($name, $tokens, "$slug declares --$name");
                $this->assertSame($norm($values[$i]), $norm($tokens[$name]), "$slug --$name");
            }
            foreach (self::DOCS_ONLY_TOKENS as $name => $value) {
                $this->assertSame($norm($value), $norm($tokens[$name] ?? ''), "$slug --$name");
            }
            $css = (string)file_get_contents(docsSkinCssPath($slug));
            $this->assertStringContainsString('html[data-skin-comp="' . $slug . '"]', $css);
            $this->assertStringNotContainsString('--note-', $css);
            $this->assertDoesNotMatchRegularExpression('#https?://#', $css, 'no font CDN in skins');
        }
        $this->assertSame([], docsSkinTokens('hey', $this->tmpDir), 'missing skin file -> no tokens');
    }

    public function testComponentCssUsesOnlyDocTokensAndHonoursGuardrails(): void
    {
        $css = (string)file_get_contents($this->publicDir . '/assets/css/docs.css');
        $code = (string)preg_replace('#/\*.*?\*/#s', '', $css);
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b/i', $code, 'no hex colours in component CSS');
        $this->assertDoesNotMatchRegularExpression('/\b(rgba?|hsla?)\(/i', $code, 'no rgb()/hsl() colours in component CSS');
        $this->assertDoesNotMatchRegularExpression('/:\s*(white|black|red|blue|gold)\b/i', $code, 'no named colours');
        $this->assertStringNotContainsString('--note-', $code);
        preg_match_all('/var\(--([a-z0-9-]+)/', $code, $m);
        $declaredHere = array_keys(docsParseCssTokens($code, 'doc'));
        $hey = array_keys(docsSkinTokens('hey'));
        foreach (array_unique($m[1]) as $var) {
            $this->assertMatchesRegularExpression('/^(doc|share|bs)-/', $var, "--$var is a --doc-* token (or a share/bootstrap bridge)");
            if (str_starts_with($var, 'doc-') && $var !== 'doc-tree-depth') {
                $this->assertTrue(in_array($var, $hey, true) || in_array($var, $declaredHere, true), "--$var is declared");
            }
        }
        // §2.2 / §12: the bubble hides under overlays and in Edit; §13.5 reduced motion.
        $this->assertStringContainsString('body[data-doc-overlay="open"] .doc-companion-bubble', $code);
        $this->assertStringContainsString('body[data-doc-mode="edit"] .doc-companion-bubble', $code);
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $code);
        $this->assertStringContainsString('width: min(640px, calc(100vw - 32px))', $code);
        // No companion name in CSS (§12) and no pulsing/bouncing.
        $this->assertStringNotContainsString(DOCS_COMPANION_NAME, $css);
        $this->assertDoesNotMatchRegularExpression('/@keyframes/', $css);
        // Brutalist display type is scoped to .page-header__title.
        $brutal = (string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents(docsSkinCssPath('brutalist')));
        preg_match_all('/([^{}]+)\{[^}]*text-transform:\s*uppercase/', $brutal, $up);
        $this->assertSame(['html[data-skin-comp="brutalist"] .page-header__title'], array_map('trim', $up[1]));
    }

    // ------------------------------------------------------------ contrast (§13.4)

    public function testContrastAuditReproducesEverySpecRow(): void
    {
        $audit = docsContrastAudit();
        $this->assertSame([...self::SKINS, 'share'], array_keys($audit));
        foreach (self::SKINS as $i => $slug) {
            $rows = array_column($audit[$slug], null, 'pair');
            $this->assertCount(count(self::SPEC_CONTRAST), $rows, "$slug row count");
            foreach (self::SPEC_CONTRAST as $pair => $ratios) {
                $this->assertArrayHasKey($pair, $rows, "$slug $pair");
                $this->assertEqualsWithDelta($ratios[$i], $rows[$pair]['ratio'], 0.011, "$slug $pair");
                $this->assertTrue($rows[$pair]['ok'], "$slug $pair passes");
            }
        }
        $share = array_column($audit['share'], 'ratio', 'pair');
        foreach (self::SPEC_SHARE_CONTRAST as $pair => $ratio) {
            $this->assertEqualsWithDelta($ratio, $share[$pair], 0.011, $pair);
        }
        $this->assertSame([], docsContrastAuditFailures());
    }

    public function testContrastAuditFailsBelowTargetAndOnBrokenTokens(): void
    {
        $dir = $this->tmpDir;
        foreach (self::SKINS as $slug) {
            copy(docsSkinCssPath($slug), "$dir/$slug.css");
        }
        // ledger: a lighter control border drops below 3:1; brutalist: missing token; obsidian: unparseable colour.
        file_put_contents("$dir/ledger.css", str_replace('--doc-control-border: #8a8173;', '--doc-control-border: #c8c0b4;', (string)file_get_contents("$dir/ledger.css")));
        file_put_contents("$dir/brutalist.css", str_replace('--doc-link: #0033cc;', '', (string)file_get_contents("$dir/brutalist.css")));
        file_put_contents("$dir/obsidian.css", str_replace('--doc-text-muted: #8f877c;', '--doc-text-muted: tomato;', (string)file_get_contents("$dir/obsidian.css")));
        file_put_contents("$dir/share.css", ":root{--share-accent:#7fa0ff;--share-bg:#f6f7f9;--share-surface:#ffffff;--share-text:#111418;--share-muted:#5b6470;--share-code-bg:#f3f4f6}");
        $fails = docsContrastAuditFailures($dir, "$dir/share.css");
        $bySkin = [];
        foreach ($fails as $f) {
            $bySkin[$f['skin']][] = $f['pair'];
        }
        $this->assertArrayNotHasKey('hey', $bySkin);
        $this->assertContains('control-border / bg-soft', $bySkin['ledger']);
        $this->assertSame(['tokens: missing --doc-link'], $bySkin['brutalist']);
        $this->assertSame(['tokens: Unsupported colour: tomato'], $bySkin['obsidian']);
        $this->assertContains('--share-accent / --share-surface', $bySkin['share']);

        // Focus ring with no colour is reported, too.
        $t = docsSkinTokens('hey');
        $t['doc-focus-ring'] = 'none';
        try {
            docsSkinContrastRows($t);
            $this->fail('expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('focus', $e->getMessage());
        }
        // A missing share.css yields zero ratios (all fail) rather than a crash.
        $this->assertCount(8, array_filter(docsShareContrastRows([]), static fn(array $r): bool => !$r['ok']));
    }

    public function testColourHelpers(): void
    {
        $this->assertSame('#aabbcc', docsNormalizeHex('ABC'));
        $this->assertSame('#0047ff', docsNormalizeHex(' #0047FF '));
        $this->assertNull(docsNormalizeHex('#12'));
        $this->assertEqualsWithDelta(21.0, docsHexContrastRatio('#000', '#fff'), 0.001);
        $this->assertSame('#d7d7d6', docsCompositeOver('rgba(26,24,20,.14)', '#f6f6f6'));
        $this->assertSame('#808080', docsCompositeOver('rgba(0,0,0,.5)', '#ffffff'));
        $this->assertSame('#000000', docsCompositeOver('rgb(0,0,0)', '#ffffff'));
        $this->assertSame('#e8a838', docsFocusRingColor('0 0 0 2px #e8a838'));
        $this->assertSame('#0047ff', docsFocusRingColor('0 0 0 3px #e8f0ff, 0 0 0 5px #0047ff'));
        $this->assertNull(docsFocusRingColor('none'));
        foreach ([fn() => docsHexContrastRatio('nope', '#fff'), fn() => docsCompositeOver('rgba(0,0,0,.5)', 'nope'), fn() => docsCompositeOver('red', '#fff')] as $bad) {
            try {
                $bad();
                $this->fail('expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testShareAccentValidationMatchesTheSharePageGuard(): void
    {
        $this->assertSame('#0047ff', docsValidateShareAccent('#0047FF'));
        $this->assertSame('#003399', docsValidateShareAccent('039'));
        foreach (['blue', '#12', ''] as $bad) {
            try {
                docsValidateShareAccent($bad);
                $this->fail("$bad should be rejected");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('hex colour', $e->getMessage());
            }
        }
        try {
            docsValidateShareAccent('#7fa0ff');
            $this->fail('low contrast should be rejected');
        } catch (InvalidArgumentException $e) {
            $this->assertMatchesRegularExpression('/#7fa0ff has 2\.\d\d:1 contrast against white; at least 4\.5:1 is required\./', $e->getMessage());
        }
        $this->assertSame('#123456', docsSetShareAccent('#123456', $this->db));
        $this->assertSame('#123456', docsShareAccent($this->db), '/share.php reads the saved accent');
        // Both guards agree on every sample.
        foreach (['#0047ff', '#767676', '#777777', '#7fa0ff', '#000000', '#ffffff'] as $hex) {
            $ok = true;
            try {
                docsValidateShareAccent($hex);
            } catch (InvalidArgumentException) {
                $ok = false;
            }
            $this->assertSame(docsNormalizeShareAccent($hex) !== null, $ok, $hex);
        }
    }

    public function testContrastCheckCli(): void
    {
        $script = __DIR__ . '/../../../tools/contrast-check.php';
        [$code, $out] = $this->runPhp($script);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('152 rows, 0 below target', $out);
        $this->assertStringContainsString('Lowest text 4.76:1 (obsidian: text-muted / bg-elevated); lowest UI 3.38:1 (ledger: control-border / bg-soft)', $out);
        $this->assertStringEndsWith("PASS\n", $out);

        foreach (self::SKINS as $slug) {
            copy(docsSkinCssPath($slug), $this->tmpDir . "/$slug.css");
        }
        file_put_contents($this->tmpDir . '/hey.css', str_replace('--doc-text-muted: #444444;', '--doc-text-muted: #aaaaaa;', (string)file_get_contents($this->tmpDir . '/hey.css')));
        [$code, $out] = $this->runPhp($script, ['--skins-dir=' . $this->tmpDir, '--quiet']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('FAIL text-muted / bg-surface', $out);
        $this->assertStringContainsString('[hey]', $out);
        $this->assertStringEndsWith("FAIL\n", $out);

        [$code] = $this->runPhp($script, ['--skins-dir=' . $this->tmpDir . '/nope']);
        $this->assertSame(2, $code);
        [$code] = $this->runPhp($script, ['--share-css=' . $this->tmpDir . '/nope.css']);
        $this->assertSame(2, $code);
        [$code, $out] = $this->runPhp($script, ['--help']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Usage:', $out);
    }

    // ------------------------------------------------------------ shell helpers (§2)

    public function testCompanionContextHasExactlyTheSpecKeys(): void
    {
        $keys = ['page', 'doc_id', 'doc_version', 'folder_path', 'mode', 'focused_proposal_id'];
        $empty = docsCompanionContext([]);
        $this->assertSame($keys, array_keys($empty));
        $this->assertSame(array_fill_keys($keys, null), $empty);
        $full = docsCompanionContext(['page' => 'doc', 'doc_id' => '42', 'doc_version' => 16, 'folder_path' => '/handbook/ops', 'mode' => 'view', 'focused_proposal_id' => 3, 'body_md' => 'secret', 'extra' => 1]);
        $this->assertSame(['page' => 'doc', 'doc_id' => 42, 'doc_version' => 16, 'folder_path' => '/handbook/ops', 'mode' => 'view', 'focused_proposal_id' => 3], $full);
        $bad = docsCompanionContext(['page' => 'notes', 'doc_id' => -1, 'doc_version' => '1.5', 'folder_path' => 'relative', 'mode' => 'edit', 'focused_proposal_id' => '0']);
        $this->assertSame(array_fill_keys($keys, null), $bad);
        $attr = docsCompanionContextAttr(['page' => 'docs', 'folder_path' => "/o'neil"]);
        $this->assertStringNotContainsString("'", $attr);
        $this->assertSame('/o\'neil', json_decode(html_entity_decode($attr, ENT_QUOTES), true)['folder_path']);
    }

    public function testNavItemsBadgeAndHelpers(): void
    {
        $this->assertSame(['docs', 'proposals', 'agents', 'settings'], array_column(docsNavItems(), 'key'));
        $this->assertSame(['Docs', 'Proposals', 'Agents', 'Settings'], array_column(docsNavItems(), 'label'));
        foreach (['docs' => 'docs', 'doc' => 'docs', 'history' => 'docs', 'proposals' => 'proposals', 'agents' => 'agents', 'settings' => 'settings', 'companion' => null, 'login' => null] as $page => $key) {
            $this->assertSame($key, docsNavKeyForPage($page), $page);
        }
        $this->assertStringContainsString(' hidden>', docsProposalsBadge(0));
        $this->assertStringNotContainsString('>0<', docsProposalsBadge(0));
        $this->assertStringContainsString('>3</span>', docsProposalsBadge(3));
        $this->assertSame(['appearance', 'share', 'webhooks'], array_column(docsSettingsTabs(), 'key'));
        $this->assertSame(['Appearance', 'Share Links', 'Webhooks'], array_column(docsSettingsTabs(), 'label'));

        $this->assertSame('/admin/x.php?a=1', docsSafeNextPath('/admin/x.php?a=1'));
        foreach (['//evil.example', 'https://evil.example', "/a\nb", '/a\\b', '', null, ['x']] as $bad) {
            $this->assertSame('/admin/index.php', docsSafeNextPath($bad));
        }
        $now = strtotime('2026-03-10T12:00:00Z');
        $this->assertSame('just now', docsRelativeTime('2026-03-10T11:59:30Z', $now));
        $this->assertSame('12 min ago', docsRelativeTime('2026-03-10T11:48:00Z', $now));
        $this->assertSame('3 h ago', docsRelativeTime('2026-03-10T09:00:00Z', $now));
        $this->assertSame('4 d ago', docsRelativeTime('2026-03-06T12:00:00Z', $now));
        $this->assertSame('Jan 2, 2026', docsRelativeTime('2026-01-02T12:00:00Z', $now));
        $this->assertSame('—', docsRelativeTime(null));
        $this->assertSame('garbage', docsRelativeTime('garbage'));
        $this->assertSame('—', docsShortDate(''));
        $this->assertSame('—', docsTimeTag(null));
        $this->assertStringContainsString('datetime="2026-01-02T12:00:00Z"', docsTimeTag('2026-01-02T12:00:00Z'));

        $this->assertSame(0, docsPendingProposalCount($this->db));
        $this->assertSame(0, docsPendingProposalCount(new PDO('sqlite::memory:')), 'missing table -> 0');
    }

    public function testCompanionNameComesOnlyFromConfig(): void
    {
        $this->assertFalse(docsCompanionEnabled(), 'DOCS_COMPANION_ENABLED defaults to false');
        $this->assertSame(DOCS_COMPANION_NAME, docsCompanionName());
        $this->assertSame('Zephyr', docsCompanionName('Ask Zephyr'));
        $this->assertSame('Ask Zephyr', docsCompanionLabel(' Zephyr '));
        $this->assertSame('', docsRenderCompanionBubble());
        $GLOBALS['__docs_companion_enabled'] = true;
        $GLOBALS['__docs_companion_name'] = 'Zephyr';
        $bubble = docsRenderCompanionBubble();
        $this->assertStringContainsString('class="doc-companion-bubble"', $bubble);
        $this->assertStringContainsString('aria-label="Ask Zephyr"', $bubble);
        $this->assertStringContainsString('data-attention="0"', $bubble);
        // No source file hard-codes the default name in markup or CSS.
        foreach (['includes/layout.php', 'admin/index.php', 'admin/settings.php', 'admin/companion.php', 'assets/css/docs.css'] as $f) {
            $src = (string)file_get_contents($this->publicDir . '/' . $f);
            $this->assertDoesNotMatchRegularExpression('/>\s*' . preg_quote(DOCS_COMPANION_NAME, '/') . '\b|Ask ' . preg_quote(DOCS_COMPANION_NAME, '/') . '/', $src, $f);
        }
    }

    // ------------------------------------------------------------ header / chrome (§2)

    public function testHeaderAttributesNavAndChrome(): void
    {
        $u = $this->admin('mark', ['skin_slug' => 'obsidian', 'display_name' => 'Mark']);
        $this->signIn($u);
        $html = $this->render(function () use ($u): void {
            docsRenderHeader('Docs', 'docs', $u, ['db' => $this->db, 'context' => ['folder_path' => '/a']]);
            docsRenderFooter();
        });
        $this->assertMatchesRegularExpression('/<html lang="en" data-bs-theme="dark" data-skin-comp="obsidian">/', $html);
        $this->assertStringContainsString('<body class="doc-app" data-doc-overlay="closed" data-doc-mode="none"', $html);
        $this->assertSame(['page' => 'docs', 'doc_id' => null, 'doc_version' => null, 'folder_path' => '/a', 'mode' => null, 'focused_proposal_id' => null], $this->contextFrom($html));
        $this->assertStringContainsString('/assets/fonts/obsidian.css', $html);
        $this->assertStringContainsString('/assets/skins/obsidian.css?v=1', $html);
        $this->assertStringContainsString('/assets/vendor/bootstrap/5.3.3/bootstrap.min.css', $html);
        $this->assertStringContainsString('/assets/vendor/bootstrap/5.3.3/bootstrap.bundle.min.js', $html);
        $this->assertDoesNotMatchRegularExpression('#(src|href)="https?://#', $html, 'no CDN assets');
        foreach (['hey', 'ledger', 'brutalist'] as $other) {
            $this->assertStringNotContainsString("/assets/fonts/$other.css", $html, 'fonts load only for the active skin');
        }

        // Top nav: exactly Docs | Proposals | Agents + Settings, Search ⌘K button, no forbidden items.
        $this->assertSame(1, preg_match('#<div class="doc-navbar__nav">(.*?)</nav>#s', $html, $nav));
        preg_match_all('/data-nav="([a-z]+)"/', $nav[1], $keys);
        $this->assertSame(['docs', 'proposals', 'agents', 'settings'], $keys[1]);
        $this->assertStringContainsString('aria-current="page" data-nav="docs">Docs', $nav[1]);
        foreach (['Comments', 'History', 'Trash', 'Recent', 'Shared'] as $forbidden) {
            $this->assertStringNotContainsString('>' . $forbidden, $nav[1]);
        }
        $this->assertStringContainsString('id="doc-search-btn" data-bs-toggle="modal" data-bs-target="#cmdk-modal"', $html);
        $this->assertStringContainsString('Search <kbd class="doc-kbd">⌘K</kbd>', $html);
        $this->assertStringContainsString('id="cmdk-modal"', $html);
        $this->assertStringContainsString('id="cmdk-input"', $html);
        $this->assertStringContainsString('data-proposals-badge hidden>', $html, 'badge hidden at 0');

        // Mobile: bottom bar with exactly back/search/new/menu, Menu sheet has the skin name + Sign out.
        preg_match_all('/<(?:a|button)(?: type="button")? data-bb="([a-z]+)"/', $html, $bb);
        $this->assertSame(['back', 'search', 'new', 'menu'], $bb[1]);
        $this->assertStringContainsString('<nav id="doc-bottom-bar"', $html);
        $this->assertSame(1, preg_match('#id="doc-menu-sheet".*?</div>\s*</div>#s', $html, $sheet));
        $this->assertStringContainsString('Obsidian Focus', $sheet[0]);
        $this->assertStringContainsString('Sign out', $sheet[0]);
        $this->assertStringContainsString('data-menu-nav="folders"', $sheet[0]);

        // Companion off by default: no bubble, no name.
        $this->assertStringNotContainsString('doc-companion-bubble', $html);
        $this->assertStringNotContainsString('Ask ' . DOCS_COMPANION_NAME, $html);
        // Shell JS: open-count overlay over Bootstrap events, ⌘K, 60s badge poll.
        $this->assertStringContainsString("['show.bs.offcanvas', 'show.bs.modal']", $html);
        $this->assertStringContainsString("['hidden.bs.offcanvas', 'hidden.bs.modal']", $html);
        $this->assertStringContainsString('openCount++', $html);
        $this->assertStringContainsString('setInterval(poll, 60000)', $html);
    }

    public function testHeaderVariantsBadgeEditModeCompanionAndToasts(): void
    {
        $u = $this->user('mem', ['skin_slug' => 'ledger']);
        $this->signIn($u);
        $GLOBALS['__docs_companion_enabled'] = true;
        $GLOBALS['__docs_companion_name'] = 'Zephyr';
        docsFlash('success', 'Saved.', ['action' => '/admin/index.php', 'fields' => ['action' => 'restore_document', 'document_id' => 7]]);
        docsFlash('danger', 'Broken <thing>.');
        $html = $this->render(function () use ($u): void {
            docsRenderHeader('Edit', 'doc', $u, ['db' => $this->db, 'doc_mode' => 'edit', 'pending' => 4, 'query' => ['preview_skin' => 'obsidian'],
                'back_href' => '/admin/index.php?folder=2', 'new_href' => '/admin/doc.php?new=1&folder=2']);
            docsRenderFooter(['scripts' => ['/assets/js/x.js']]);
        });
        $this->assertStringContainsString('data-skin-comp="ledger"', $html, 'member preview ignored');
        $this->assertStringContainsString('data-doc-mode="edit"', $html);
        $this->assertStringContainsString('aria-label="4 pending">4</span>', $html);
        $this->assertStringContainsString('data-pending-dot="1" aria-label="Menu, 4 proposals pending"', $html);
        $this->assertStringContainsString('<a data-bb="back" href="/admin/index.php?folder=2">', $html);
        $this->assertStringContainsString('<a data-bb="new" href="/admin/doc.php?new=1&amp;folder=2">', $html);
        $this->assertStringContainsString('aria-label="Ask Zephyr"', $html);
        $this->assertStringContainsString('<div class="alert alert-danger doc-alert" role="alert">Broken &lt;thing&gt;.</div>', $html);
        $this->assertStringContainsString('<span class="doc-toast__msg">Saved.</span>', $html);
        $this->assertStringContainsString('name="document_id" value="7"', $html);
        $this->assertStringContainsString('>Undo</button>', $html);
        $this->assertStringContainsString('<script type="module" src="/assets/js/x.js"></script>', $html);
        $this->assertSame([], docsTakeFlashes(), 'flashes are consumed');

        // Companion page: never a bubble nor bottom bar.
        $html = $this->render(function () use ($u): void {
            docsRenderHeader('Ask Zephyr', 'companion', $u, ['db' => $this->db]);
            docsRenderFooter();
        });
        $this->assertStringNotContainsString('doc-companion-bubble', $html);
        $this->assertStringNotContainsString('id="doc-bottom-bar"', $html);
        $this->assertStringContainsString('<title>Ask Zephyr · Docs</title>', $html);

        // Signed-out shell (login): no nav, no bottom bar, site default skin.
        docsSetSetting('default_skin_slug', 'brutalist', $this->db);
        $html = $this->render(function (): void {
            docsRenderHeader('', 'login', [], ['show_nav' => false]);
            docsRenderFooter(['chrome' => false]);
        });
        $this->assertStringContainsString('data-skin-comp="brutalist"', $html);
        $this->assertStringContainsString('<title>Sanctum Docs</title>', $html);
        $this->assertStringNotContainsString('class="doc-navbar', $html);
        $this->assertStringNotContainsString('id="doc-bottom-bar"', $html);
        $this->assertStringContainsString('class="doc-app doc-app--no-bottom-bar"', $html);
    }

    public function testRailTreeIsNestedSortedAndCarriesNoState(): void
    {
        $u = $this->admin();
        $b = docsCreateFolder(['name' => 'beta'], $this->db);
        $a = docsCreateFolder(['name' => 'Alpha'], $this->db);
        $child = docsCreateFolder(['name' => 'Zed', 'parent_id' => $a['id']], $this->db);
        $child2 = docsCreateFolder(['name' => 'Ant', 'parent_id' => $a['id']], $this->db);
        $d2 = $this->doc($u['id'], 'zulu', $a['id']);
        $d1 = $this->doc($u['id'], 'Apple', $a['id']);
        $deep = $this->doc($u['id'], 'Deep', $child['id']);
        $gone = $this->doc($u['id'], 'Gone', $a['id']);
        docsTrashDocument($gone['id'], $this->db);
        docsCreateComment($d1['id'], 'hi', $u['id'], $this->db);

        $tree = docsFolderTree($this->db);
        $this->assertSame([$a['id'], $b['id']], $tree['children'][0], 'folders A–Z, case-insensitive');
        $this->assertSame([$child2['id'], $child['id']], $tree['children'][$a['id']]);
        $this->assertSame(['Apple', 'zulu'], array_column($tree['docs'][$a['id']], 'title'), 'docs A–Z, trashed excluded');
        $this->assertSame([$child['id'], $a['id']], docsFolderAncestry($tree, $child['id']));

        $rail = docsRenderRail($tree, null, $deep['id']);
        $this->assertStringStartsWith('<nav id="doc-rail" aria-label="Folders">', $rail);
        $this->assertStringContainsString('<a class="doc-rail__home" href="/admin/index.php" data-nav="home">', $rail);
        $this->assertStringContainsString('class="doc-tree-doc" href="/admin/doc.php?id=' . $deep['id'] . '" data-doc-id="' . $deep['id'] . '" aria-current="page"', $rail);
        $this->assertMatchesRegularExpression('/data-folder-id="' . $b['id'] . '" aria-expanded="false"/', $rail);
        $this->assertStringNotContainsString('Gone', $rail);
        foreach (['Trash', 'Recent', 'Starred', 'Shared', 'lease', 'comment', 'proposal', 'badge'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $rail, "no $word on the rail");
        }
        // Folders before documents at each level.
        $this->assertLessThan(strpos($rail, '>Apple<'), strpos($rail, '>Ant<'));

        // Folder page current: ancestors open, folder current, home not current.
        $rail = docsRenderRail($tree, $child['id']);
        $this->assertMatchesRegularExpression('/data-folder-id="' . $a['id'] . '" aria-expanded="true"/', $rail);
        $this->assertStringContainsString('data-folder-id="' . $child['id'] . '" aria-expanded="true" aria-current="page"', $rail);
        $this->assertStringContainsString('data-nav="home">', $rail);
        $this->assertStringContainsString('data-nav="home" aria-current="page"', docsRenderRail($tree));
    }

    // ------------------------------------------------------------ auth pages

    public function testUnauthenticatedAdminPagesRedirectToLogin(): void
    {
        foreach (['admin/index.php', 'admin/settings.php', 'admin/proposals.php', 'admin/agents.php', 'admin/doc.php', 'admin/history.php', 'admin/companion.php'] as $file) {
            [, $r] = $this->page($file, 'GET', ['x' => '1']);
            $this->assertNotNull($r, $file);
            $this->assertSame('/admin/login.php?next=' . rawurlencode('/' . $file . '?x=1'), $r->location, $file);
        }
        // An agent id in the session is not a page session.
        $this->signIn($this->agent());
        [, $r] = $this->page('admin/index.php');
        $this->assertStringStartsWith('/admin/login.php?next=', $r->location);
    }

    public function testLoginPageCsrfSuccessFailureAndAgentRefusal(): void
    {
        $u = $this->user('alice');
        $this->agent('scout');
        [$html, $r] = $this->page('admin/login.php', 'GET', ['next' => '/admin/settings.php']);
        $this->assertNull($r);
        $this->assertStringContainsString('<h1 class="h5 mb-3">Sign in</h1>', $html);
        $this->assertStringContainsString('name="csrf_token" value="' . docsCsrfToken() . '"', $html);
        $this->assertStringContainsString('name="next" value="/admin/settings.php"', $html);
        $this->assertStringContainsString('data-skin-comp="hey"', $html);
        $this->assertSame('sanctum_docs_session', DOCS_SESSION_NAME);

        [$html] = $this->page('admin/login.php', 'POST', [], ['csrf_token' => 'bad', 'username' => 'alice', 'password' => 'password-123']);
        $this->assertSame(403, $GLOBALS['__docs_page_status']);
        $this->assertStringContainsString('Your session expired', $html);
        $this->assertArrayNotHasKey('docs_user_id', $_SESSION);

        [$html] = $this->post('admin/login.php', ['username' => '', 'password' => '']);
        $this->assertSame(400, $GLOBALS['__docs_page_status']);
        $this->assertStringContainsString('Enter your username and password.', $html);

        [$html] = $this->post('admin/login.php', ['username' => 'alice', 'password' => 'wrong-pass']);
        $this->assertSame(401, $GLOBALS['__docs_page_status']);
        $this->assertStringContainsString('Invalid username or password.', $html);
        $this->assertStringContainsString('value="alice"', $html);

        // Agents cannot use the HTML login, whatever their password.
        $this->db->prepare('UPDATE users SET password_hash = :h WHERE username = :u')->execute([':h' => password_hash('agent-pass-123', PASSWORD_DEFAULT), ':u' => 'scout']);
        [$html] = $this->post('admin/login.php', ['username' => 'scout', 'password' => 'agent-pass-123']);
        $this->assertSame(401, $GLOBALS['__docs_page_status']);
        $this->assertArrayNotHasKey('docs_user_id', $_SESSION);

        [, $r] = $this->post('admin/login.php', ['username' => 'alice', 'password' => 'password-123', 'next' => '//evil.example/']);
        $this->assertSame('/admin/index.php', $r->location);
        $this->assertSame(303, $r->status);
        $this->assertSame($u['id'], $_SESSION['docs_user_id']);
        $actions = $this->db->query("SELECT action FROM audit_logs WHERE action LIKE 'auth.%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['auth.login_failed', 'auth.login_failed', 'auth.login'], $actions);

        // Already signed in -> straight to next.
        [, $r] = $this->page('admin/login.php', 'GET', ['next' => '/admin/agents.php']);
        $this->assertSame('/admin/agents.php', $r->location);

        // A stale agent session on the login page is dropped.
        $_SESSION['docs_user_id'] = (int)$this->db->query("SELECT id FROM users WHERE username = 'scout'")->fetchColumn();
        [$html, $r] = $this->page('admin/login.php');
        $this->assertNull($r);
        $this->assertArrayNotHasKey('docs_user_id', $_SESSION);
    }

    public function testMustChangePasswordForcesTheChangeStep(): void
    {
        $u = $this->user('newbie', ['must_change_password' => true]);
        [, $r] = $this->post('admin/login.php', ['username' => 'newbie', 'password' => 'password-123', 'next' => '/admin/settings.php']);
        $this->assertSame('/admin/login.php?step=change-password&next=' . rawurlencode('/admin/settings.php'), $r->location);

        [, $r] = $this->page('admin/index.php');
        $this->assertStringStartsWith('/admin/login.php?step=change-password', $r->location, 'shell is blocked until the password changes');

        [$html] = $this->page('admin/login.php', 'GET', ['step' => 'change-password']);
        $this->assertStringContainsString('Choose a new password', $html);
        $this->assertStringContainsString('action="/admin/logout.php"', $html);

        [$html] = $this->post('admin/login.php', ['new_password' => 'new-password-1', 'confirm_password' => 'nope']);
        $this->assertStringContainsString('The new passwords do not match.', $html);
        [$html] = $this->post('admin/login.php', ['new_password' => 'password-123', 'confirm_password' => 'password-123']);
        $this->assertStringContainsString('different from your current one', $html);
        [$html] = $this->post('admin/login.php', ['new_password' => 'short', 'confirm_password' => 'short']);
        $this->assertStringContainsString('at least 8 characters', $html);
        $this->assertSame(400, $GLOBALS['__docs_page_status']);

        [, $r] = $this->post('admin/login.php', ['new_password' => 'new-password-1', 'confirm_password' => 'new-password-1', 'next' => '/admin/settings.php']);
        $this->assertSame('/admin/settings.php', $r->location);
        $this->assertFalse(docsGetUserById($u['id'], $this->db)['must_change_password']);
        $this->assertNotNull(docsVerifyPassword('newbie', 'new-password-1', $this->db));
        [$html, $r] = $this->page('admin/index.php');
        $this->assertNull($r);
        $this->assertStringContainsString('Password changed.', $html);
    }

    public function testLogoutRequiresPostAndCsrf(): void
    {
        [, $r] = $this->page('admin/logout.php');
        $this->assertSame('/admin/login.php', $r->location, 'signed out -> login');

        $u = $this->user();
        $this->signIn($u);
        [$html, $r] = $this->page('admin/logout.php');
        $this->assertNull($r);
        $this->assertStringContainsString('Sign out?', $html);
        $this->assertSame($u['id'], $_SESSION['docs_user_id'], 'GET never signs out');

        [$html] = $this->page('admin/logout.php', 'POST', [], ['csrf_token' => 'bad']);
        $this->assertSame(403, $GLOBALS['__docs_page_status']);
        $this->assertStringContainsString('Your session expired', $html);
        $this->assertSame($u['id'], $_SESSION['docs_user_id']);

        [, $r] = $this->post('admin/logout.php', []);
        $this->assertSame('/admin/login.php?signed_out=1', $r->location);
        $this->assertSame(303, $r->status);
        $this->assertArrayNotHasKey('docs_user_id', $_SESSION);

        [$html] = $this->page('admin/login.php', 'GET', ['signed_out' => '1']);
        $this->assertStringContainsString('You have been signed out.', $html);
        $this->assertStringContainsString("k.indexOf('doc.draft.') === 0", $html, 'sign-out clears local drafts');
    }

    // ------------------------------------------------------------ Docs home, folder page, trash (§4)

    public function testHomeSectionsRecentFoldersAndTrashOnlyWhenNonEmpty(): void
    {
        $u = $this->admin('mark', ['display_name' => 'Mark']);
        $this->signIn($u);
        [$html] = $this->page('admin/index.php');
        $this->assertStringContainsString('<h1 class="page-header__title">Docs</h1>', $html);
        $unfiled = docsGetUnfiledFolder($this->db);
        $this->assertNotNull($unfiled, 'Unfiled is seeded on first run');
        $this->assertStringContainsString('href="/admin/doc.php?new=1&amp;folder=' . $unfiled['id'] . '" data-new-doc>+ New document</a>', $html);
        $this->assertStringContainsString('data-new-folder>+ Folder</a>', $html);
        $this->assertStringContainsString('<section id="doc-recent"', $html);
        $this->assertStringContainsString('No documents yet.', $html);
        $this->assertStringContainsString('<section id="doc-folder" class="doc-section" data-folder-id=""', $html);
        $this->assertStringNotContainsString('doc-trash', $html, 'no trash section while trash is empty');
        $this->assertStringContainsString('<tr id="doc-new-folder-row" hidden>', $html);
        $this->assertStringContainsString('data-bb="back" role="link" aria-disabled="true"', $html);
        $this->assertSame('docs', $this->contextFrom($html)['page']);
        $this->assertStringContainsString('<nav id="doc-rail"', $html);

        $hb = docsCreateFolder(['name' => 'Handbook'], $this->db);
        docsCreateFolder(['name' => 'Ops', 'parent_id' => $hb['id']], $this->db);
        $ids = [];
        for ($i = 1; $i <= 10; $i++) {
            $ids[] = $this->doc($u['id'], "Doc $i", $hb['id'])['id'];
            $this->db->prepare('UPDATE documents SET updated_at = :t WHERE id = :id')->execute([':t' => sprintf('2026-01-%02dT00:00:00Z', $i), ':id' => end($ids)]);
        }
        docsTrashDocument($ids[0], $this->db);
        docsTrashDocument($ids[9], $this->db);
        [$html] = $this->page('admin/index.php', 'GET', ['new_folder' => '1']);
        $this->assertSame(1, preg_match('#<section id="doc-recent".*?</section>#s', $html, $recent));
        preg_match_all('/data-doc-id="(\d+)"/', $recent[0], $m);
        $this->assertSame(array_map('strval', array_reverse(array_slice($ids, 1, 8))), $m[1], '≤ 8, newest first, trashed excluded');
        $this->assertStringContainsString('<tr class="doc-folder-row" data-folder-id="' . $hb['id'] . '">', $html);
        $this->assertSame(1, preg_match('#<section id="doc-folder".*?</section>#s', $html, $folders));
        $this->assertStringNotContainsString('>Ops<', $folders[0], 'top-level folders only');
        $this->assertStringContainsString('<tr id="doc-new-folder-row">', $html, '?new_folder=1 shows the inline row');
        $this->assertSame(1, preg_match('#<section id="doc-trash".*?</section>#s', $html, $trash));
        $this->assertStringContainsString('Trash (2)', $trash[0]);
        preg_match_all('/<tr class="doc-trash-row" data-doc-id="(\d+)"/', $trash[0], $tm);
        $this->assertCount(2, $tm[1]);
        $this->assertStringContainsString('>Restore</button>', $trash[0]);
        $this->assertStringContainsString('Delete forever', $trash[0]);
        $this->assertStringContainsString('/handbook', $trash[0]);
    }

    public function testFolderPageTableBreadcrumbAndEmptyState(): void
    {
        $u = $this->admin('mark', ['display_name' => 'Mark']);
        $bot = $this->agent('scout');
        $this->signIn($u);
        $hb = docsCreateFolder(['name' => 'Handbook'], $this->db);
        $ops = docsCreateFolder(['name' => 'Ops', 'parent_id' => $hb['id']], $this->db);
        $a = $this->doc($u['id'], 'Alpha', $hb['id']);
        $b = $this->doc($u['id'], 'Beta', $hb['id']);
        docsUpdateDocument($b['id'], ['body_md' => 'agent edit', 'expected_version' => 1], $bot['id'], $this->db);
        $this->db->prepare('UPDATE documents SET updated_at = :t WHERE id = :id')->execute([':t' => '2020-01-01T00:00:00Z', ':id' => $a['id']]);
        docsCreateComment($a['id'], 'one', $u['id'], $this->db);
        docsCreateComment($a['id'], 'two', $u['id'], $this->db);
        $resolved = docsCreateComment($b['id'], 'done', $u['id'], $this->db);
        docsSetCommentResolved($resolved['id'], true, $this->db);

        [$html] = $this->page('admin/index.php', 'GET', ['folder' => (string)$hb['id']]);
        $this->assertStringContainsString('<h1 class="page-header__title">Handbook</h1>', $html);
        $this->assertStringContainsString('<ol class="breadcrumb doc-breadcrumb"><li class="breadcrumb-item"><a href="/admin/index.php">Docs</a></li><li class="breadcrumb-item active" aria-current="page">Handbook</li></ol>', $html);
        $this->assertStringContainsString('<section id="doc-folder" class="doc-section" data-folder-id="' . $hb['id'] . '"', $html);
        $this->assertSame(['page' => 'docs', 'doc_id' => null, 'doc_version' => null, 'folder_path' => '/handbook', 'mode' => null, 'focused_proposal_id' => null], $this->contextFrom($html));
        // Subfolders first, then docs by updated_at desc.
        $posOps = strpos($html, 'class="doc-folder-row" data-folder-id="' . $ops['id'] . '"');
        $posB = strpos($html, 'class="doc-row" data-doc-id="' . $b['id'] . '"');
        $posA = strpos($html, 'class="doc-row" data-doc-id="' . $a['id'] . '"');
        $this->assertTrue($posOps < $posB && $posB < $posA);
        $this->assertStringContainsString('Scout<span class="doc-agent-chip">Agent</span>', $html);
        $this->assertStringContainsString('<span aria-label="2 open comments">2</span>', $html);
        $this->assertSame(1, preg_match('#<tr class="doc-row" data-doc-id="' . $b['id'] . '">.*?</tr>#s', $html, $rowB));
        $this->assertStringContainsString('<td class="doc-col-num"></td>', $rowB[0], 'blank at 0 open comments');
        $this->assertStringContainsString('Rename…', $html);
        $this->assertStringContainsString('id="doc-rename-modal"', $html);
        $this->assertStringContainsString('Only empty folders can be deleted. This one holds 1 subfolder(s) and 2 document(s), Trash included.', $html);
        $this->assertStringContainsString('href="/admin/doc.php?new=1&amp;folder=' . $hb['id'] . '" data-new-doc', $html);
        $this->assertStringContainsString('<a data-bb="back" href="/admin/index.php">', $html);
        $this->assertStringContainsString('data-folder-id="' . $hb['id'] . '" aria-expanded="true" aria-current="page"', $html);

        [$html] = $this->page('admin/index.php', 'GET', ['folder' => (string)$ops['id']]);
        $this->assertStringContainsString('This folder is empty.', $html);
        $this->assertStringContainsString('<a href="/admin/index.php?folder=' . $hb['id'] . '">Handbook</a>', $html);
        $this->assertStringContainsString('data-confirm="Delete the folder “Ops”? This cannot be undone."', $html);
        $this->assertStringNotContainsString('Only empty folders', $html);
        $this->assertStringContainsString('<a data-bb="back" href="/admin/index.php?folder=' . $hb['id'] . '">', $html);

        $unfiled = docsEnsureUnfiledFolder($this->db);
        [$html] = $this->page('admin/index.php', 'GET', ['folder' => (string)$unfiled['id']]);
        $this->assertStringContainsString('The Unfiled folder cannot be deleted.', $html);

        foreach (['999', 'abc', '0'] as $bad) {
            [$html] = $this->page('admin/index.php', 'GET', ['folder' => $bad]);
            $this->assertSame(404, $GLOBALS['__docs_page_status'], $bad);
            $this->assertStringContainsString('That folder does not exist.', $html);
        }
    }

    public function testFolderActionsCreateRenameDelete(): void
    {
        $u = $this->admin();
        $this->signIn($u);
        [, $r] = $this->post('admin/index.php', ['action' => 'create_folder', 'name' => 'Handbook']);
        $this->assertSame('/admin/index.php', $r->location);
        $hb = docsListFolders(null, false, $this->db);
        $hb = array_values(array_filter($hb, static fn(array $f): bool => $f['name'] === 'Handbook'))[0];
        $this->assertContains('Folder “Handbook” created.', $this->flashes());

        [, $r] = $this->post('admin/index.php', ['action' => 'create_folder', 'name' => 'Ops', 'parent_id' => (string)$hb['id'], 'return_folder' => (string)$hb['id']]);
        $this->assertSame('/admin/index.php?folder=' . $hb['id'], $r->location);
        $ops = docsListFolders($hb['id'], false, $this->db)[0];
        $this->assertSame('/handbook/ops', $ops['directory_path']);

        $_SESSION['docs_flash'] = [];
        [, $r] = $this->post('admin/index.php', ['action' => 'create_folder', 'name' => 'Ops', 'parent_id' => (string)$hb['id'], 'return_folder' => (string)$hb['id']]);
        $this->assertSame('/admin/index.php?folder=' . $hb['id'], $r->location);
        $this->assertSame([['type' => 'danger', 'message' => 'A folder with this slug already exists here.', 'undo' => null]], $_SESSION['docs_flash']);

        [, $r] = $this->post('admin/index.php', ['action' => 'rename_folder', 'folder_id' => (string)$ops['id'], 'name' => 'Operations', 'return_folder' => (string)$ops['id']]);
        $this->assertSame('/admin/index.php?folder=' . $ops['id'], $r->location);
        $this->assertSame('Operations', docsGetFolder($ops['id'], $this->db)['name']);

        $_SESSION['docs_flash'] = [];
        [, $r] = $this->post('admin/index.php', ['action' => 'delete_folder', 'folder_id' => (string)$hb['id'], 'return_folder' => (string)$hb['id']]);
        $this->assertSame('/admin/index.php?folder=' . $hb['id'], $r->location);
        $this->assertSame('danger', $_SESSION['docs_flash'][0]['type'], 'non-empty folder is not deleted');
        $this->assertNotNull(docsGetFolder($hb['id'], $this->db));

        [, $r] = $this->post('admin/index.php', ['action' => 'delete_folder', 'folder_id' => (string)$ops['id'], 'return_folder' => (string)$ops['id']]);
        $this->assertSame('/admin/index.php?folder=' . $hb['id'], $r->location, 'back to the parent');
        $this->assertNull(docsGetFolder($ops['id'], $this->db));

        $_SESSION['docs_flash'] = [];
        [, $r] = $this->page('admin/index.php', 'POST', [], ['csrf_token' => 'nope', 'action' => 'create_folder', 'name' => 'X']);
        $this->assertSame('Your session expired. Please try again.', $_SESSION['docs_flash'][0]['message']);
        [, $r] = $this->post('admin/index.php', ['action' => 'explode']);
        $this->assertSame('Unknown action.', end($_SESSION['docs_flash'])['message']);
        $audit = $this->db->query("SELECT action FROM audit_logs WHERE action LIKE 'folder.%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['folder.create', 'folder.create', 'folder.update', 'folder.delete'], $audit);
    }

    public function testRestoreFromTrashUsesTheRestoreHelperWithUndo(): void
    {
        $u = $this->admin();
        $this->signIn($u);
        $hb = docsCreateFolder(['name' => 'Handbook'], $this->db);
        $a = $this->doc($u['id'], 'Plan', $hb['id']);
        docsTrashDocument($a['id'], $this->db);
        $this->doc($u['id'], 'Plan', $hb['id']); // a live doc now owns the slug

        [, $r] = $this->post('admin/index.php', ['action' => 'restore_document', 'document_id' => (string)$a['id']]);
        $this->assertSame('/admin/index.php', $r->location);
        $restored = docsGetDocument($a['id'], false, $this->db);
        $this->assertSame('plan-2', $restored['slug']);
        $flash = end($_SESSION['docs_flash']);
        $this->assertSame('Restored as plan-2.', $flash['message']);
        $this->assertSame(['action' => 'trash_document', 'document_id' => $a['id']], $flash['undo']['fields']);

        [, $r] = $this->post('admin/index.php', ['action' => 'trash_document', 'document_id' => (string)$a['id']]);
        $this->assertSame('/admin/index.php?folder=' . $hb['id'], $r->location);
        $this->assertNotNull(docsGetDocument($a['id'], true, $this->db)['trashed_at']);
        $flash = end($_SESSION['docs_flash']);
        $this->assertSame('Moved “Plan” to Trash.', $flash['message']);
        $this->assertSame('restore_document', $flash['undo']['fields']['action']);

        [, $r] = $this->post('admin/index.php', ['action' => 'restore_document', 'document_id' => (string)$a['id']]);
        $this->assertSame('Restored “Plan”.', end($_SESSION['docs_flash'])['message']);
        [, $r] = $this->post('admin/index.php', ['action' => 'restore_document', 'document_id' => (string)$a['id']]);
        $this->assertSame('Document is not in the trash.', end($_SESSION['docs_flash'])['message']);
        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'document.restore'")->fetchColumn());
    }

    // ------------------------------------------------------------ Settings (§9)

    public function testSettingsTabsAppearanceAndSkinSaves(): void
    {
        $admin = $this->admin('mark');
        $this->signIn($admin);
        [$html] = $this->page('admin/settings.php');
        preg_match_all('#<a class="nav-link[^"]*" href="/admin/settings.php\?tab=([a-z]+)"[^>]*data-tab="[a-z]+">([^<]+)</a>#', $html, $tabs);
        $this->assertSame(['appearance', 'share', 'webhooks'], $tabs[1]);
        $this->assertSame(['Appearance', 'Share Links', 'Webhooks'], $tabs[2]);
        $this->assertStringNotContainsStringIgnoringCase('import', $html);
        $this->assertStringContainsString('class="nav-link active" href="/admin/settings.php?tab=appearance" aria-current="page"', $html);
        preg_match_all('/data-skin-card="([a-z]+)"/', $html, $cards);
        $this->assertSame(self::SKINS, $cards[1]);
        $this->assertStringContainsString('data-skin-preview="obsidian" style="--doc-bg-app:#0a0b0f;', $html);
        $this->assertStringContainsString('class="doc-skin-preview__row"', $html);
        $this->assertStringContainsString('data-op="add"', $html);
        $this->assertStringContainsString('class="doc-mono-sample"', $html);
        $this->assertStringContainsString('Site default skin', $html);
        $this->assertSame('settings', $this->contextFrom($html)['page']);

        [, $r] = $this->post('admin/settings.php', ['action' => 'save_skin', 'skin_slug' => 'ledger']);
        $this->assertSame('/admin/settings.php?tab=appearance', $r->location);
        $this->assertSame('ledger', docsGetUserById($admin['id'], $this->db)['skin_slug']);
        [$html] = $this->page('admin/settings.php');
        $this->assertStringContainsString('data-skin-comp="ledger"', $html);
        $this->assertStringContainsString('Skin set to Ledger &amp; Ink.', $html);
        $this->assertMatchesRegularExpression('/value="ledger" checked/', $html);

        [$html] = $this->page('admin/settings.php', 'GET', ['preview_skin' => 'obsidian', 'tab' => 'bogus']);
        $this->assertStringContainsString('data-skin-comp="obsidian" ', str_replace('data-bs-theme="dark" data-skin-comp="obsidian">', 'data-skin-comp="obsidian" ', $html));
        $this->assertSame('ledger', docsGetUserById($admin['id'], $this->db)['skin_slug'], 'preview not persisted');

        $this->post('admin/settings.php', ['action' => 'save_skin', 'skin_slug' => 'neon']);
        $this->assertSame('Unknown skin.', end($_SESSION['docs_flash'])['message']);
        $this->post('admin/settings.php', ['action' => 'save_skin', 'skin_slug' => '']);
        $this->assertNull(docsGetUserById($admin['id'], $this->db)['skin_slug']);

        $this->post('admin/settings.php', ['action' => 'save_default_skin', 'default_skin_slug' => 'brutalist']);
        $this->assertSame('brutalist', docsGetDefaultSkin($this->db));

        $member = $this->user('mem');
        $this->signIn($member);
        [$html] = $this->page('admin/settings.php');
        $this->assertStringNotContainsString('Site default skin', $html);
        $this->assertStringContainsString('data-skin-comp="brutalist"', $html, 'member without a skin gets the site default');
        $this->post('admin/settings.php', ['action' => 'save_default_skin', 'default_skin_slug' => 'hey']);
        $this->assertSame('Only administrators can change this setting.', end($_SESSION['docs_flash'])['message']);
        $this->assertSame('brutalist', docsGetDefaultSkin($this->db));

        $this->page('admin/settings.php', 'POST', [], ['csrf_token' => 'x', 'action' => 'save_skin', 'skin_slug' => 'hey']);
        $this->assertSame('Your session expired. Please try again.', end($_SESSION['docs_flash'])['message']);
        $this->post('admin/settings.php', ['action' => 'nope']);
        $this->assertSame('Unknown action.', end($_SESSION['docs_flash'])['message']);
    }

    public function testSettingsShareLinksCopyTurnOffAndAccent(): void
    {
        $admin = $this->admin('mark');
        $this->signIn($admin);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'share']);
        $this->assertStringContainsString('No active share links.', $html);
        $this->assertStringContainsString('Current #0047ff · 6.27:1 on white', $html);

        $doc = $this->doc($admin['id'], 'Runbook');
        $share = docsEnableShare($this->db, $admin, $doc['id'], ['expires_in_hours' => 48]);
        $never = $this->doc($admin['id'], 'Forever');
        docsEnableShare($this->db, $admin, $never['id']);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'share']);
        $this->assertStringContainsString('data-share-doc-id="' . $doc['id'] . '"', $html);
        $this->assertStringContainsString('data-copy-link="/share.php?token=' . $share['share_token'] . '">Copy link</button>', $html);
        $this->assertStringContainsString('>Never</td>', $html);
        $this->assertStringContainsString('data-confirm-label="Turn off"', $html);

        [, $r] = $this->post('admin/settings.php', ['action' => 'revoke_share', 'document_id' => (string)$doc['id']]);
        $this->assertSame('/admin/settings.php?tab=share', $r->location);
        $this->assertNull(docsGetDocument($doc['id'], false, $this->db) === null ? 'x' : $this->db->query('SELECT share_token FROM documents WHERE id = ' . $doc['id'])->fetchColumn());
        $this->assertSame('Share link turned off.', end($_SESSION['docs_flash'])['message']);
        $this->post('admin/settings.php', ['action' => 'revoke_share', 'document_id' => (string)$doc['id']]);
        $this->assertSame('That link was already off.', end($_SESSION['docs_flash'])['message']);

        // Accent: rejected below 4.5:1 with an inline error, accepted otherwise.
        [, $r] = $this->post('admin/settings.php', ['action' => 'save_share_accent', 'share_accent' => '#7fa0ff']);
        $this->assertSame('/admin/settings.php?tab=share', $r->location);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'share']);
        $this->assertStringContainsString('id="share_accent_error" role="alert">Accent #7fa0ff has', $html);
        $this->assertStringContainsString('aria-invalid="true"', $html);
        $this->assertStringContainsString('value="#7fa0ff"', $html);
        $this->assertSame('#0047ff', docsShareAccent($this->db));
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'share']);
        $this->assertStringNotContainsString('share_accent_error', $html, 'inline error shows once');

        $this->post('admin/settings.php', ['action' => 'save_share_accent', 'share_accent' => '#003399']);
        $this->assertSame('#003399', docsShareAccent($this->db));
        $this->assertSame('Public page accent saved.', end($_SESSION['docs_flash'])['message']);

        $member = $this->user('mem');
        $this->signIn($member);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'share']);
        $this->assertStringContainsString('Only administrators can change it.', $html);
        $this->post('admin/settings.php', ['action' => 'save_share_accent', 'share_accent' => '#000000']);
        $this->assertSame('#003399', docsShareAccent($this->db));
    }

    public function testSettingsWebhooksCreateSecretOnceToggleTestDelete(): void
    {
        $admin = $this->admin('mark');
        $this->signIn($admin);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertStringContainsString('No webhooks yet.', $html);
        foreach (DOCS_OUTBOX_EVENTS as $ev) {
            $this->assertStringContainsString('value="' . $ev . '"', $html);
        }

        [, $r] = $this->post('admin/settings.php', ['action' => 'create_webhook', 'name' => '', 'url' => 'https://93.184.215.14/hooks', 'events' => ['document.created', 'proposal.submitted']]);
        $this->assertSame('/admin/settings.php?tab=webhooks', $r->location);
        $hook = docsListWebhooks($admin, $this->db)[0];
        $this->assertSame(['document.created', 'proposal.submitted'], $hook['events']);
        $secret = $this->db->query('SELECT secret FROM webhooks WHERE id = ' . $hook['id'])->fetchColumn();
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertStringContainsString('id="webhook-secret"', $html);
        $this->assertStringContainsString((string)$secret, $html);
        $this->assertStringContainsString('data-webhook-id="' . $hook['id'] . '"', $html);
        $this->assertStringContainsString('data-state="none"', $html);
        $this->assertStringContainsString('>Send test</button>', $html);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertStringNotContainsString((string)$secret, $html, 'secret shown only once');

        $this->post('admin/settings.php', ['action' => 'create_webhook', 'url' => 'http://127.0.0.1/x']);
        $this->assertSame('url must not point at a private, loopback or link-local address.', end($_SESSION['docs_flash'])['message']);
        $this->post('admin/settings.php', ['action' => 'create_webhook', 'url' => 'https://93.184.215.14/all']);
        $this->assertSame(['*'], docsListWebhooks($admin, $this->db)[1]['events'], 'no events picked -> all');

        $this->post('admin/settings.php', ['action' => 'toggle_webhook', 'webhook_id' => (string)$hook['id']]);
        $this->assertFalse(docsListWebhooks($admin, $this->db)[0]['is_active']);
        $this->assertSame('Webhook paused.', end($_SESSION['docs_flash'])['message']);
        $this->post('admin/settings.php', ['action' => 'toggle_webhook', 'webhook_id' => (string)$hook['id'], 'is_active' => '1']);
        $this->assertTrue(docsListWebhooks($admin, $this->db)[0]['is_active']);

        $sent = [];
        $GLOBALS['__docs_http_sender'] = static function (string $url, array $headers, string $body) use (&$sent): array {
            $sent[] = [$url, $headers, json_decode($body, true)];
            return ['status' => 204, 'error' => null];
        };
        $this->post('admin/settings.php', ['action' => 'test_webhook', 'webhook_id' => (string)$hook['id']]);
        $this->assertSame('Test delivered (HTTP 204).', end($_SESSION['docs_flash'])['message']);
        $this->assertSame('webhook.test', $sent[0][2]['event']);
        $this->assertContains('X-Docs-Event: webhook.test', $sent[0][1]);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertStringContainsString('data-state="ok"', $html);
        $GLOBALS['__docs_http_sender'] = static fn(): array => ['status' => 500, 'error' => null];
        $this->post('admin/settings.php', ['action' => 'test_webhook', 'webhook_id' => (string)$hook['id']]);
        $this->assertSame('Test failed: HTTP 500.', end($_SESSION['docs_flash'])['message']);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertStringContainsString('data-state="error" title="HTTP 500"', $html);
        $this->assertStringContainsString('Failed · 500', $html);

        $this->post('admin/settings.php', ['action' => 'delete_webhook', 'webhook_id' => (string)$hook['id']]);
        $this->assertCount(1, docsListWebhooks($admin, $this->db));
        $this->post('admin/settings.php', ['action' => 'delete_webhook', 'webhook_id' => (string)$hook['id']]);
        $this->assertSame('Webhook not found.', end($_SESSION['docs_flash'])['message']);

        $member = $this->user('mem');
        $this->signIn($member);
        [$html] = $this->page('admin/settings.php', 'GET', ['tab' => 'webhooks']);
        $this->assertStringContainsString('Only administrators can manage webhooks.', $html);
        $this->post('admin/settings.php', ['action' => 'create_webhook', 'url' => 'https://93.184.215.14/m']);
        $this->assertCount(1, docsListWebhooks($admin, $this->db));
        $this->post('admin/settings.php', ['action' => 'test_webhook', 'webhook_id' => '1']);
        $this->assertSame('danger', end($_SESSION['docs_flash'])['type']);
    }

    // ------------------------------------------------------------ stub pages

    public function testShellPagesRenderInsideTheShell(): void
    {
        $u = $this->admin('mark', ['display_name' => 'Mark']);
        $bot = $this->agent('scout');
        $this->signIn($u);
        [$html] = $this->page('admin/proposals.php');
        $this->assertStringContainsString('<h1 class="page-header__title">Proposals</h1>', $html);
        $this->assertStringContainsString("No proposals waiting. Agents' suggested edits show up here.", $html);
        $this->assertStringContainsString('aria-current="page" data-nav="proposals"', $html);
        $this->assertSame('proposals', $this->contextFrom($html)['page']);

        $doc = $this->doc($u['id'], 'Runbook', null, "# Overview\n\nHello **world**.\n");
        require_once __DIR__ . '/../../../public/includes/proposals.php';
        docsSubmitProposal($bot, ['document_id' => $doc['id'], 'proposal_type' => 'replace', 'base_version' => 1, 'proposed_body_md' => "# Overview\n\nHello there.\n"], $this->db);
        [$html] = $this->page('admin/proposals.php', 'GET', ['doc' => (string)$doc['id']]);
        $this->assertStringContainsString('1 waiting', $html);
        $this->assertStringContainsString('Showing proposals for “Runbook”', $html);
        $this->assertStringContainsString('Replace', $html);
        $this->assertStringContainsString('aria-label="1 pending">1</span>', $html, 'nav badge counts pending proposals');

        [$html] = $this->page('admin/agents.php');
        $this->assertStringContainsString('data-agent-id="' . $bot['id'] . '" data-level="propose"', $html);
        $this->assertStringContainsString('Can comment and propose changes; nothing ships without a human yes.', $html);
        docsSetAgentPolicy($bot['id'], null, 'full_manage', $this->db);
        [$html] = $this->page('admin/agents.php');
        $this->assertStringContainsString('Full control', $html);
        $this->assertStringContainsString('Can create, edit and save directly.', $html);
        $this->db->exec("DELETE FROM users WHERE account_type = 'agent' AND id NOT IN (SELECT created_by_user_id FROM proposals)");

        [$html] = $this->page('admin/doc.php', 'GET', ['id' => (string)$doc['id']]);
        $this->assertStringContainsString('data-doc-mode="view"', $html);
        $this->assertStringContainsString('<article id="doc-view" data-doc-id="' . $doc['id'] . '" data-version="1"', $html);
        $this->assertStringContainsString('<h1 id="doc-title" class="page-header__title doc-wrap">Runbook</h1>', $html);
        $this->assertStringContainsString('<strong>world</strong>', $html, 'rendered by docsRenderMarkdown');
        $this->assertMatchesRegularExpression('#by You · <button type="button" class="doc-version-link" data-drawer-open="history"[^>]*>v1</button>#', $html);
        $this->assertSame(['page' => 'doc', 'doc_id' => $doc['id'], 'doc_version' => 1, 'folder_path' => '/unfiled', 'mode' => 'view', 'focused_proposal_id' => null], $this->contextFrom($html));
        $this->assertStringNotContainsString('Hello **world**', $this->contextFrom($html)['folder_path'] ?? '');
        $this->assertStringNotContainsString('id="doc-body"', $html, 'View has no editor');
        $this->assertStringNotContainsString('id="doc-editor"', $html, 'View has no editor');
        $this->assertStringContainsString('aria-current="page" data-nav="docs"', $html);

        docsUpdateDocument($doc['id'], ['body_md' => 'agent text', 'expected_version' => 1], $bot['id'], $this->db);
        [$html] = $this->page('admin/doc.php', 'GET', ['id' => (string)$doc['id']]);
        $this->assertStringContainsString('by Scout<span class="doc-agent-chip">Agent</span> · <button type="button" class="doc-version-link"', $html);

        docsTrashDocument($doc['id'], $this->db);
        [$html] = $this->page('admin/doc.php', 'GET', ['id' => (string)$doc['id']]);
        $this->assertStringContainsString('id="doc-trash-banner"', $html);
        $this->assertStringContainsString('<span>In Trash</span>', $html);
        $this->assertStringContainsString('value="restore_document"', $html);
        [$html] = $this->page('admin/doc.php', 'GET', ['id' => '999']);
        $this->assertSame(404, $GLOBALS['__docs_page_status']);

        $unfiled = docsEnsureUnfiledFolder($this->db);
        [$html] = $this->page('admin/doc.php', 'GET', ['new' => '1']);
        $this->assertStringContainsString('<form id="doc-editor" class="doc-editor" data-doc-id="" data-version="0"', $html, 'the real editor, not a placeholder');
        $this->assertStringNotContainsString('The editor arrives with the document workspace', $html);
        $this->assertStringNotContainsString('data-editor-pending', $html);
        $this->assertStringContainsString('aria-current="page">New document</li>', $html);
        $this->assertStringContainsString('data-doc-mode="edit"', $html);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM documents')->fetchColumn(), 'no row before the first Save');
        [$html] = $this->page('admin/doc.php', 'GET', ['new' => '1', 'folder' => (string)$unfiled['id']]);
        $this->assertStringContainsString('data-folder-id="' . $unfiled['id'] . '"', $html);
        [$html] = $this->page('admin/doc.php', 'GET', ['new' => '1', 'folder' => '999']);
        $this->assertSame(404, $GLOBALS['__docs_page_status']);

        [$html] = $this->page('admin/history.php', 'GET', ['doc' => (string)$doc['id']]);
        $this->assertStringContainsString('<h1 class="page-header__title">History</h1>', $html);
        $this->assertMatchesRegularExpression('/<tr data-version="2"( class="is-picked")?>/', $html);
        $this->assertStringContainsString('“Created”', $html);
        $this->assertStringContainsString('<span class="doc-current-badge">Current</span>', $html);
        $this->assertSame('history', $this->contextFrom($html)['page']);
        $this->assertStringContainsString('aria-current="page" data-nav="docs"', $html);
        [$html] = $this->page('admin/history.php', 'GET', ['doc' => 'x']);
        $this->assertSame(404, $GLOBALS['__docs_page_status']);

        [$html] = $this->page('admin/companion.php');
        $this->assertSame(404, $GLOBALS['__docs_page_status'], 'companion.php 404s while disabled');
        $GLOBALS['__docs_companion_enabled'] = true;
        $GLOBALS['__docs_companion_name'] = 'Zephyr';
        [$html] = $this->page('admin/companion.php', 'GET', ['ctx' => json_encode(['doc_id' => 5, 'mode' => 'view', 'body_md' => 'nope'])]);
        $this->assertStringContainsString('<title>Ask Zephyr · Docs</title>', $html);
        $this->assertSame(['page' => 'companion', 'doc_id' => 5, 'doc_version' => null, 'folder_path' => null, 'mode' => 'view', 'focused_proposal_id' => null], $this->contextFrom($html));
        $this->assertStringNotContainsString('doc-companion-bubble', $html);
        $this->assertStringNotContainsString('id="doc-bottom-bar"', $html);
        [$html] = $this->page('admin/index.php');
        $this->assertStringContainsString('aria-label="Ask Zephyr"', $html, 'bubble renders when enabled');
    }

    public function testSharePageStaysSkinless(): void
    {
        $u = $this->admin();
        $doc = $this->doc($u['id'], 'Shared', null, "# A\n\nText.\n");
        $tok = docsEnableShare($this->db, $u, $doc['id'])['share_token'];
        $res = docsShareHandleRequest($this->db, ['token' => $tok], 'GET', '10.0.0.1');
        $this->assertSame(200, $res['status']);
        $this->assertStringContainsString('<html lang="en" data-bs-theme="light" style="--share-accent:#0047ff">', $res['body']);
        foreach (['data-skin-comp', '/assets/skins/', '/assets/fonts/', '/assets/css/docs.css', 'doc-companion-bubble', 'doc-navbar', 'doc-bottom-bar'] as $leak) {
            $this->assertStringNotContainsString($leak, $res['body'], $leak);
        }
        docsSetShareAccent('#003399', $this->db);
        $res = docsShareHandleRequest($this->db, ['token' => $tok], 'GET', '10.0.0.2');
        $this->assertStringContainsString('style="--share-accent:#003399"', $res['body'], 'Settings accent reaches the share page');
    }
}
