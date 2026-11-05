<?php
declare(strict_types=1);

/**
 * Frame of the pages shown before anyone is logged in (log in, join a company): the asphalt panel with the
 * court drawn line by line, and the form beside it.
 */
function auth_start(string $title): void
{
    $app = app_name();
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#17201c">
<title><?= h($title) ?> - <?= h($app) ?></title>
<link rel="icon" href="<?= h(asset('img/mark.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= h(vendor_asset('bootstrap.css')) ?>">
<link rel="stylesheet" href="<?= h(vendor_asset('icons.css')) ?>">
<link rel="stylesheet" href="<?= h(asset('css/app.css')) ?>">
<link rel="stylesheet" href="<?= h(asset('css/theme.css')) ?>">
<script>window.mbReady = function (fn) { if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fn); else fn(); };</script>
</head>
<body class="login-bg">
<div class="auth-wrap">
  <div class="auth-panel">
    <div class="auth-side">
      <a class="rail-brand" href="<?= h(base_url() . '/login.php') ?>"><?= brand_mark() ?><span class="brand-words"><strong>G-SMaRT</strong><span>Multi-Business System</span></span></a>
      <div class="auth-court" aria-hidden="true">
        <svg viewBox="0 0 440 240">
          <rect class="surface-fill" x="20" y="20" width="400" height="200" rx="4"/>
          <rect class="kitchen" x="168" y="20" width="104" height="200"/>
          <rect class="line" pathLength="100" x="20" y="20" width="400" height="200"/>
          <path class="line l2" pathLength="100" d="M220 20v200"/>
          <path class="line l3" pathLength="100" d="M168 20v200M272 20v200"/>
          <path class="line l4" pathLength="100" d="M20 120h148M272 120h148"/>
          <circle class="ball" cx="330" cy="76" r="9"/>
        </svg>
      </div>
      <div class="auth-units">
        <div class="u-pb"><i class="bi bi-grid-3x2-gap"></i>Pickleball</div>
        <div class="u-cw"><i class="bi bi-droplet-half"></i>Carwash</div>
        <div class="u-cf"><i class="bi bi-cup-hot"></i>Coffee</div>
      </div>
    </div>
    <div class="auth-form">
<?php
}

function auth_end(): void
{
    ?>
      <div class="auth-foot"><span>Every log-in and action is kept in the audit trail.</span><span><?= h(date('Y')) ?> G-SMaRT Technologies Inc.</span></div>
    </div>
  </div>
</div>
<script src="<?= h(asset('js/ui.js')) ?>"></script>
</body>
</html>
<?php
}
