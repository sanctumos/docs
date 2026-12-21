<?php
// Sanctum Docs - Settings (VISUAL-SPEC §9). Tabs are real links: Appearance (default) · Share Links · Webhooks.
// There is no Import/Export tab and no export defaults. Each tab has at most one primary button per card.
// Share links and webhooks go through the same helpers as the JSON API (sharing.php, outbox.php).
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/outbox.php';

$user = docsRequirePage();
$isAdmin = docsUserIsAdmin($user);
$db = docsGetDb();

$tab = (string)($_GET['tab'] ?? 'appearance');
if (!in_array($tab, array_column(docsSettingsTabs(), 'key'), true)) {
    $tab = 'appearance';
}

// ------------------------------------------------------------------ POST actions (PRG)
if (docsIsPost()) {
    $action = (string)($_POST['action'] ?? '');
    $back = match ($action) {
        'save_share_accent', 'revoke_share' => 'share',
        'create_webhook', 'toggle_webhook', 'delete_webhook', 'test_webhook' => 'webhooks',
        default => 'appearance',
    };
    if (!docsPostCsrfOk()) {
        docsFlash('danger', 'Your session expired. Please try again.');
        docsRedirect('/admin/settings.php?tab=' . $back, 303);
    }
    $requireAdmin = static function () use ($isAdmin): void {
        if (!$isAdmin) {
            throw new InvalidArgumentException('Only administrators can change this setting.');
        }
    };
    try {
        switch ($action) {
            case 'save_skin':
                $slug = docsSaveUserSkin($user['id'], (string)($_POST['skin_slug'] ?? ''), $db);
                docsAuditLog($user['id'], 'user.skin_update', 'user', $user['id'], ['skin_slug' => $slug], null, $db);
                docsFlash('success', $slug === null ? 'Using the site default skin.' : 'Skin set to ' . docsSkinLabel($slug) . '.');
                break;

            case 'save_default_skin':
                $requireAdmin();
                $slug = docsSetDefaultSkin((string)($_POST['default_skin_slug'] ?? ''), $db);
                docsAuditLog($user['id'], 'settings.update', 'app_setting', null, ['key' => 'default_skin_slug', 'value' => $slug], null, $db);
                docsFlash('success', 'Site default skin set to ' . docsSkinLabel($slug) . '.');
                break;

            case 'save_share_accent':
                $requireAdmin();
                $raw = (string)($_POST['share_accent'] ?? '');
                try {
                    $accent = docsSetShareAccent($raw, $db);
                } catch (InvalidArgumentException $e) {
                    $_SESSION['docs_field_errors'] = ['share_accent' => $e->getMessage()];
                    $_SESSION['docs_field_values'] = ['share_accent' => $raw];
                    docsRedirect('/admin/settings.php?tab=share', 303);
                }
                docsAuditLog($user['id'], 'settings.update', 'app_setting', null, ['key' => 'share_accent', 'value' => $accent], null, $db);
                docsFlash('success', 'Public page accent saved.');
                break;

            case 'revoke_share':
                $res = docsRevokeShare($db, $user, (int)($_POST['document_id'] ?? 0));
                docsFlash('success', $res['revoked'] ? 'Share link turned off.' : 'That link was already off.');
                break;

            case 'create_webhook':
                $events = array_values(array_filter((array)($_POST['events'] ?? []), 'is_string'));
                $hook = docsCreateWebhook($user, [
                    'name' => (string)($_POST['name'] ?? ''),
                    'url' => (string)($_POST['url'] ?? ''),
                    'events' => $events === [] ? ['*'] : $events,
                ], $db);
                // The signing secret is shown exactly once, on the next page view.
                $_SESSION['docs_webhook_secret'] = ['id' => $hook['id'], 'secret' => $hook['secret']];
                docsFlash('success', 'Webhook added.');
                break;

            case 'toggle_webhook':
                $active = !empty($_POST['is_active']);
                docsUpdateWebhook($user, (int)($_POST['webhook_id'] ?? 0), ['is_active' => $active], $db);
                docsFlash('success', $active ? 'Webhook enabled.' : 'Webhook paused.');
                break;

            case 'test_webhook':
                docsOutboxRequireAdmin($user);
                $row = docsRequireWebhookRow($db, (int)($_POST['webhook_id'] ?? 0));
                $sender = $GLOBALS['__docs_http_sender'] ?? 'docsDefaultHttpSender';
                $res = docsDeliverToWebhook($db, $row, [
                    'event' => 'webhook.test', 'test' => true, 'webhook_id' => (int)$row['id'], 'sent_at' => docsUtcNow(),
                ], 'webhook.test', $sender);
                docsAuditLog($user['id'], 'webhook.test', 'webhook', (int)$row['id'], ['status' => $res['status']], null, $db);
                docsFlash($res['ok'] ? 'success' : 'danger', $res['ok']
                    ? 'Test delivered (HTTP ' . $res['status'] . ').'
                    : 'Test failed: ' . ($res['error'] ?? 'HTTP ' . $res['status']) . '.');
                break;

            case 'delete_webhook':
                docsDeleteWebhook($user, (int)($_POST['webhook_id'] ?? 0), $db);
                docsFlash('success', 'Webhook deleted.');
                break;

            default:
                throw new InvalidArgumentException('Unknown action.');
        }
    } catch (DocsDomainException | InvalidArgumentException $e) {
        docsFlash('danger', $e->getMessage());
    }
    docsRedirect('/admin/settings.php?tab=' . $back, 303);
}

