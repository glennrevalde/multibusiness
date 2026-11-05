<?php
declare(strict_types=1);

/** Layout of the public pages: the same Clubhouse look as the system, a slim top bar and the company's details at the foot. */

function pub_start(string $title, string $active = ''): void
{
    $company = Settings::get('company_name');
    $cust = PublicSite::customer();
    $nav = [];
    if (MB::enabled('pb') && MB::setting('online_booking') === '1' && (int)(MB::biz('pb')['online_enabled'] ?? 0)) {
        $nav['book'] = ['Book a court', 'book.php', 'grid-3x3'];
    }
    if (MB::enabled('cf') && MB::setting('online_ordering') === '1' && (int)(MB::biz('cf')['online_enabled'] ?? 0)) {
        $nav['order'] = ['Order coffee', 'order.php', 'cup-hot'];
    }
    $nav['track'] = ['Track', 'track.php', 'geo-alt'];
    $nav['portal'] = [$cust ? 'My account' : 'Sign in', 'portal.php', 'person'];
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#17201c">
<meta name="csrf-token" content="<?= h(csrf_token()) ?>">
<title><?= h($title) ?> - <?= h($company) ?></title>
<link rel="icon" href="<?= h(asset('img/mark.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= h(vendor_asset('bootstrap.css')) ?>">
<link rel="stylesheet" href="<?= h(vendor_asset('icons.css')) ?>">
<link rel="stylesheet" href="<?= h(asset('css/theme.css')) ?>">
<link rel="stylesheet" href="<?= h(asset('css/ops.css')) ?>">
<script>window.mbReady = function (fn) { if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fn); else fn(); };</script>
</head>
<body class="pub">
<header class="pub-bar">
  <div class="pub-wrap">
    <a class="pub-brand" href="<?= h(PublicSite::url(array_key_first($nav) === 'book' ? 'book.php' : 'order.php')) ?>"><?= brand_mark() ?><span><strong><?= h($company) ?></strong><small>Courts, carwash and coffee</small></span></a>
    <nav class="pub-nav" aria-label="Main">
      <?php foreach ($nav as $k => [$label, $file, $icon]): ?><a class="<?= $k === $active ? 'on' : '' ?>" href="<?= h(PublicSite::url($file)) ?>"><i class="bi bi-<?= h($icon) ?>"></i><span><?= h($label) ?></span></a><?php endforeach; ?>
    </nav>
  </div>
</header>
<main class="pub-wrap pub-main">
  <?php foreach (take_flash() as [$type, $msg]): ?><div class="alert alert-<?= h($type) ?> alert-dismissible fade show" role="alert"><?= h($msg) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endforeach; ?>
  <?php if (!empty($GLOBALS['FORM_ERROR'])): ?><div class="alert alert-danger" role="alert"><?= h($GLOBALS['FORM_ERROR']) ?></div><?php endif; ?>
    <?php
}

function pub_end(): void
{
    $b = DB::row('SELECT * FROM mb_branches WHERE is_active = 1 ORDER BY id LIMIT 1');
    ?>
</main>
<footer class="pub-foot"><div class="pub-wrap">
  <div><strong><?= h(Settings::get('company_name')) ?></strong><br><?= h($b['address'] ?? Settings::get('company_address')) ?></div>
  <div><?= h($b['phone'] ?? '') ?><?php if ($b): ?><br>Open <?= h(date('g:i A', strtotime($b['open_time'])) . ' to ' . date('g:i A', strtotime($b['close_time']))) ?> daily<?php endif; ?></div>
  <div class="small">Your details are used only for your bookings and orders (Data Privacy Act of 2012).</div>
</div></footer>
<script src="<?= h(vendor_asset('bootstrap.js')) ?>"></script>
<script src="<?= h(asset('js/ui.js')) ?>"></script>
</body>
</html>
<?php
}
