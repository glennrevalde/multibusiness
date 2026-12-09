<?php
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/views/layout.php';

// already logged in: into a company, or (several companies) on the platform pages as a Super Admin
if (!DB::isBlocked() && Auth::user()) {
    redirect(url('home.dashboard'));
}
if (Tenant::isMulti() && !Tenant::id() && Platform::admin()) {
    redirect(purl());
}

$error = '';
if (is_post()) {
    verify_csrf();
    // which company (or the platform) the username belongs to is decided on the server: app/Login.php
    [$ok, $error, $to] = Login::attempt((string)p('username'), (string)($_POST['password'] ?? ''));
    if ($ok) {
        redirect($to);
    }
}
$multi = Tenant::isMulti();
require __DIR__ . '/views/auth_layout.php';
auth_start('Log in');
?>
      <h1>Good to see you po</h1>
      <p class="lede"><?= $multi ? 'Log in with your username. The system opens your own company.' : 'Log in to ' . h(Settings::get('company_name')) . '.' ?></p>
      <?php foreach (take_flash() as [$type, $msg]): ?>
        <div class="alert alert-<?= h($type) ?> py-2"><?= h($msg) ?></div>
      <?php endforeach; ?>
      <?php if ($error): ?><div class="alert alert-danger py-2"><?= h($error) ?></div><?php endif; ?>
      <form method="post" autocomplete="off">
        <?= csrf_field() ?>
        <div class="mb-3"><label class="form-label" for="lUser">Username</label>
          <input class="form-control" id="lUser" name="username" value="<?= h(p('username')) ?>" required autofocus autocapitalize="none" spellcheck="false"></div>
        <div class="mb-4"><label class="form-label" for="lPw">Password</label>
          <div class="pw-wrap"><input class="form-control" id="lPw" type="password" name="password" required autocomplete="current-password">
            <button class="pw-toggle" type="button" aria-label="Show password"><i class="bi bi-eye"></i></button></div></div>
        <button class="btn btn-primary w-100"><i class="bi bi-box-arrow-in-right"></i> Log in</button>
      </form>
      <div class="d-flex flex-wrap justify-content-between gap-2 mt-3 small">
        <?php if ($multi): ?><span>New employee? <a href="<?= h(base_url() . '/register.php') ?>">Join with your Company Code</a></span><?php endif; ?>
        <span><a href="<?= h(base_url() . '/book.php') ?>">Book a court</a> or <a href="<?= h(base_url() . '/order.php') ?>">order coffee</a></span>
      </div>
<?php
auth_end();
