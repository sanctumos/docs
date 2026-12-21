<?php
// Sanctum Docs - sign out. POST + CSRF clears the session and returns to the sign-in page; a GET only shows a
// confirm button (a link can never sign anyone out).
require_once __DIR__ . '/../includes/layout.php';

docsSendPageHeaders();
$user = docsCurrentUser();
if ($user === null) {
    docsRedirect('/admin/login.php');
}

$post = docsIsPost();
if ($post) {
    if (docsPostCsrfOk()) {
        docsAuditLog($user['id'], 'auth.logout', 'user', $user['id'], ['via' => 'admin_logout']);
        docsLogout();
        docsRedirect('/admin/login.php?signed_out=1', 303);
    }
    docsPageStatus(403);
}

docsRenderHeader('Sign out', 'logout', [], ['show_nav' => false, 'body_class' => 'doc-login-page']);
?>
<div class="doc-login">
  <div class="doc-card doc-login__card">
    <div class="doc-card__body">
      <h1 class="doc-login__brand">Sign out?</h1>
      <?php if ($post): ?>
        <div class="alert alert-danger doc-alert" role="alert">Your session expired. Please try again.</div>
      <?php endif; ?>
      <p class="doc-muted">Signed in as <?= docsE($user['username']) ?>.</p>
      <form method="post" action="/admin/logout.php" class="d-flex flex-wrap gap-2" data-doc-signout>
        <?= docsCsrfField() ?>
        <button type="submit" class="btn btn-primary">Sign out</button>
        <a class="btn btn-outline-secondary" href="/admin/index.php">Cancel</a>
      </form>
    </div>
  </div>
</div>
<?php docsRenderFooter(['chrome' => false]);
