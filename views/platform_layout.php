<?php
declare(strict_types=1);

/**
 * Page frame of the Super Admin (platform) pages: the same look as the company pages, with the platform's
 * own menu. No company database is open on these pages.
 */

const PLATFORM_MENU = [
    'Companies' => [
        'companies' => ['Companies', 'buildings'],
        'new'       => ['New company', 'plus-square'],
        'updates'   => ['Database updates', 'database-check'],
    ],
    'Platform' => [
        'admins'    => ['Super Admins', 'shield-lock'],
        'settings'  => ['Platform settings', 'sliders'],
        'audit'     => ['Platform audit log', 'journal-text'],
        'account'   => ['My account', 'person-circle'],
    ],
];

function platform_start(string $title, array $opt = []): void
{
    $sa = Platform::admin();
    $current = (string)($GLOBALS['PLATFORM_PAGE'] ?? '');
    $app = app_name();
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#17201c">
<meta name="csrf-token" content="<?= h(csrf_token()) ?>">
<title><?= h($title) ?> - Platform - <?= h($app) ?></title>
<link rel="icon" href="<?= h(asset('img/mark.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= h(vendor_asset('bootstrap.css')) ?>">
<link rel="stylesheet" href="<?= h(vendor_asset('icons.css')) ?>">
<link rel="stylesheet" href="<?= h(asset('css/app.css')) ?>">
<link rel="stylesheet" href="<?= h(asset('css/theme.css')) ?>">
<link rel="stylesheet" href="<?= h(asset('css/ops.css')) ?>">
<script src="<?= h(asset('js/fmt.js')) ?>"></script>
<script>window.mbReady = function (fn) { if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fn); else fn(); };</script>
</head>
<body class="app platform">
<div class="shell">
  <aside class="rail offcanvas-lg offcanvas-start no-print" id="sidebar" tabindex="-1" aria-label="Platform menu">
    <div class="offcanvas-header d-lg-none"><span class="fw-semibold">Platform</span><button type="button" class="btn-close" data-bs-dismiss="offcanvas" data-bs-target="#sidebar" aria-label="Close"></button></div>
    <div class="offcanvas-body">
      <a class="rail-brand" href="<?= h(purl()) ?>"><?= brand_mark() ?><span class="brand-words"><strong>G-SMaRT</strong><span>Platform administration</span></span></a>
      <div class="rail-company"><i class="bi bi-shield-lock"></i><span>Super Admin console</span></div>
      <nav class="rail-scroll">
      <?php foreach (PLATFORM_MENU as $group => $items): ?>
        <div class="rail-section"><?= h($group) ?></div>
        <?php foreach ($items as $k => [$name, $icon]): ?>
          <a class="menu-link platform-link <?= $k === $current ? 'active' : '' ?>" href="<?= h(purl($k)) ?>"><i class="bi bi-<?= h($icon) ?>"></i><?= h($name) ?></a>
        <?php endforeach; ?>
      <?php endforeach; ?>
      </nav>
      <div class="rail-foot"><span><?= h(date('D, j M Y')) ?></span><span data-clock><?= h(date('g:i A')) ?></span></div>
    </div>
  </aside>
  <div class="stage">
  <header class="topbar no-print" data-topbar>
    <button class="tb-btn d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#sidebar" aria-label="Menu"><i class="bi bi-list"></i></button>
    <div class="crumbs"><span class="d-none d-sm-inline">Platform</span><span class="sep d-none d-sm-inline">/</span><strong><?= h($title) ?></strong></div>
    <?php if ($sa): ?>
    <div class="tb-right">
      <div class="dropdown">
        <button class="tb-user" data-bs-toggle="dropdown" aria-expanded="false"><span class="avatar"><?= h(user_initials((string)$sa['full_name'])) ?></span>
          <span class="who d-none d-md-block"><strong><?= h($sa['full_name']) ?></strong><small>Super Admin</small></span></button>
        <ul class="dropdown-menu dropdown-menu-end">
          <li><a class="dropdown-item" href="<?= h(purl('account')) ?>"><i class="bi bi-key"></i> Change password</a></li>
          <?php if (Manual::available()): ?>
          <li><a class="dropdown-item" href="<?= h(Manual::url()) ?>" target="_blank" rel="noopener"><i class="bi bi-book"></i> Accounting manual</a></li>
          <?php endif; ?>
          <li><hr class="dropdown-divider"></li>
          <li><form method="post" action="<?= h(purl('companies', ['a' => 'logout'])) ?>"><?= csrf_field() ?><button class="dropdown-item"><i class="bi bi-box-arrow-right"></i> Log out</button></form></li>
        </ul>
      </div>
    </div>
    <?php endif; ?>
  </header>
  <main class="main-area">
    <?php foreach (take_flash() as [$type, $msg]): ?>
      <div class="alert alert-<?= h($type) ?> alert-dismissible fade show no-print" role="alert"><?= h($msg) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
    <?php endforeach; ?>
    <div class="page-bar">
      <div><h1><?= h($title) ?></h1><?php if (!empty($opt['subtitle'])): ?><span class="page-sub"><?= h($opt['subtitle']) ?></span><?php endif; ?></div>
      <div class="page-actions no-print"><?= $opt['actions'] ?? '' ?><?= $sa ? Manual::helpButton(Manual::forPlatform($current)) : '' ?></div>
    </div>
    <?= form_error() ?>
<?php
}

function platform_end(): void
{
    ?>
  </main>
  </div>
</div>
<div class="toast-stack" id="toastStack" aria-live="polite"></div>
<script src="<?= h(vendor_asset('bootstrap.js')) ?>"></script>
<script src="<?= h(asset('js/app.js')) ?>"></script>
<script src="<?= h(asset('js/ui.js')) ?>"></script>
</body>
</html>
<?php
}

/** Company status in words, with a colour cue (plain text, no badge) */
function platform_status(string $status): string
{
    $t = ['active' => 'Active', 'inactive' => 'Inactive', 'provisioning' => 'Being set up', 'failed' => 'Set-up failed'][$status] ?? ucfirst($status);
    return '<span class="co-state co-' . h($status) . '">' . h($t) . '</span>';
}
