<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Unit;

use PDO;
use SanctumDocs\Tests\TestCase;

final class ProposalsOutboxTest extends TestCase
{
    private PDO $db;
    private array $admin;
    private array $agent;
    private int $folder;
    private array $doc;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__docs_test_mode'] = true;
        require_once __DIR__ . '/../../../public/includes/proposals.php';
        $this->db = $this->memDb();
        $GLOBALS['__docs_db'] = $this->db;
        $this->folder = docsEnsureUnfiledFolder($this->db)['id'];
        $this->admin = docsCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123', 'role' => 'admin'], $this->db);
        $this->agent = docsCreateUser(['username' => 'bot', 'email' => 'b@example.com', 'password' => 'password-123', 'account_type' => 'agent'], $this->db);
        $this->doc = docsCreateDocument(['title' => 'Plan', 'body_md' => "a\nb\nc\n", 'folder_id' => $this->folder], $this->admin['id'], $this->db);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__docs_test_mode']);
        putenv('DOCS_ALLOW_LOCAL_WEBHOOKS');
        parent::tearDown();
    }

    private function submit(array $actor, array $over = []): array
    {
        return docsSubmitProposal($actor, $over + [
            'document_id' => $this->doc['id'], 'proposal_type' => 'replace', 'base_version' => 1, 'proposed_body_md' => "a\nB\nc\n",
        ], $this->db);
    }

    private function expectCode(string $class, string $code, callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($class, $e);
            $this->assertSame($code, $e->errorCode);
            return;
        }
        $this->fail("expected $code");
    }

    public function testPatchApplyEdgeCases(): void
    {
        $base = "a\nb\nc\nd\ne\nf\n";
        $new = "a\nB\nc\nd\ne\nf\ng";
        $this->assertSame($new, docsApplyUnifiedPatch($base, docsFormatUnifiedDiff($base, $new)));
        $this->assertNull(docsApplyUnifiedPatch("x\n", docsFormatUnifiedDiff($base, $new)));
        $this->assertSame("hello\n", docsApplyUnifiedPatch('', docsFormatUnifiedDiff('', "hello\n")));
        $this->assertSame("one\n", docsApplyUnifiedPatch("one\ntwo", docsFormatUnifiedDiff("one\ntwo", "one\n")));
        $this->assertSame('', docsApplyUnifiedPatch("one\n", docsFormatUnifiedDiff("one\n", '')));
        $this->assertNull(docsApplyUnifiedPatch($base, 'not a patch'));
        $this->assertNull(docsApplyUnifiedPatch($base, "@@ garbage\n"));
        $this->assertNull(docsApplyUnifiedPatch($base, "@@ -1,2 +1,2 @@\n a\n"));
        $this->assertNull(docsApplyUnifiedPatch($base, "@@ -1 +1 @@\n?x\n"));
        $this->assertNull(docsApplyUnifiedPatch($base, "@@ -1 +1 @@\n-a\n+z\nstray\n"));
        // Offset hunk, blank context line without leading space, CRLF patch, two hunks.
        $this->assertSame("a\nb\nX\nd\n", docsApplyUnifiedPatch("a\nb\nc\nd\n", "--- a\n+++ b\n@@ -9,3 +9,3 @@\n b\n-c\n+X\n d\n"));
        $long = implode("\n", range(1, 30)) . "\n";
        $edited = str_replace(["\n2\n", "\n29\n"], ["\n2x\n", "\n29x\n"], $long);
        $this->assertSame($edited, docsApplyUnifiedPatch($long, str_replace("\n", "\r\n", docsFormatUnifiedDiff($long, $edited, 'a', 'b', 1))));
        $this->assertSame("a\n\nb\n", docsApplyUnifiedPatch("a\nb\n", "@@ -1,2 +1,3 @@\n a\n+\n b\n"));
        $this->assertSame("a\n\nb\n", docsApplyUnifiedPatch("a\n\nb\n", "@@ -1,3 +1,3 @@\n a\n\n b\n"));
        // Pure insertion hunk with zero old lines.
        $this->assertSame("a\nnew\nb\n", docsApplyUnifiedPatch("a\nb\n", "@@ -1,0 +2 @@\n+new\n"));
    }

    public function testAgentProposeCanSubmitReadOnlyCannot(): void
    {
        $p = $this->submit($this->agent, ['rationale' => 'why', 'proposed_title' => 'New']);
        $this->assertSame('pending', $p['status']);
        $this->assertFalse($p['stale']);
        $this->assertSame('New', $p['proposed_title']);
        docsSetAgentPolicy($this->agent['id'], null, 'read_only', $this->db);
        $this->expectCode(\DocsForbiddenException::class, 'policy.proposal_denied', fn() => $this->submit($this->agent));
        docsSetAgentPolicy($this->agent['id'], null, 'full_manage', $this->db);
        $this->assertSame('pending', $this->submit($this->agent)['status']);
        $this->assertSame('pending', $this->submit($this->admin)['status']);
    }

    public function testFolderOverrideBeatsGlobal(): void
    {
        $f = docsCreateFolder(['name' => 'Locked'], $this->db)['id'] ?? null;
        $doc = docsCreateDocument(['title' => 'In folder', 'body_md' => 'x', 'folder_id' => $f], $this->admin['id'], $this->db);
        docsSetAgentPolicy($this->agent['id'], null, 'propose', $this->db);
        docsSetAgentPolicy($this->agent['id'], $f, 'read_only', $this->db);
        $in = ['document_id' => $doc['id'], 'proposal_type' => 'replace', 'base_version' => 1, 'proposed_body_md' => 'y'];
        $this->expectCode(\DocsForbiddenException::class, 'policy.proposal_denied', fn() => docsSubmitProposal($this->agent, $in, $this->db));
        docsSetAgentPolicy($this->agent['id'], null, 'read_only', $this->db);
        docsSetAgentPolicy($this->agent['id'], $f, 'propose', $this->db);
        $this->assertSame('pending', docsSubmitProposal($this->agent, $in, $this->db)['status']);
        $this->assertSame($f, docsGetProposal(1, $this->db)['folder_id']);
    }

    public function testValidation(): void
    {
        $V = \DocsValidationException::class;
        $this->expectCode($V, 'proposal.type_not_allowed', fn() => $this->submit($this->agent, ['proposal_type' => 'comment']));
        $this->expectCode($V, 'validation.invalid_proposal_type', fn() => $this->submit($this->agent, ['proposal_type' => 'nope']));
        $this->expectCode($V, 'validation.missing_document_id', fn() => $this->submit($this->agent, ['document_id' => 0]));
        $this->expectCode($V, 'validation.missing_base_version', fn() => $this->submit($this->agent, ['base_version' => null]));
        $this->expectCode($V, 'validation.invalid_body', fn() => $this->submit($this->agent, ['proposed_body_md' => 5]));
        $this->expectCode($V, 'validation.invalid_rationale', fn() => $this->submit($this->agent, ['rationale' => str_repeat('x', 2001)]));
        $this->expectCode(\DocsNotFoundException::class, 'document.not_found', fn() => $this->submit($this->agent, ['document_id' => 999]));
        $this->expectCode(\DocsNotFoundException::class, 'proposal.not_found', fn() => docsGetProposal(99, $this->db));
        $this->expectCode($V, 'validation.invalid_status', fn() => docsListProposals(['status' => 'bogus'], $this->db));
        $this->assertSame('pending', $this->submit($this->agent, ['rationale' => str_repeat('x', 2000)])['status']);
    }

    public function testTrashedAndStaleSubmit(): void
    {
        $this->expectCode(\DocsConflictException::class, 'proposal.stale', fn() => $this->submit($this->agent, ['base_version' => 7]));
        docsTrashDocument($this->doc['id'], $this->db, $this->admin['id']);
        $this->expectCode(\DocsConflictException::class, 'document.trashed', fn() => $this->submit($this->agent));
    }

    public function testPatchSubmitStoresFullMarkdown(): void
    {
        $diff = docsFormatUnifiedDiff("a\nb\nc\n", "a\nB\nc\n");
        $p = $this->submit($this->agent, ['proposal_type' => 'patch', 'proposed_body_md' => $diff]);
        $this->assertSame("a\nB\nc\n", $p['proposed_body_md']);
        $this->expectCode(\DocsConflictException::class, 'proposal.patch_failed', fn() => $this->submit($this->agent, ['proposal_type' => 'patch', 'proposed_body_md' => "@@ -1 +1 @@\n-zzz\n+y\n"]));
        $r = docsAcceptProposal($this->admin, $p['id'], null, $this->db);
        $this->assertSame("a\nB\nc\n", $r['document']['body_md']);
    }

    public function testRateLimitUsesResolvedPolicy(): void
    {
        $this->db->prepare('UPDATE agent_policies SET max_proposals_per_hour = 2 WHERE agent_user_id = :u AND folder_id IS NULL')->execute([':u' => $this->agent['id']]);
        $this->submit($this->agent);
        $this->submit($this->agent);
        $this->expectCode(\DocsRateLimitedException::class, 'proposal.rate_limited', fn() => $this->submit($this->agent));
        // Humans are not rate limited; a folder row with a higher cap wins.
        $this->submit($this->admin);
        docsSetAgentPolicy($this->agent['id'], $this->folder, 'propose', $this->db);
        $this->db->prepare('UPDATE agent_policies SET max_proposals_per_hour = 5 WHERE agent_user_id = :u AND folder_id = :f')->execute([':u' => $this->agent['id'], ':f' => $this->folder]);
        $this->assertSame(5, docsProposalHourlyLimit($this->agent['id'], $this->folder, $this->db));
        $this->submit($this->agent);
        // Old proposals fall out of the window; no policy row means the default of 60.
        $this->db->exec("UPDATE proposals SET created_at = '2000-01-01T00:00:00Z'");
        $this->db->exec('DELETE FROM agent_policies');
        $this->assertSame(60, docsProposalHourlyLimit($this->agent['id'], null, $this->db));
        $this->assertSame('pending', $this->submit($this->agent)['status']);
    }

    public function testQueueOrderAndFilters(): void
    {
        $a = $this->submit($this->agent);
        $b = $this->submit($this->agent);
        $this->db->prepare("UPDATE proposals SET created_at = '2001-01-01T00:00:00Z' WHERE id = :i")->execute([':i' => $b['id']]);
        $ids = array_column(docsListProposals(['status' => 'pending'], $this->db), 'id');
        $this->assertSame([$b['id'], $a['id']], $ids);
        docsRejectProposal($this->admin, $b['id'], 'no', $this->db);
        $all = docsListProposals(['document_id' => $this->doc['id']], $this->db);
        $this->assertSame([$a['id'], $b['id']], array_column($all, 'id'));
        $this->assertArrayNotHasKey('proposed_body_md', $all[0]);
        $this->assertArrayHasKey('proposed_body_md', docsListProposals(['include_body' => 1], $this->db)[0]);
        $this->assertCount(1, docsListProposals(['status' => 'rejected', 'limit' => 5, 'offset' => 0], $this->db));
        docsUpdateDocument($this->doc['id'], ['expected_version' => 1, 'body_md' => 'moved'], $this->admin['id'], $this->db);
        $this->assertTrue(docsGetProposal($a['id'], $this->db)['stale']);
    }

    public function testAcceptFlow(): void
    {
        $p = $this->submit($this->agent, ['proposed_title' => 'Better']);
        $this->expectCode(\DocsForbiddenException::class, 'auth.human_required', fn() => docsAcceptProposal($this->agent, $p['id'], null, $this->db));
        $r = docsAcceptProposal($this->admin, $p['id'], '', $this->db);
        $this->assertSame(2, $r['document']['version']);
        $this->assertSame('Better', $r['document']['title']);
        $this->assertSame('accepted', $r['proposal']['status']);
        $this->assertSame($this->admin['id'], $r['proposal']['reviewed_by_user_id']);
        $rev = docsGetRevision($this->doc['id'], 2, $this->db);
        $this->assertSame("Accepted bot's replace", $rev['change_summary']);
        $this->assertSame($this->admin['id'], $rev['created_by']);
        $this->expectCode(\DocsConflictException::class, 'proposal.not_pending', fn() => docsAcceptProposal($this->admin, $p['id'], null, $this->db));
        $this->expectCode(\DocsNotFoundException::class, 'proposal.not_found', fn() => docsAcceptProposal($this->admin, 99, null, $this->db));
    }

    public function testAcceptStaleTrashedAndLease(): void
    {
        $p = $this->submit($this->agent);
        $q = $this->submit($this->agent);
        docsAcquireLease($this->doc['id'], $this->agent['id'], false, $this->db);
        $r = docsAcceptProposal($this->admin, $p['id'], 'custom summary', $this->db);
        $this->assertSame(2, $r['document']['version']);
        $this->expectCode(\DocsConflictException::class, 'proposal.stale', fn() => docsAcceptProposal($this->admin, $q['id'], null, $this->db));
        $t = docsSubmitProposal($this->agent, ['document_id' => $this->doc['id'], 'proposal_type' => 'replace', 'base_version' => 2, 'proposed_body_md' => 'z'], $this->db);
        docsTrashDocument($this->doc['id'], $this->db, $this->admin['id']);
        $this->expectCode(\DocsConflictException::class, 'document.trashed', fn() => docsAcceptProposal($this->admin, $t['id'], null, $this->db));
    }

    public function testRejectAndWithdraw(): void
    {
        $p = $this->submit($this->agent);
        $this->expectCode(\DocsForbiddenException::class, 'auth.human_required', fn() => docsRejectProposal($this->agent, $p['id'], null, $this->db));
        $this->expectCode(\DocsForbiddenException::class, 'proposal.not_author', fn() => docsWithdrawProposal($this->admin, $p['id'], $this->db));
        $w = docsWithdrawProposal($this->agent, $p['id'], $this->db);
        $this->assertSame('withdrawn', $w['status']);
        $this->expectCode(\DocsConflictException::class, 'proposal.not_pending', fn() => docsWithdrawProposal($this->agent, $p['id'], $this->db));
        $this->expectCode(\DocsConflictException::class, 'proposal.not_pending', fn() => docsRejectProposal($this->admin, $p['id'], null, $this->db));
        $q = $this->submit($this->agent);
        $this->expectCode(\DocsValidationException::class, 'validation.invalid_review_note', fn() => docsRejectProposal($this->admin, $q['id'], str_repeat('n', 2001), $this->db));
        $r = docsRejectProposal($this->admin, $q['id'], '  not now ', $this->db);
        $this->assertSame('rejected', $r['status']);
        $this->assertSame('not now', $r['review_note']);
        $this->assertSame('alice', $r['reviewer_username']);
    }

    public function testOutboxEventsFromDocumentsAndProposals(): void
    {
        $p = $this->submit($this->agent);
        docsAcceptProposal($this->admin, $p['id'], null, $this->db);
        $q = $this->submit($this->agent, ['base_version' => 2]);
        docsRejectProposal($this->admin, $q['id'], null, $this->db);
        $w = $this->submit($this->agent, ['base_version' => 2]);
        docsWithdrawProposal($this->agent, $w['id'], $this->db);
        docsTrashDocument($this->doc['id'], $this->db, $this->admin['id']);
        docsRestoreDocument($this->doc['id'], $this->db, $this->admin['id']);
        $types = array_column(docsListOutboxEvents(['limit' => 200], $this->db), 'event_type');
        $this->assertSame([
            'document.created', 'proposal.submitted', 'document.updated', 'proposal.accepted', 'proposal.submitted', 'proposal.rejected',
            'proposal.submitted', 'proposal.withdrawn', 'document.trashed', 'document.restored',
        ], $types);
        $ev = docsListOutboxEvents(['event_type' => 'document.updated'], $this->db)[0];
        $this->assertSame(2, $ev['payload']['version']);
        $this->assertSame('alice', $ev['payload']['actor']['username']);
        $this->assertSame($this->folder, $ev['payload']['folder_id']);
        $this->assertArrayNotHasKey('body_md', $ev['payload']);
        $this->assertStringNotContainsString('"B"', json_encode($ev));
        $sub = docsListOutboxEvents(['event_type' => 'proposal.submitted'], $this->db)[0];
        $this->assertArrayNotHasKey('proposed_body_md', $sub['payload']);
        $this->assertSame($this->agent['id'], $sub['actor_user_id']);
        $this->assertSame(['id' => null, 'username' => null], docsOutboxActor($this->db, null));
        $this->assertSame('bot', docsOutboxActor($this->db, $this->agent['id'])['username']);
    }

    public function testOutboxListAndAck(): void
    {
        $this->submit($this->agent);
        $all = docsListOutboxEvents([], $this->db);
        $this->assertCount(2, $all);
        $this->assertCount(1, docsListOutboxEvents(['since_id' => $all[0]['id']], $this->db));
        $this->assertCount(1, docsListOutboxEvents(['limit' => 1], $this->db));
        $acked = docsAckOutboxEvent($all[0]['id'], $this->admin['id'], $this->db);
        $this->assertNotNull($acked['acked_at']);
        $again = docsAckOutboxEvent($all[0]['id'], $this->agent['id'], $this->db);
        $this->assertSame($this->admin['id'], $again['acked_by_user_id']);
        $this->assertCount(1, docsListOutboxEvents(['unacked' => '1'], $this->db));
        $this->expectCode(\DocsNotFoundException::class, 'outbox.not_found', fn() => docsAckOutboxEvent(999, 1, $this->db));
    }

    public function testWebhookCrudAdminOnlySecretOnce(): void
    {
        $this->expectCode(\DocsForbiddenException::class, 'auth.forbidden', fn() => docsCreateWebhook($this->agent, ['url' => 'https://8.8.8.8/h'], $this->db));
        $member = docsCreateUser(['username' => 'mem', 'email' => 'm@example.com', 'password' => 'password-123'], $this->db);
        $this->expectCode(\DocsForbiddenException::class, 'auth.forbidden', fn() => docsListWebhooks($member, $this->db));
        $wh = docsCreateWebhook($this->admin, ['url' => 'https://8.8.8.8/h', 'events' => 'proposal.*, document.created', 'secret' => 'ignored'], $this->db);
        $this->assertStringStartsWith('whsec_', $wh['secret']);
        $this->assertSame('8.8.8.8', $wh['name']);
        $this->assertSame(['proposal.*', 'document.created'], $wh['events']);
        $list = docsListWebhooks($this->admin, $this->db);
        $this->assertArrayNotHasKey('secret', $list[0]);
        $this->assertStringNotContainsString($wh['secret'], json_encode($list));
        $this->assertStringNotContainsString('ignored', $this->db->query('SELECT secret FROM webhooks')->fetchColumn());
        $u = docsUpdateWebhook($this->admin, $wh['id'], ['name' => 'Hook', 'is_active' => false, 'url' => 'https://1.1.1.1/x', 'events' => ['*']], $this->db);
        $this->assertSame('Hook', $u['name']);
        $this->assertFalse($u['is_active']);
        $this->assertArrayNotHasKey('secret', $u);
        $this->assertSame($wh['id'], docsUpdateWebhook($this->admin, $wh['id'], [], $this->db)['id']);
        docsDeleteWebhook($this->admin, $wh['id'], $this->db);
        $this->expectCode(\DocsNotFoundException::class, 'webhook.not_found', fn() => docsDeleteWebhook($this->admin, $wh['id'], $this->db));
        $this->expectCode(\DocsNotFoundException::class, 'webhook.not_found', fn() => docsUpdateWebhook($this->admin, 99, [], $this->db));
        $off = docsCreateWebhook($this->admin, ['url' => 'https://8.8.8.8/h', 'name' => 'n', 'is_active' => '0'], $this->db);
        $this->assertFalse($off['is_active']);
    }

    public function testWebhookValidation(): void
    {
        $V = \DocsValidationException::class;
        foreach (['', 'ftp://8.8.8.8/x', 'https://u:p@8.8.8.8/x', 'nothing'] as $bad) {
            $this->expectCode($V, 'validation.invalid_url', fn() => docsValidateWebhookUrl($bad));
        }
        foreach (['http://127.0.0.1/x', 'http://localhost/x', 'http://10.0.0.5/x', 'http://[::1]/x', 'http://foo.internal/x'] as $priv) {
            $this->expectCode($V, 'webhook.forbidden_target', fn() => docsValidateWebhookUrl($priv));
        }
        putenv('DOCS_ALLOW_LOCAL_WEBHOOKS=1');
        $this->assertSame('http://127.0.0.1/x', docsValidateWebhookUrl('http://127.0.0.1/x'));
        putenv('DOCS_ALLOW_LOCAL_WEBHOOKS');
        $this->expectCode($V, 'validation.invalid_events', fn() => docsNormalizeWebhookEvents(['BAD EVENT']));
        $this->expectCode($V, 'validation.invalid_events', fn() => docsNormalizeWebhookEvents(5));
        $this->expectCode($V, 'validation.invalid_name', fn() => docsCleanWebhookName(str_repeat('n', 101)));
        $this->assertSame(['*'], docsNormalizeWebhookEvents(null));
        $this->assertSame(['*'], docsNormalizeWebhookEvents([]));
        $this->assertFalse(docsWebhookIsPrivateHost('8.8.8.8'));
    }

    public function testDispatchSignsRawBodyAndRetries(): void
    {
        $this->submit($this->agent);
        putenv('DOCS_ALLOW_LOCAL_WEBHOOKS=1');
        $wh = docsCreateWebhook($this->admin, ['url' => 'http://127.0.0.1:9/h', 'events' => ['proposal.*']], $this->db);
        $other = docsCreateWebhook($this->admin, ['url' => 'http://127.0.0.1:9/o', 'events' => ['document.trashed']], $this->db);
        $seen = [];
        $sender = function (string $url, array $headers, string $body) use (&$seen): array {
            $seen[] = [$url, $headers, $body];
            return ['status' => 204, 'error' => null];
        };
        $r = docsDispatchOutbox($this->db, $sender, 10);
        $this->assertSame(['processed' => 2, 'delivered' => 1, 'failed' => 0, 'retried' => 0, 'skipped' => 1], $r);
        $this->assertCount(1, $seen);
        [$url, $headers, $body] = $seen[0];
        $sig = null;
        foreach ($headers as $h) {
            if (str_starts_with($h, 'X-Docs-Signature: ')) {
                $sig = substr($h, strlen('X-Docs-Signature: '));
            }
        }
        $secret = $this->db->query('SELECT secret FROM webhooks WHERE id = ' . $wh['id'])->fetchColumn();
        $this->assertSame('sha256=' . hash_hmac('sha256', $body, $secret), $sig);
        $this->assertContains('X-Docs-Event: proposal.submitted', $headers);
        $this->assertSame('proposal.submitted', json_decode($body, true)['event']);
        $this->assertNotNull($this->db->query('SELECT last_delivered_at FROM webhooks WHERE id = ' . $wh['id'])->fetchColumn());
        // Nothing left to do on a second run.
        $this->assertSame(0, docsDispatchOutbox($this->db, $sender)['processed']);

        // Failures retry with backoff and finally fail; a throwing sender is recorded.
        $this->submit($this->agent);
        $bad = fn() => ['status' => 500, 'error' => null];
        $this->assertSame(1, docsDispatchOutbox($this->db, $bad)['retried']);
        $this->db->exec("UPDATE outbox_dispatch SET next_attempt_at = '2000-01-01T00:00:00Z' WHERE status = 'pending'");
        $boom = function (): array {
            throw new \RuntimeException('boom');
        };
        $this->assertSame(1, docsDispatchOutbox($this->db, $boom)['retried']);
        $this->assertStringContainsString('boom', (string)$this->db->query('SELECT last_error FROM webhooks WHERE id = ' . $wh['id'])->fetchColumn());
        for ($i = 0; $i < 4; $i++) {
            $this->db->exec("UPDATE outbox_dispatch SET next_attempt_at = '2000-01-01T00:00:00Z' WHERE status = 'pending'");
            $last = docsDispatchOutbox($this->db, $bad);
        }
        $this->assertSame(1, $last['failed']);
        $this->assertSame(30, docsOutboxBackoffSeconds(1));
        $this->assertSame(21600, docsOutboxBackoffSeconds(30));
        $this->assertTrue(docsWebhookMatchesEvent(['events_json' => 'garbage'], 'x.y'));
        $this->assertFalse(docsWebhookMatchesEvent(['events_json' => '[5,"a.b"]'], 'x.y'));
    }

    public function testDispatchBlocksPrivateTargetsByDefault(): void
    {
        putenv('DOCS_ALLOW_LOCAL_WEBHOOKS=1');
        $wh = docsCreateWebhook($this->admin, ['url' => 'http://127.0.0.1:9/h'], $this->db);
        putenv('DOCS_ALLOW_LOCAL_WEBHOOKS');
        $called = false;
        $r = docsDeliverToWebhook($this->db, docsRequireWebhookRow($this->db, $wh['id']), ['x' => 1], 'document.created', function () use (&$called): array {
            $called = true;
            return ['status' => 200, 'error' => null];
        });
        $this->assertFalse($called);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('Blocked', $r['error']);
    }
}
