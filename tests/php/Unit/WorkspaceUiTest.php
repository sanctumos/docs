<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Unit;

use DocsPageRedirect;
use PDO;
use SanctumDocs\Tests\TestCase;

/** P5-2: View/Edit workspace HTML, drawer tabs, helper row, export route, Cmd+K scope. */
final class WorkspaceUiTest extends TestCase
{
    private PDO $db;
    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/layout.php';
        require_once __DIR__ . '/../../../public/includes/workspace.php';
        require_once __DIR__ . '/../../../public/includes/comments.php';
        require_once __DIR__ . '/../../../public/includes/proposals.php';
        $GLOBALS['__docs_test_mode'] = true;
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1'];
        $_GET = $_POST = [];
        unset($GLOBALS['__docs_layout'], $GLOBALS['__docs_page_status'], $GLOBALS['__docs_companion_enabled'], $GLOBALS['__docs_companion_name'], $GLOBALS['__docs_export_headers']);
        $this->db = $this->memDb();
        $GLOBALS['__docs_db'] = $this->db;
        $this->publicDir = (string)realpath(__DIR__ . '/../../../public');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__docs_test_mode'], $GLOBALS['__docs_layout'], $GLOBALS['__docs_page_status'], $GLOBALS['__docs_companion_enabled'],
            $GLOBALS['__docs_companion_name'], $GLOBALS['__docs_export_headers']);
        $_SESSION = [];
        $_SERVER = [];
        $_GET = $_POST = [];
        parent::tearDown();
    }

    private function admin(): array
    {
        return docsCreateUser(['username' => 'root', 'email' => 'root@example.com', 'password' => 'password-123', 'role' => 'admin'], $this->db);
    }

    private function signIn(array $user): void
    {
        $_SESSION['docs_user_id'] = $user['id'];
    }

    /** @return array{0:string,1:?\DocsPageRedirect} */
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
        } catch (\DocsPageRedirect $r) {
            $redirect = $r;
        } finally {
            $out = (string)ob_get_clean();
        }
        return [$out, $redirect];
    }

    private function bodyWithThreeHeadings(): string
    {
        return "# Overview\n\nIntro.\n\n## Paging\n\nCall the primary.\n\n## Escalation\n\nPage the manager.\n";
    }

    public function testViewHasContentsLeaseShareAndDrawer(): void
    {
        $u = $this->admin();
        $this->signIn($u);
        $doc = docsCreateDocument(['title' => 'Runbook', 'body_md' => $this->bodyWithThreeHeadings()], $u['id'], $this->db);
        $other = docsCreateUser(['username' => 'priya', 'email' => 'priya@example.com', 'password' => 'password-123', 'display_name' => 'Priya'], $this->db);
        docsAcquireLease($doc['id'], $other['id'], false, $this->db);

        [$html] = $this->page('admin/doc.php', 'GET', ['id' => (string)$doc['id']]);
        $this->assertStringContainsString('id="doc-view"', $html);
        $this->assertStringContainsString('id="doc-contents"', $html, '≥3 headings → Contents column markup');
        $this->assertStringContainsString('id="doc-contents-btn"', $html);
        $this->assertStringContainsString('id="doc-lease-banner"', $html);
        $this->assertStringContainsString('Priya is editing', $html);
        $this->assertStringContainsString('>Edit anyway</a>', $html);
        $this->assertStringContainsString('id="doc-share-modal"', $html);
        $this->assertStringContainsString('Download .md', $html);
        $this->assertStringContainsString('Export DOCX (one-way)', $html);
        $this->assertStringContainsString('id="doc-drawer"', $html);
        $this->assertSame(1, substr_count($html, 'id="doc-drawer"'));
        $this->assertStringContainsString('data-tab="comments"', $html);
        $this->assertStringContainsString('data-tab="history"', $html);
        $this->assertStringContainsString('data-tab="companion"', $html);
        $this->assertStringContainsString('Companion is off.', $html);
        $this->assertStringNotContainsString('Ask Companion', preg_replace('/data-companion-context=\'[^\']*\'/', '', $html) ?? $html);
        $this->assertStringContainsString('id="cmdk-modal"', $html);
        $this->assertStringContainsString('id="cmdk-scope-all"', $html, 'doc page gets This folder | All docs chip');
        $this->assertStringContainsString('/assets/js/view.js', $html);
        $this->assertStringContainsString('/assets/js/shell.js', $html);
    }

    public function testEditHasSevenHelpersAndThreeModes(): void
    {
        $u = $this->admin();
        $this->signIn($u);
        $doc = docsCreateDocument(['title' => 'Runbook', 'body_md' => $this->bodyWithThreeHeadings()], $u['id'], $this->db);

        [$html] = $this->page('admin/doc.php', 'GET', ['id' => (string)$doc['id'], 'mode' => 'split']);
        $this->assertStringContainsString('data-doc-mode="edit"', $html);
        $this->assertStringContainsString('<form id="doc-editor"', $html);
        $this->assertStringContainsString('id="doc-body"', $html);
        $this->assertStringContainsString('id="doc-preview"', $html);
        $this->assertStringContainsString('id="doc-helper-row"', $html);
        preg_match_all('/class="doc-helper"[^>]*data-insert="([^"]+)"/', $html, $m);
        $this->assertSame(['heading', 'bold', 'italic', 'link', 'image', 'code', 'table'], $m[1]);
        preg_match_all('/class="doc-mode"[^>]*data-mode="([^"]+)"/', $html, $modes);
        $this->assertSame(['write', 'split', 'preview'], $modes[1]);
        $this->assertStringContainsString('id="doc-change-note"', $html);
        $this->assertStringContainsString('id="doc-conflict-banner"', $html);
        $this->assertStringContainsString('/assets/js/editor.js', $html);
        $this->assertStringNotContainsString('id="doc-view"', $html);
    }

    public function testHistoryCompareAndExportRoute(): void
    {
        $u = $this->admin();
        $this->signIn($u);
        $doc = docsCreateDocument(['title' => 'Runbook', 'body_md' => "# A\n\nOne.\n"], $u['id'], $this->db);
        docsUpdateDocument($doc['id'], ['body_md' => "# A\n\nTwo.\n", 'expected_version' => 1, 'change_summary' => 'Second'], $u['id'], $this->db);

        [$html] = $this->page('admin/history.php', 'GET', ['doc' => (string)$doc['id'], 'a' => '1', 'b' => '2']);
        $this->assertStringContainsString('name="a"', $html);
        $this->assertStringContainsString('name="b"', $html);
        $this->assertStringContainsString('class="doc-diff"', $html);
        $this->assertStringContainsString('Restore as v3', $html);

        [$body] = $this->page('admin/export.php', 'GET', ['doc' => (string)$doc['id'], 'format' => 'md']);
        $this->assertStringContainsString('# A', $body);
        $this->assertStringContainsString('Two.', $body);
        $headers = $GLOBALS['__docs_export_headers'] ?? [];
        $this->assertStringContainsString('text/markdown', (string)($headers['Content-Type'] ?? ''));
        $this->assertStringContainsString('attachment;', (string)($headers['Content-Disposition'] ?? ''));

        [$docx] = $this->page('admin/export.php', 'GET', ['doc' => (string)$doc['id'], 'format' => 'docx']);
        $this->assertSame("PK\x03\x04", substr($docx, 0, 4), 'DOCX is a zip');
    }

    public function testCommentsPanelAndQuoteComposer(): void
    {
        $u = $this->admin();
        $this->signIn($u);
        $doc = docsCreateDocument(['title' => 'Runbook', 'body_md' => "# A\n\nBody.\n"], $u['id'], $this->db);
        docsCreateComment((int)$doc['id'], "Looks good.\n", (int)$u['id'], $this->db);

        [$html] = $this->page('admin/doc.php', 'GET', ['id' => (string)$doc['id']]);
        $this->assertStringContainsString('class="doc-comment"', $html);
        $this->assertStringContainsString('Looks good.', $html);
        $this->assertStringContainsString('id="doc-quote-btn"', $html);
        $this->assertStringContainsString('Add a comment…', $html);
        $this->assertStringContainsString('<span data-comment-count>1</span>', $html);
    }

    public function testHelperRowConstantIsExactlySeven(): void
    {
        $this->assertCount(7, DOCS_HELPER_BUTTONS);
        $this->assertSame(
            ['heading', 'bold', 'italic', 'link', 'image', 'code', 'table'],
            array_column(DOCS_HELPER_BUTTONS, 0)
        );
    }
}
