<?php
// Sanctum Docs - human sign-in (site default skin, CSRF, session `sanctum_docs_session`) and the forced
// `must_change_password` step (?step=change-password). Agents cannot use this page (docsLogin() is human-only).
require_once __DIR__ . '/../includes/layout.php';

docsSendPageHeaders();
$next = docsSafeNextPath($_POST['next'] ?? $_GET['next'] ?? null);
$current = docsCurrentUser();
if ($current !== null && $current['account_type'] !== 'human') {
    docsLogout();
    $current = null;
}
$step = $current !== null && $current['must_change_password'] ? 'change-password' : 'login';

if ($current !== null && $step === 'login') {
    docsRedirect($next);
}

$error = null;
$login = '';
if (docsIsPost()) {
    if (!docsPostCsrfOk()) {
        docsPageStatus(403);
        $error = 'Your session expired. Please try again.';
    } elseif ($step === 'login') {
        $login = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        if ($login === '' || $password === '') {
            docsPageStatus(400);
            $error = 'Enter your username and password.';
        } else {
            $user = docsLogin($login, $password);
            if ($user === null) {
                docsAuditLog(null, 'auth.login_failed', 'user', null, ['login' => mb_substr($login, 0, 100), 'via' => 'admin_login']);
                docsPageStatus(401);
                $error = 'Invalid username or password.';
            } else {
                docsAuditLog($user['id'], 'auth.login', 'user', $user['id'], ['via' => 'admin_login']);
                docsRedirect($user['must_change_password']
                    ? '/admin/login.php?step=change-password&next=' . rawurlencode($next)
                    : $next, 303);
            }
        }
    } else {
        $new = (string)($_POST['new_password'] ?? '');
        if ($new !== (string)($_POST['confirm_password'] ?? '')) {
            docsPageStatus(400);
            $error = 'The new passwords do not match.';
        } elseif (docsVerifyPassword($current['username'], $new) !== null) {
            docsPageStatus(400);
            $error = 'Choose a password different from your current one.';
        } else {
            try {
                docsUpdateUser($current['id'], ['password' => $new, 'must_change_password' => false]);
                docsAuditLog($current['id'], 'user.password_change', 'user', $current['id'], ['via' => 'forced_change']);
                docsFlash('success', 'Password changed.');
                docsRedirect($next, 303);
            } catch (InvalidArgumentException $e) {
                docsPageStatus(400);
                $error = $e->getMessage();
            }
        }
    }
}

docsRenderHeader($step === 'login' ? 'Sign in' : 'Choose a new password', 'login', [], ['show_nav' => false, 'body_class' => 'doc-login-page']);
?>
<div class="doc-login">
  <div class="doc-card doc-login__card">
    <div class="doc-card__body">
      <p class="doc-login__brand"><span class="doc-brand__mark" aria-hidden="true">◆</span> Sanctum Docs</p>
<?php if ($step === 'login'): ?>
      <h1 class="h5 mb-3">Sign in</h1>
      <?php if (isset($_GET['signed_out']) && $error === null): ?>
        <div class="alert alert-success doc-alert" role="status" data-signed-out>You have been signed out.</div>
        <script>try { Object.keys(localStorage).forEach(function (k) { if (k.indexOf('doc.draft.') === 0) { localStorage.removeItem(k); } }); } catch (e) {}</script>
      <?php endif; ?>
      <?php if ($error !== null): ?>
        <div class="alert alert-danger doc-alert" role="alert" id="login-error"><?= docsE($error) ?></div>
      <?php endif; ?>
      <form method="post" action="/admin/login.php" novalidate>
        <?= docsCsrfField() ?>
        <input type="hidden" name="next" value="<?= docsE($next) ?>">
        <div class="mb-3">
          <label class="form-label" for="username">Username or email</label>
          <input class="form-control" id="username" name="username" type="text" autocomplete="username" required autofocus
                 value="<?= docsE($login) ?>"<?= $error !== null ? ' aria-describedby="login-error"' : '' ?>>
        </div>
        <div class="mb-3">
          <label class="form-label" for="password">Password</label>
          <input class="form-control" id="password" name="password" type="password" autocomplete="current-password" required>
        </div>
        <button type="submit" class="btn btn-primary w-100">Sign in</button>
      </form>
<?php else: ?>
      <h1 class="h5 mb-2">Choose a new password</h1>
      <p class="doc-muted">Signed in as <?= docsE($current['username']) ?>. Your administrator asked you to set a new password before continuing.</p>
      <?php if ($error !== null): ?>
        <div class="alert alert-danger doc-alert" role="alert" id="password-error"><?= docsE($error) ?></div>
      <?php endif; ?>
      <form method="post" action="/admin/login.php?step=change-password" novalidate>
        <?= docsCsrfField() ?>
        <input type="hidden" name="next" value="<?= docsE($next) ?>">
        <input type="text" name="username" value="<?= docsE($current['username']) ?>" autocomplete="username" hidden>
        <div class="mb-3">
          <label class="form-label" for="new_password">New password</label>
          <input class="form-control" id="new_password" name="new_password" type="password" autocomplete="new-password" minlength="8" required autofocus
                 aria-describedby="new_password_help<?= $error !== null ? ' password-error' : '' ?>">
          <div class="form-text" id="new_password_help">At least 8 characters.</div>
        </div>
        <div class="mb-3">
          <label class="form-label" for="confirm_password">Confirm new password</label>
          <input class="form-control" id="confirm_password" name="confirm_password" type="password" autocomplete="new-password" minlength="8" required>
        </div>
        <button type="submit" class="btn btn-primary w-100">Save password</button>
      </form>
      <form method="post" action="/admin/logout.php" class="mt-3 text-center" data-doc-signout>
        <?= docsCsrfField() ?>
        <button type="submit" class="btn btn-link btn-sm">Sign out</button>
      </form>
<?php endif; ?>
    </div>
  </div>
</div>
<?php docsRenderFooter(['chrome' => false]);