// ------------------------------------------------------------------ view data
$siteDefault = docsGetDefaultSkin($db);
$ownSkin = docsSkinNormalizeSlug($user['skin_slug'] ?? null);
$fieldErrors = is_array($_SESSION['docs_field_errors'] ?? null) ? $_SESSION['docs_field_errors'] : [];
$fieldValues = is_array($_SESSION['docs_field_values'] ?? null) ? $_SESSION['docs_field_values'] : [];
$newSecret = is_array($_SESSION['docs_webhook_secret'] ?? null) ? $_SESSION['docs_webhook_secret'] : null;
unset($_SESSION['docs_field_errors'], $_SESSION['docs_field_values'], $_SESSION['docs_webhook_secret']);

/** Inline --doc-* declarations from a skin file, so its preview renders in that skin's real palette. */
$previewStyle = static function (string $slug): string {
    $decls = [];
    foreach (docsSkinTokens($slug) as $name => $value) {
        $decls[] = '--' . $name . ':' . $value;
    }
    return implode(';', $decls);
};

$shares = $tab === 'share' ? docsListShares($db) : [];
$shareAccent = docsShareAccent($db);
$webhooks = $tab === 'webhooks' && $isAdmin ? docsListWebhooks($user, $db) : [];
$webhookEvents = DOCS_OUTBOX_EVENTS;

docsRenderHeader('Settings', 'settings', $user, ['context' => ['page' => 'settings'], 'db' => $db]);
?>
<div class="doc-page">
  <div class="page-header">
    <div>
      <h1 class="page-header__title">Settings</h1>
      <p class="page-header__subtitle">Appearance, share links and webhooks.</p>
    </div>
  </div>
  <?php docsRenderSettingsTabs($tab); ?>

