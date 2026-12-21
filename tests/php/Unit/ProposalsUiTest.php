<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Unit;

use PDO;
use SanctumDocs\Tests\TestCase;

/** P5-3: Proposals inbox cards (§6), Edit & Accept (§6.3), Reject undo/note, Agents policy rows (§8). */
final class ProposalsUiTest extends TestCase
{
    private PDO $db;
    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/layout.php';
        require_once __DIR__ . '/../../../public/includes/proposals_ui.php';
        $GLOBALS['__docs_test_mode'] = true;
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1'];
        $_GET = $_POST = [];
        unset($GLOBALS['__docs_layout'], $GLOBALS['__docs_page_status']);
        $this->db = $this->memDb();
        $GLOBALS['__docs_db'] = $this->db;
        $this->publicDir = (string)realpath(__DIR__ . '/../../../public');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__docs_test_mode'], $GLOBALS['__docs_layout'], $GLOBALS['__docs_page_status']);
        $_SESSION = [];
        $_SERVER = [];
        $_GET = $_POST = [];
        parent::tearDown();
    }

    private function admin(string $name = 'root', string $role = 'admin'): array
    {
        $u = docsCreateUser(['username' => $name, 'email' => $name . '@example.com', 'password' => 'password-123', 'role' => $role], $this->db);
        $_SESSION['docs_user_id'] = $u['id'];
        return docsGetUserById($u['id'], $this->db);
    }

    private function agent(string $name = 'scout', string $display = 'Scout'): array
    {
        $a = docsCreateUser(['username' => $name, 'display_name' => $display, 'email' => $name . '@example.com', 'account_type' => 'agent'], $this->db);
        return docsGetUserById($a['id'], $this->db);
    }

    /** @return array{0:string,1:?\DocsPageRedirect} */
    private function page(string $file, string $method = 'GET', array $get = [], array $post = [], array $server = []): array
    {
        $_SERVER = array_merge(['REMOTE_ADDR' => '127.0.0.1'], $server);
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

    private function runbook(array $u): array
    {
        return docsCreateDocument([
            'title' => 'Incident runbook',
            'body_md' => "# Overview\n\nPage the primary on-call.\nRotation lives in the wiki.\n\n## Escalation\n\nCall the manager.\n",
        ], $u['id'], $this->db);
    }

    private function patch(array $agent, array $doc, array $extra = []): array
    {
        $patch = "@@ -4,1 +4,1 @@\n-Rotation lives in the wiki.\n+Rotation lives in Calendar → On-call.\n";
        return docsSubmitProposal($agent, $extra + [
            'document_id' => $doc['id'], 'proposal_type' => 'patch', 'base_version' => $doc['version'],
            'proposed_body_md' => $patch, 'rationale' => 'Adds the new on-call rotation link.',
        ], $this->db);
    }

    // ------------------------------------------------------------------ inbox

    public function testEmptyInboxShowsExactCopyAndAgentsLink(): void
    {
        $this->admin();
        [$html] = $this->page('admin/proposals.php');
        $this->assertStringContainsString('<h1 class="page-header__title">Proposals</h1>', $html);
        $this->assertStringContainsString('0 waiting', $html);
        $this->assertMatchesRegularExpression('/data-empty="proposals">No proposals waiting\. Agents\' suggested edits show up here\. <a href="\/admin\/agents\.php">Agents<\/a>/', $html);
        $this->assertStringNotContainsString('data-empty="proposals" hidden', $html);
        $this->assertStringNotContainsString('<article class="doc-proposal', $html);
        $this->assertStringContainsString('Decided in the last 7 days (0)', $html);
        $this->assertStringContainsString('/assets/js/proposals.js', $html);
        $this->assertStringContainsString('&quot;page&quot;:&quot;proposals&quot;', $html);
    }

    public function testPatchCardHasRailHooksActionsAndDiff(): void
    {
        $u = $this->admin();
        $agent = $this->agent();
        $doc = $this->runbook($u);
        $p = $this->patch($agent, $doc);

        [$html] = $this->page('admin/proposals.php');
        $this->assertStringContainsString('1 waiting', $html);
        $this->assertStringContainsString('data-empty="proposals" hidden', $html);
        $this->assertMatchesRegularExpression(
            '/<article class="doc-proposal doc-card" tabindex="0" data-proposal-id="' . $p['id'] . '" data-proposal-type="patch" data-doc-id="' . $doc['id'] . '" data-base-version="1" data-live-version="1" data-stale="0"/',
            $html
        );
        $this->assertStringContainsString('<span class="doc-proposal__type">± Patch</span>', $html);
        $this->assertStringContainsString('<span class="doc-proposal__agent">Scout</span><span class="doc-agent-chip">Agent</span>', $html);
        $this->assertStringContainsString('based on v1', $html);
        $this->assertStringContainsString('href="/admin/doc.php?id=' . $doc['id'] . '">→ Incident runbook</a>', $html);
        $this->assertStringContainsString('title="Adds the new on-call rotation link."', $html);
        $this->assertStringContainsString('class="doc-diff"', $html);
        $this->assertStringContainsString('<div class="doc-diff__line" data-op="del"><span class="visually-hidden">removed: </span>Rotation lives in the wiki.</div>', $html);
        $this->assertStringContainsString('<div class="doc-diff__line" data-op="add"><span class="visually-hidden">added: </span>Rotation lives in Calendar → On-call.</div>', $html);
        $this->assertMatchesRegularExpression('/<div class="doc-diff__hunk">Lines? \d/', $html);
        // Accept (primary, enabled) · Edit & Accept (outline link) · Reject (text)
        $this->assertMatchesRegularExpression('/<button type="button" class="btn btn-primary btn-sm" data-proposal-action="accept" aria-keyshortcuts="A" title="Accept \(A\)">Accept<\/button>/', $html);
        $this->assertStringContainsString('class="btn btn-outline-secondary btn-sm" data-proposal-action="edit"', $html);
        $this->assertStringContainsString('href="/admin/doc.php?id=' . $doc['id'] . '&amp;mode=split&amp;proposal=' . $p['id'] . '">Edit &amp; Accept</a>', $html);
        $this->assertStringContainsString('data-proposal-action="reject" aria-keyshortcuts="R" title="Reject (R)">Reject</button>', $html);
        $this->assertStringContainsString('data-accept-summary="Accepted Scout&#039;s patch"', $html);
        // No bulk anything (§6.4)
        $this->assertStringNotContainsString('type="checkbox"', $html);
        $this->assertStringNotContainsString('Accept all', $html);
        $this->assertStringNotContainsString('Reject all', $html);
        $this->assertStringContainsString('<p class="doc-proposal__stale" data-stale-line hidden>', $html);
        $this->assertStringContainsString('&quot;focused_proposal_id&quot;:' . $p['id'], $html);
    }

    public function testStaleCardDisablesAcceptOnlyAndLeaseWarnsWithoutDisabling(): void
    {
        $u = $this->admin();
        $agent = $this->agent();
        $doc = $this->runbook($u);
        $this->patch($agent, $doc);
        docsUpdateDocument($doc['id'], ['body_md' => "# Overview\n\nChanged.\n", 'expected_version' => 1], $u['id'], $this->db);
        docsUpdateDocument($doc['id'], ['body_md' => "# Overview\n\nChanged again.\n", 'expected_version' => 2], $u['id'], $this->db);
        $priya = docsCreateUser(['username' => 'priya', 'display_name' => 'Priya', 'email' => 'p@example.com', 'password' => 'password-123'], $this->db);
        docsAcquireLease($doc['id'], $priya['id'], false, $this->db);

        [$html] = $this->page('admin/proposals.php');
        $this->assertStringContainsString('data-stale="1"', $html);
        $this->assertStringContainsString('<p class="doc-proposal__stale" data-stale-line><span aria-hidden="true">▲</span> <span data-stale-text>Document changed since this proposal (v1 → v3)</span></p>', $html);
        $this->assertMatchesRegularExpression('/data-proposal-action="accept" aria-keyshortcuts="A" disabled title="Document changed since this proposal \(v1 → v3\)\./', $html);
        $this->assertStringNotContainsString('data-proposal-action="edit" disabled', $html);
        $this->assertStringContainsString('Priya is editing; their next save will conflict.', $html);
    }

    public function testLiveLeaseKeepsAcceptEnabled(): void
    {
        $u = $this->admin();
        $agent = $this->agent();
        $doc = $this->runbook($u);
        $this->patch($agent, $doc);
        $priya = docsCreateUser(['username' => 'priya', 'display_name' => 'Priya', 'email' => 'p@example.com', 'password' => 'password-123'], $this->db);
        docsAcquireLease($doc['id'], $priya['id'], false, $this->db);
        [$html] = $this->page('admin/proposals.php');
        $this->assertStringContainsString('Priya is editing; their next save will conflict.', $html);
        $this->assertStringContainsString('title="Accept (A)">Accept</button>', $html);
    }

    public function testReplaceCardTitleDiffAndClamp(): void
    {
        $u = $this->admin();
        $agent = $this->agent();
        $doc = $this->runbook($u);
        $long = implode("\n", array_map(static fn(int $i): string => 'New line ' . $i, range(1, 40))) . "\n";
        $p = docsSubmitProposal($agent, [
            'document_id' => $doc['id'], 'proposal_type' => 'replace', 'base_version' => 1,
            'proposed_body_md' => $long, 'proposed_title' => 'On-call runbook', 'rationale' => str_repeat('x', 200),
        ], $this->db);

        [$html] = $this->page('admin/proposals.php');
        $this->assertStringContainsString('data-proposal-type="replace"', $html);
        $this->assertStringContainsString('<span class="doc-proposal__type">⇄ Replace</span>', $html);
        $this->assertStringContainsString('<div class="doc-diff__hunk">Title</div><div class="doc-diff__line" data-op="del"><span class="visually-hidden">removed: </span>Incident runbook</div><div class="doc-diff__line" data-op="add"><span class="visually-hidden">added: </span>On-call runbook</div>', $html);
        $this->assertStringContainsString('<div class="doc-proposal__diff" data-clamp="24">', $html);
        $this->assertStringContainsString('data-show-full-diff aria-expanded="false">Show full diff</button>', $html);
        // Rationale: one line ≤ 140 chars, full text in title.
        $this->assertStringContainsString('title="' . str_repeat('x', 200) . '"', $html);
        $this->assertStringContainsString('“' . str_repeat('x', 139) . '…”', $html);
        $this->assertSame(139 + 1, mb_strlen(docsProposalRationaleLine(str_repeat('x', 200))));
        $this->assertSame('short', docsProposalRationaleLine("  short \n"));
        $this->assertNotNull($p);
    }

    public function testShortReplaceIsNotClampedAndCommentProposalsNeverRender(): void
    {
        $u = $this->admin();
        $agent = $this->agent();
        $doc = $this->runbook($u);
        docsSubmitProposal($agent, ['document_id' => $doc['id'], 'proposal_type' => 'replace', 'base_version' => 1, 'proposed_body_md' => "# Overview\n\nShort.\n"], $this->db);
        // A legacy `comment` row (the CHECK allows it; the API never creates it).
        $this->db->prepare("INSERT INTO proposals (proposal_type, status, document_id, base_version, proposed_body_md, created_by_user_id, created_at, updated_at)
            VALUES ('comment', 'pending', :d, 1, 'note', :u, :t, :t)")->execute([':d' => $doc['id'], ':u' => $agent['id'], ':t' => docsUtcNow()]);
        [$html] = $this->page('admin/proposals.php');
        $this->assertStringNotContainsString('data-clamp=', $html);
        $this->assertSame(1, substr_count($html, '<article class="doc-proposal '));
        $this->assertStringNotContainsString('data-proposal-type="comment"', $html);
        $this->assertNull(docsProposalTypeLabel('comment'));
        $comment = docsShapeProposal(docsFetchProposalRow((int)$this->db->query("SELECT id FROM proposals WHERE proposal_type = 'comment'")->fetchColumn(), $this->db));
        $this->assertSame('', docsRenderProposalCard($comment, $u, [], $this->db));
    }

    public function testDocFilterAndDecidedSection(): void
    {
        $u = $this->admin();
        $agent = $this->agent();
        $a = $this->runbook($u);
        $b = docsCreateDocument(['title' => 'Other doc', 'body_md' => "Hello\n"], $u['id'], $this->db);
        $pa = $this->patch($agent, $a);
        $pb = docsSubmitProposal($agent, ['document_id' => $b['id'], 'proposal_type' => 'replace', 'base_version' => 1, 'proposed_body_md' => "Bye\n"], $this->db);
        $pc = docsSubmitProposal($agent, ['document_id' => $b['id'], 'proposal_type' => 'replace', 'base_version' => 1, 'proposed_body_md' => "Hi\n"], $this->db);
        docsRejectProposal($u, $pc['id'], 'Too terse', $this->db);
        docsWithdrawProposal($agent, $pb['id'], $this->db);

        [$html] = $this->page('admin/proposals.php', 'GET', ['doc' => (string)$a['id']]);
        $this->assertStringContainsString('Showing proposals for “Incident runbook” · <a href="/admin/proposals.php">Show all</a>', $html);
        $this->assertStringContainsString('data-proposal-id="' . $pa['id'] . '"', $html);
        $this->assertStringNotContainsString('Other doc', $html);
        $this->assertStringContainsString('Decided in the last 7 days (0)', $html);

        [$all] = $this->page('admin/proposals.php');
        $this->assertStringContainsString('Decided in the last 7 days (2)', $all);
        $this->assertStringContainsString('<li class="doc-proposal-decided" data-proposal-id="' . $pc['id'] . '" data-status="rejected">', $all);
        $this->assertStringContainsString('data-status="withdrawn"', $all);
        $this->assertStringContainsString('“Too terse”', $all);
        // Decided rows are read-only.
        preg_match('/<details class="doc-proposals-decided".*<\/details>/s', $all, $m);
        $this->assertStringNotContainsString('data-proposal-action', $m[0]);

        // Old decisions fall out of the 7-day window.
        $this->db->exec("UPDATE proposals SET reviewed_at = '2000-01-01T00:00:00Z', updated_at = '2000-01-01T00:00:00Z' WHERE status != 'pending'");
        [$later] = $this->page('admin/proposals.php');
        $this->assertStringContainsString('Decided in the last 7 days (0)', $later);
        $this->assertStringContainsString('Nothing decided in the last 7 days.', $later);
    }

    public function testCardPartialAndUndoRejectAndNote(): void
    {
        $u = $this->admin();
        $agent = $this->agent();
        $doc = $this->runbook($u);
        $p = $this->patch($agent, $doc);

        [$card] = $this->page('admin/proposals.php', 'GET', ['partial' => 'card', 'id' => (string)$p['id']]);
        $this->assertStringStartsWith('<article class="doc-proposal', $card);

        docsRejectProposal($u, $p['id'], null, $this->db);
        [$gone] = $this->page('admin/proposals.php', 'GET', ['partial' => 'card', 'id' => (string)$p['id']]);
        $this->assertSame(404, $GLOBALS['__docs_page_status']);
        $this->assertStringContainsString('no longer pending', $gone);

        $token = docsCsrfToken();
        // Bad CSRF
        [$bad] = $this->page('admin/proposals.php', 'POST', [], ['action' => 'note', 'id' => (string)$p['id'], 'csrf_token' => 'nope']);
        $this->assertSame(403, $GLOBALS['__docs_page_status']);
        $this->assertFalse(json_decode($bad, true)['success']);

        // Tell {agent} why (header token)
        [$note] = $this->page('admin/proposals.php', 'POST', [], ['action' => 'note', 'id' => (string)$p['id'], 'review_note' => '  Wrong rotation link. '], ['HTTP_X_CSRF_TOKEN' => $token]);
        $this->assertTrue(json_decode($note, true)['success']);
        $this->assertSame('Wrong rotation link.', docsGetProposal($p['id'], $this->db)['review_note']);

        // Undo → pending again, card HTML returned
        [$undo] = $this->page('admin/proposals.php', 'POST', [], ['action' => 'undo_reject', 'id' => (string)$p['id'], 'csrf_token' => $token]);
        $j = json_decode($undo, true);
        $this->assertTrue($j['success']);
        $this->assertStringContainsString('data-proposal-id="' . $p['id'] . '"', $j['html']);
        $again = docsGetProposal($p['id'], $this->db);
        $this->assertSame('pending', $again['status']);
        $this->assertSame('', $again['review_note']);
        $this->assertNull($again['reviewed_by_user_id']);

        // Undo of something not rejected → 409; unknown → 404; unknown action → 400
        [$c] = $this->page('admin/proposals.php', 'POST', [], ['action' => 'undo_reject', 'id' => (string)$p['id'], 'csrf_token' => $token]);
        $this->assertSame(409, $GLOBALS['__docs_page_status']);
        $this->assertSame('proposal.not_rejected_by_you', json_decode($c, true)['code']);
        $this->page('admin/proposals.php', 'POST', [], ['action' => 'undo_reject', 'id' => '9999', 'csrf_token' => $token]);
        $this->assertSame(404, $GLOBALS['__docs_page_status']);
        $this->page('admin/proposals.php', 'POST', [], ['action' => 'bulk', 'id' => (string)$p['id'], 'csrf_token' => $token]);
        $this->assertSame(400, $GLOBALS['__docs_page_status']);

        // Too long a note → 400; someone else's rejection → 409; expired window → 409
        docsRejectProposal($u, $p['id'], null, $this->db);
        [$long] = $this->page('admin/proposals.php', 'POST', [], ['action' => 'note', 'id' => (string)$p['id'], 'review_note' => str_repeat('a', 2001), 'csrf_token' => $token]);
        $this->assertSame(400, $GLOBALS['__docs_page_status']);
        $this->assertSame('validation.invalid_review_note', json_decode($long, true)['code']);
        $other = docsCreateUser(['username' => 'other', 'email' => 'o@example.com', 'password' => 'password-123'], $this->db);
        try {
            docsUndoRejectProposal(docsGetUserById($other['id'], $this->db), $p['id'], $this->db);
            $this->fail('expected conflict');
        } catch (\DocsConflictException $e) {
            $this->assertSame('proposal.not_rejected_by_you', $e->errorCode);
        }
        try {
            docsUndoRejectProposal($agent, $p['id'], $this->db);
            $this->fail('agents cannot undo');
        } catch (\DocsForbiddenException $e) {
            $this->assertSame('auth.human_required', $e->errorCode);
        }
        $this->db->exec("UPDATE proposals SET reviewed_at = '2000-01-01T00:00:00Z'");
        try {
            docsSetRejectionNote($u, $p['id'], 'late', $this->db);
            $this->fail('expected expiry');
        } catch (\DocsConflictException $e) {
            $this->assertSame('proposal.undo_expired', $e->errorCode);
        }
    }

    // ------------------------------------------------------------------ Accept / Edit & Accept (domain)

    public function testAcceptAppliesAsHumanVersionAndEditAcceptSavesReviewedText(): void
    {
        $u = $this->admin();
        $agent = $this->agent();
        $doc = $this->runbook($u);
        $p = $this->patch($agent, $doc);
        $r = docsAcceptProposal($u, $p['id'], 'Accepted Scout\'s patch', $this->db);
        $this->assertSame(2, $r['document']['version']);
        $this->assertSame('accepted', $r['proposal']['status']);
        $rev = docsGetRevision($doc['id'], 2, $this->db);
        $this->assertSame((int)$u['id'], (int)$rev['created_by']);
        $this->assertSame("Accepted Scout's patch", $rev['change_summary']);
        $this->assertStringContainsString('Calendar → On-call', $rev['body_md']);

        // Edit & Accept on a stale proposal: the stale guard does not apply, expected_version does.
        $q = docsSubmitProposal($agent, ['document_id' => $doc['id'], 'proposal_type' => 'replace', 'base_version' => 2, 'proposed_body_md' => "Agent text\n", 'proposed_title' => 'Agent title'], $this->db);
        docsUpdateDocument($doc['id'], ['body_md' => "Human moved on\n", 'expected_version' => 2], $u['id'], $this->db);
        try {
            docsAcceptProposal($u, $q['id'], null, $this->db);
            $this->fail('plain accept is stale');
        } catch (\DocsConflictException $e) {
            $this->assertSame('proposal.stale', $e->errorCode);
        }
        try {
            docsAcceptProposal($u, $q['id'], null, $this->db, ['body_md' => "Mine\n", 'expected_version' => 2]);
            $this->fail('edit-accept honours expected_version');
        } catch (\DocsConflictException $e) {
            $this->assertSame('document.version_conflict', $e->errorCode);
        }
        try {
            docsAcceptProposal($u, $q['id'], null, $this->db, ['expected_version' => 3]);
            $this->fail('body required');
        } catch (\DocsValidationException $e) {
            $this->assertSame('validation.invalid_body', $e->errorCode);
        }
        try {
            docsAcceptProposal($u, $q['id'], null, $this->db, ['body_md' => 'x']);
            $this->fail('expected_version required');
        } catch (\DocsValidationException $e) {
            $this->assertSame('validation.missing_expected_version', $e->errorCode);
        }
        $ok = docsAcceptProposal($u, $q['id'], '', $this->db, ['body_md' => "Reviewed text\n", 'title' => 'Reviewed title', 'expected_version' => 3]);
        $this->assertSame(4, $ok['document']['version']);
        $this->assertSame('Reviewed title', $ok['document']['title']);
        $this->assertSame('accepted', $ok['proposal']['status']);
        $this->assertSame("Reviewed text\n", docsFetchDocumentRow($doc['id'], $this->db)['body_md']);
        $this->assertSame("Accepted scout's replace", docsGetRevision($doc['id'], 4, $this->db)['change_summary']);
    }

    public function testEditAndAcceptEditorLoadsProposalAsUnsavedDraft(): void
    {
        $u = $this->admin();
        $agent = $this->agent();
        $doc = $this->runbook($u);
        $p = docsSubmitProposal($agent, ['document_id' => $doc['id'], 'proposal_type' => 'replace', 'base_version' => 1, 'proposed_body_md' => "# Proposed body\n", 'proposed_title' => 'Proposed title'], $this->db);

        [$html] = $this->page('admin/doc.php', 'GET', ['id' => (string)$doc['id'], 'mode' => 'split', 'proposal' => (string)$p['id']]);
        $this->assertStringContainsString('data-proposal-id="' . $p['id'] . '"', $html);
        $this->assertStringContainsString('data-proposal-summary="Accepted Scout&#039;s replace"', $html);
        $this->assertStringContainsString('id="doc-review-banner"', $html);
        $this->assertStringContainsString('Reviewing Scout’s replace — <strong>Save &amp; Accept</strong> keeps your edits; ', $html);
        $this->assertStringContainsString('<strong>Discard</strong></button> returns it to Proposals.', $html);
        $this->assertStringContainsString('title="Save (⌘/Ctrl+S)">Save &amp; Accept</button>', $html);
        $this->assertStringContainsString('>Unsaved changes</span>', $html);
        $this->assertStringContainsString('value="Proposed title"', $html);
        $this->assertStringContainsString("># Proposed body\n</textarea>", $html);
        $this->assertStringContainsString('data-draft-key="doc.draft.' . $u['id'] . '.' . $doc['id'] . '.p' . $p['id'] . '"', $html);
        $this->assertStringContainsString('&quot;focused_proposal_id&quot;:' . $p['id'], $html);

        // Unknown / decided / other-doc proposals fall back to a normal Edit.
        foreach (['abc', '9999'] as $bad) {
            [$plain] = $this->page('admin/doc.php', 'GET', ['id' => (string)$doc['id'], 'mode' => 'split', 'proposal' => $bad]);
            $this->assertStringNotContainsString('id="doc-review-banner"', $plain);
            $this->assertStringContainsString('title="Save (⌘/Ctrl+S)">Save</button>', $plain);
        }
        $other = docsCreateDocument(['title' => 'Other', 'body_md' => "x\n"], $u['id'], $this->db);
        $this->assertNull(docsEditAcceptProposal((string)$p['id'], $other['id'], $this->db));
        $this->assertNull(docsEditAcceptProposal(5, $doc['id'], $this->db));
        docsRejectProposal($u, $p['id'], null, $this->db);
        $this->assertNull(docsEditAcceptProposal((string)$p['id'], $doc['id'], $this->db));

        // The keyboard sheet documents the proposal keys (§14).
        $this->assertStringContainsString('Edit &amp; Accept', docsRenderKeyboardHelp());
    }

    public function testDiffFallsBackToLiveBodyWithoutBaseRevision(): void
    {
        $u = $this->admin();
        $agent = $this->agent();
        $doc = $this->runbook($u);
        $p = $this->patch($agent, $doc);
        $this->db->exec('DELETE FROM document_revisions');
        $shaped = docsGetProposal($p['id'], $this->db);
        unset($shaped['proposed_body_md']);
        $html = docsProposalDiffHtml($shaped, $this->db);
        $this->assertStringContainsString('Calendar → On-call', $html);
    }

    // ------------------------------------------------------------------ Agents (§8)

    public function testAgentsRowsHaveThreeSegmentsVerbatimSentencesAndScope(): void
    {
        $u = $this->admin();
        $scout = $this->agent();
        $this->agent('ghost', '');
        $folder = docsCreateFolder(['name' => 'Ops'], $this->db);
        docsSetAgentPolicy($scout['id'], $folder['id'], 'read_only', $this->db);
        docsSetAgentPolicy($scout['id'], null, 'propose', $this->db, true, 12);
        docsCreateComment((int)$this->runbook($u)['id'], "hi\n", (int)$scout['id'], $this->db);

        [$html] = $this->page('admin/agents.php');
        $this->assertStringContainsString('<h1 class="page-header__title">Agents</h1>', $html);
        $this->assertSame(2, substr_count($html, '<article class="doc-agent doc-card"'));
        $this->assertStringContainsString('data-agent-id="' . $scout['id'] . '" data-level="propose" data-ever-full="0"', $html);
        preg_match_all('/name="level" id="agent-' . $scout['id'] . '-([a-z_]+)" value="\1"/', $html, $m);
        $this->assertSame(['read_only', 'propose', 'full_manage'], $m[1]);
        foreach (['Read-only', 'Propose', 'Full control'] as $label) {
            $this->assertStringContainsString('<span class="doc-policy__label">' . $label . '</span>', $html);
        }
        $this->assertStringContainsString('Can read everything, change nothing.', $html);
        $this->assertStringContainsString('Can comment and propose changes; nothing ships without a human yes.', $html);
        $this->assertStringContainsString('Can create, edit and save directly.', $html);
        $this->assertStringContainsString('<p class="doc-policy__sentence" data-policy-sentence aria-live="polite">Can comment and propose changes; nothing ships without a human yes.</p>', $html);
        $this->assertMatchesRegularExpression('/id="agent-' . $scout['id'] . '-propose" value="propose" checked/', $html);
        $this->assertStringContainsString('<summary>Scope</summary>', $html);
        $this->assertStringContainsString('name="max_proposals_per_hour" min="1" max="100000" step="1" inputmode="numeric" value="12"', $html);
        $this->assertMatchesRegularExpression('/name="allow_public_share" value="1" id="agent-share-' . $scout['id'] . '" checked/', $html);
        $this->assertStringContainsString('+1 folder override</p>', $html);
        $this->assertStringContainsString('Last active <time', $html);
        $this->assertStringContainsString('No activity yet', $html, 'ghost has no activity');
        $this->assertStringContainsString('>Save policy</button>', $html);
        $this->assertStringContainsString('data-full-confirm="This agent will change your documents without asking. Every change stays in History."', $html);
        $this->assertStringContainsString('/assets/js/agents.js', $html);
        $this->assertStringContainsString('id="doc-confirm-modal"', $html);
        // Default propose for an agent with no policy row.
        $this->assertMatchesRegularExpression('/data-level="propose" data-ever-full="0">\s*<form[^>]*>.*?ghost/s', $html);
    }

    public function testAgentsEmptyAndMemberReadOnly(): void
    {
        $this->admin('member1', 'member');
        [$empty] = $this->page('admin/agents.php');
        $this->assertStringContainsString('No agent accounts yet.', $empty);
        $this->agent();
        [$html] = $this->page('admin/agents.php');
        $this->assertStringContainsString('Only admins can change policies.', $html);
        $this->assertStringNotContainsString('>Save policy</button>', $html);
        $this->assertStringContainsString('<fieldset class="doc-policy" disabled>', $html);
        [, $r] = $this->page('admin/agents.php', 'POST', [], ['action' => 'save_policy', 'csrf_token' => docsCsrfToken()]);
        $this->assertSame('/admin/agents.php', $r->location);
        $this->assertSame('Only admins can change agent policies.', docsTakeFlashes()[0]['message']);
    }

    public function testSavePolicyIsAuditedAndFullControlNeedsConfirmOnce(): void
    {
        $u = $this->admin();
        $scout = $this->agent();
        $token = docsCsrfToken();
        $post = ['action' => 'save_policy', 'agent_user_id' => (string)$scout['id'], 'level' => 'read_only', 'max_proposals_per_hour' => '5', 'active' => '1', 'csrf_token' => $token];

        [, $r] = $this->page('admin/agents.php', 'POST', [], $post);
        $this->assertSame(303, $r->status);
        $this->assertSame('/admin/agents.php', $r->location);
        $pol = docsGetPolicyRow($scout['id'], null, $this->db);
        $this->assertSame('read_only', $pol['level']);
        $this->assertSame(5, $pol['max_proposals_per_hour']);
        $this->assertFalse($pol['allow_public_share']);
        $this->assertSame('Saved Scout’s policy: Read-only.', docsTakeFlashes()[0]['message']);
        $logs = docsListAuditLogs(['action' => 'agent_policy.set'], $this->db);
        $this->assertCount(1, $logs);
        $this->assertSame((int)$u['id'], (int)$logs[0]['actor_user_id']);

        // Full control without the confirm → refused.
        $this->page('admin/agents.php', 'POST', [], ['level' => 'full_manage'] + $post);
        $this->assertSame('read_only', docsGetPolicyRow($scout['id'], null, $this->db)['level']);
        $this->assertStringContainsString('This agent will change your documents without asking.', docsTakeFlashes()[0]['message']);
        // With the confirm → saved; disabled + share flag.
        $this->page('admin/agents.php', 'POST', [], ['level' => 'full_manage', 'confirm_full' => '1', 'allow_public_share' => '1', 'active' => ''] + $post);
        $pol = docsGetPolicyRow($scout['id'], null, $this->db);
        $this->assertSame('full_manage', $pol['level']);
        $this->assertTrue($pol['allow_public_share']);
        $this->assertSame('disabled', docsGetUserById($scout['id'], $this->db)['status']);
        docsTakeFlashes();
        // Afterwards it is no longer "the first time" (audit trail), even after stepping back down.
        $this->page('admin/agents.php', 'POST', [], ['level' => 'propose'] + $post);
        $this->assertTrue(docsAgentEverFullControl($scout['id'], $this->db));
        $this->page('admin/agents.php', 'POST', [], ['level' => 'full_manage'] + $post);
        $this->assertSame('full_manage', docsGetPolicyRow($scout['id'], null, $this->db)['level']);
        [$html] = $this->page('admin/agents.php');
        $this->assertStringContainsString('data-ever-full="1"', $html);
        $this->assertSame('active', docsGetUserById($scout['id'], $this->db)['status']);
    }

    public function testSavePolicyRejectsBadInput(): void
    {
        $this->admin();
        $scout = $this->agent();
        $human = docsCreateUser(['username' => 'human1', 'email' => 'h@example.com', 'password' => 'password-123'], $this->db);
        $token = docsCsrfToken();
        $base = ['action' => 'save_policy', 'agent_user_id' => (string)$scout['id'], 'level' => 'propose', 'max_proposals_per_hour' => '5', 'csrf_token' => $token];
        $cases = [
            [['csrf_token' => 'bad'] + $base, 'Your session expired. Please try again.'],
            [['action' => 'nope'] + $base, 'Unknown action.'],
            [['agent_user_id' => (string)$human['id']] + $base, 'That agent does not exist.'],
            [['max_proposals_per_hour' => 'lots'] + $base, 'Max proposals per hour must be a whole number.'],
            [['max_proposals_per_hour' => '0'] + $base, 'max_proposals_per_hour must be a positive integer.'],
            [['level' => 'god_mode'] + $base, 'level must be one of: read_only, propose, full_manage.'],
        ];
        foreach ($cases as [$post, $msg]) {
            $this->page('admin/agents.php', 'POST', [], $post);
            $this->assertSame($msg, docsTakeFlashes()[0]['message'] ?? null);
        }
        $pol = docsGetPolicyRow($scout['id'], null, $this->db);
        $this->assertSame(['propose', 60], [$pol['level'], $pol['max_proposals_per_hour']], 'nothing was saved');
        $this->assertNull(docsAgentLastActivity($scout['id'], $this->db));
    }

    public function testPolicyUiConstantIsTheLockedTriple(): void
    {
        $this->assertSame(['read_only', 'propose', 'full_manage'], array_keys(DOCS_POLICY_UI));
        $this->assertSame(DOCS_POLICY_LEVELS, array_keys(DOCS_POLICY_UI));
        $this->assertSame(['Read-only', 'Propose', 'Full control'], array_column(DOCS_POLICY_UI, 0));
        $this->assertSame('± Patch', docsProposalTypeLabel('patch'));
        $this->assertSame('replace', docsProposalTypeNoun('replace'));
        $this->assertSame('patch', docsProposalTypeNoun('patch'));
    }
}