<?php if ($tab === 'appearance'): ?>
  <section class="doc-card mb-4" aria-labelledby="skin-heading" id="settings-appearance">
    <div class="doc-card__body">
      <h2 class="doc-section-title" id="skin-heading">Your skin</h2>
      <form method="post" action="/admin/settings.php?tab=appearance">
        <?= docsCsrfField() ?>
        <input type="hidden" name="action" value="save_skin">
        <div class="doc-skin-grid mb-3" role="radiogroup" aria-labelledby="skin-heading">
          <?php foreach (docsSkinCatalog() as $slug => $skin): ?>
          <label class="doc-skin-card" data-skin-card="<?= docsE($slug) ?>">
            <span class="doc-skin-card__head">
              <input class="form-check-input mt-0" type="radio" name="skin_slug" value="<?= docsE($slug) ?>"<?= $ownSkin === $slug ? ' checked' : '' ?>>
              <span class="doc-skin-card__name"><?= docsE($skin['label']) ?></span>
            </span>
            <span class="doc-skin-card__desc"><?= docsE($skin['description']) ?></span>
            <span class="doc-skin-preview" data-skin-preview="<?= docsE($slug) ?>" style="<?= docsE($previewStyle($slug)) ?>" aria-hidden="true">
              <span class="doc-skin-preview__row"><span>▤</span><span>Handbook</span></span>
              <span class="doc-body-sample">Page the primary on-call before you escalate.</span>
              <span class="doc-mono-sample">## Paging</span>
              <span class="doc-diff">
                <span class="doc-diff__line" data-op="add">Rotation lives in Calendar.</span>
                <span class="doc-diff__line" data-op="del">Rotation lives in the wiki.</span>
              </span>
            </span>
          </label>
          <?php endforeach; ?>
        </div>
        <div class="form-check mb-3">
          <input class="form-check-input" type="radio" name="skin_slug" value="" id="skin-default"<?= $ownSkin === null ? ' checked' : '' ?>>
          <label class="form-check-label" for="skin-default">Use the site default (<?= docsE(docsSkinLabel($siteDefault)) ?>)</label>
        </div>
        <button type="submit" class="btn btn-primary">Save</button>
        <?php if ($isAdmin): ?>
          <span class="form-text ms-2">Admins can preview any skin with <code>?preview_skin=</code>; previews are never saved.</span>
        <?php endif; ?>
      </form>
    </div>
  </section>

  <?php if ($isAdmin): ?>
  <section class="doc-card mb-4" aria-labelledby="site-heading" id="settings-site-default">
    <div class="doc-card__body">
      <h2 class="doc-section-title" id="site-heading">Site default skin</h2>
      <form method="post" action="/admin/settings.php?tab=appearance" class="row g-2 align-items-end">
        <?= docsCsrfField() ?>
        <input type="hidden" name="action" value="save_default_skin">
        <div class="col-sm-6 col-lg-4">
          <label class="form-label" for="default_skin_slug">Used for sign-in and anyone without their own skin</label>
          <select class="form-select" id="default_skin_slug" name="default_skin_slug">
            <?php foreach (docsSkinCatalog() as $slug => $skin): ?>
              <option value="<?= docsE($slug) ?>"<?= $slug === $siteDefault ? ' selected' : '' ?>><?= docsE($skin['label']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Save default</button></div>
      </form>
    </div>
  </section>
  <?php endif; ?>

<?php elseif ($tab === 'share'): ?>
  <section class="doc-card mb-4" aria-labelledby="share-heading" id="settings-share">
    <div class="doc-card__body">
      <h2 class="doc-section-title" id="share-heading">Active share links</h2>
      <?php if ($shares === []): ?>
        <p class="doc-muted mb-0" data-empty="share">No active share links. Create one from a document's <strong>Share</strong> button.</p>
      <?php else: ?>
      <div class="doc-table-wrap">
        <table class="table doc-table" id="share-links">
          <thead><tr><th scope="col">Document</th><th scope="col" class="doc-col-date">Expires</th><th scope="col" class="doc-col-actions"><span class="visually-hidden">Actions</span></th></tr></thead>
          <tbody>
          <?php foreach ($shares as $s): ?>
            <tr data-share-doc-id="<?= (int)$s['document_id'] ?>">
              <td><a href="/admin/doc.php?id=<?= (int)$s['document_id'] ?>"><?= docsE($s['title'] !== '' ? $s['title'] : 'Untitled') ?></a></td>
              <td class="doc-col-date"><?= $s['share_expires_at'] === null ? 'Never' : docsE(docsShortDate($s['share_expires_at'])) ?></td>
              <td class="doc-col-actions">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-copy-link="<?= docsE($s['share_url']) ?>">Copy link</button>
                <form method="post" action="/admin/settings.php?tab=share" class="doc-inline-form" data-confirm="Turn off this share link? Anyone with the link will see “This link isn't available.”" data-confirm-label="Turn off">
                  <?= docsCsrfField() ?>
                  <input type="hidden" name="action" value="revoke_share">
                  <input type="hidden" name="document_id" value="<?= (int)$s['document_id'] ?>">
                  <button type="submit" class="btn btn-sm btn-link">Turn off</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
  </section>

  <section class="doc-card mb-4" aria-labelledby="accent-heading" id="settings-share-accent">
    <div class="doc-card__body">
      <h2 class="doc-section-title" id="accent-heading">Public page accent</h2>
      <?php if ($isAdmin): ?>
      <form method="post" action="/admin/settings.php?tab=share" novalidate>
        <?= docsCsrfField() ?>
        <input type="hidden" name="action" value="save_share_accent">
        <label class="form-label" for="share_accent">Link and button colour on <code>/share.php</code></label>
        <div class="doc-accent-row">
          <input type="color" class="form-control form-control-color<?= isset($fieldErrors['share_accent']) ? ' is-invalid' : '' ?>" id="share_accent" name="share_accent"
                 value="<?= docsE(docsNormalizeHex((string)($fieldValues['share_accent'] ?? '')) ?? $shareAccent) ?>"
                 aria-describedby="share_accent_help<?= isset($fieldErrors['share_accent']) ? ' share_accent_error' : '' ?>"
                 <?= isset($fieldErrors['share_accent']) ? 'aria-invalid="true"' : '' ?>>
          <span class="doc-share-preview" style="--share-accent:<?= docsE($shareAccent) ?>;--share-on-accent:#ffffff">Download .md</span>
          <span class="form-text">Current <?= docsE($shareAccent) ?> · <?= number_format(floor(docsContrastRatio($shareAccent, '#ffffff') * 100) / 100, 2) ?>:1 on white</span>
          <button type="submit" class="btn btn-primary">Save</button>
        </div>
        <?php if (isset($fieldErrors['share_accent'])): ?>
          <div class="doc-field-error mt-1" id="share_accent_error" role="alert"><?= docsE($fieldErrors['share_accent']) ?></div>
        <?php endif; ?>
        <div class="form-text" id="share_accent_help">Default <code>#0047ff</code>. Needs at least 4.5:1 contrast against white.</div>
      </form>
      <?php else: ?>
        <p class="doc-muted mb-0">Shared pages use <code><?= docsE($shareAccent) ?></code>. Only administrators can change it.</p>
      <?php endif; ?>
    </div>
  </section>

<?php else: ?>
  <?php if (!$isAdmin): ?>
  <section class="doc-card mb-4" id="settings-webhooks"><div class="doc-card__body">
    <p class="doc-muted mb-0">Only administrators can manage webhooks.</p>
  </div></section>
  <?php else: ?>
  <?php if ($newSecret !== null): ?>
    <div class="alert alert-warning doc-alert" role="status" id="webhook-secret">
      <strong>Signing secret for webhook #<?= (int)$newSecret['id'] ?>.</strong> Copy it now; it is shown only once.
      <code class="doc-secret mt-2"><?= docsE($newSecret['secret']) ?></code>
    </div>
  <?php endif; ?>
  <section class="doc-card mb-4" aria-labelledby="hooks-heading" id="settings-webhooks">
    <div class="doc-card__body">
      <h2 class="doc-section-title" id="hooks-heading">Endpoints</h2>
      <?php if ($webhooks === []): ?>
        <p class="doc-muted" data-empty="webhooks">No webhooks yet.</p>
      <?php else: ?>
      <div class="doc-table-wrap mb-3">
        <table class="table doc-table" id="webhook-list">
          <thead><tr><th scope="col">URL</th><th scope="col" class="doc-col-hide-sm">Events</th><th scope="col" style="width:5rem">Active</th><th scope="col" style="width:10rem">Last delivery</th><th scope="col" style="width:11rem"><span class="visually-hidden">Actions</span></th></tr></thead>
          <tbody>
          <?php foreach ($webhooks as $h):
              $code = $h['last_status_code'];
              $state = $h['last_error'] !== null ? 'error' : ($h['last_delivered_at'] === null ? 'none' : 'ok');
          ?>
            <tr data-webhook-id="<?= (int)$h['id'] ?>">
              <td><strong><?= docsE($h['name']) ?></strong><br><span class="doc-path"><?= docsE($h['url']) ?></span></td>
              <td class="doc-col-hide-sm"><code><?= docsE(implode(', ', $h['events'])) ?></code></td>
              <td>
                <form method="post" action="/admin/settings.php?tab=webhooks" class="form-check form-switch m-0">
                  <?= docsCsrfField() ?>
                  <input type="hidden" name="action" value="toggle_webhook">
                  <input type="hidden" name="webhook_id" value="<?= (int)$h['id'] ?>">
                  <input class="form-check-input" type="checkbox" role="switch" name="is_active" value="1" id="hook-active-<?= (int)$h['id'] ?>"
                         <?= $h['is_active'] ? 'checked' : '' ?> data-autosubmit>
                  <label class="form-check-label visually-hidden" for="hook-active-<?= (int)$h['id'] ?>">Active</label>
                  <noscript><button type="submit" class="btn btn-sm btn-link">Apply</button></noscript>
                </form>
              </td>
              <td>
                <span class="doc-status-pill" data-state="<?= $state ?>"<?= $h['last_error'] !== null ? ' title="' . docsE($h['last_error']) . '"' : '' ?>>
                  <?= $state === 'none' ? 'Never' : ($state === 'error' ? 'Failed · ' . ($code ?: '—') : docsE(docsShortDate($h['last_delivered_at'])) . ' · ' . ($code ?? '—')) ?>
                </span>
              </td>
              <td class="text-nowrap">
                <form method="post" action="/admin/settings.php?tab=webhooks" class="doc-inline-form">
                  <?= docsCsrfField() ?>
                  <input type="hidden" name="action" value="test_webhook">
                  <input type="hidden" name="webhook_id" value="<?= (int)$h['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-outline-secondary">Send test</button>
                </form>
                <form method="post" action="/admin/settings.php?tab=webhooks" class="doc-inline-form" data-confirm="Delete this webhook? Deliveries stop immediately." data-confirm-label="Delete">
                  <?= docsCsrfField() ?>
                  <input type="hidden" name="action" value="delete_webhook">
                  <input type="hidden" name="webhook_id" value="<?= (int)$h['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-link">Delete</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>

      <h3 class="h6 mt-3">Add an endpoint</h3>
      <form method="post" action="/admin/settings.php?tab=webhooks" class="row g-3" id="webhook-create">
        <?= docsCsrfField() ?>
        <input type="hidden" name="action" value="create_webhook">
        <div class="col-md-4">
          <label class="form-label" for="hook-name">Name</label>
          <input class="form-control" id="hook-name" name="name" type="text" maxlength="100" placeholder="Optional">
        </div>
        <div class="col-md-8">
          <label class="form-label" for="hook-url">URL</label>
          <input class="form-control" id="hook-url" name="url" type="url" required placeholder="https://example.com/hooks/docs">
        </div>
        <fieldset class="col-12">
          <legend class="form-label fs-6">Events</legend>
          <div class="doc-events">
            <?php foreach ($webhookEvents as $i => $ev): ?>
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="events[]" value="<?= docsE($ev) ?>" id="hook-ev-<?= $i ?>" checked>
              <label class="form-check-label" for="hook-ev-<?= $i ?>"><code><?= docsE($ev) ?></code></label>
            </div>
            <?php endforeach; ?>
          </div>
        </fieldset>
        <div class="col-12"><button type="submit" class="btn btn-primary">Save</button></div>
      </form>
    </div>
  </section>
  <?php endif; ?>
<?php endif; ?>
</div>
<?php docsRenderFooter();
