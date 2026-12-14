<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/view.php';

function app_brand_link(): void {
    ?>
<link rel="stylesheet" href="/assets/brand.css?v=<?= (int)filemtime(__DIR__ . '/../public/assets/brand.css') ?>">
    <?php
}

function app_brand_auth_identity(string $title, string $description): void {
    ?>
    <aside class="auth-side brand-auth-identity">
      <a class="brand-auth-logo" href="/" aria-label="Covisca ana sayfa">
        <img src="/assets/brand/covisca-logo-koyu-zemin.svg" alt="Covisca">
      </a>
      <div class="brand-auth-copy">
        <h2><?= view_e($title) ?></h2>
        <p><?= view_e($description) ?></p>
      </div>
    </aside>
    <?php
}

function app_brand_state(string $title, string $description, string $href = '', string $label = ''): void {
    ?>
<!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= view_e($title) ?> · Covisca</title>
<link rel="icon" href="/assets/brand/favicon.svg" type="image/svg+xml">
<?php app_brand_link(); ?>
</head>
<body class="brand-state">
  <main>
    <img src="/assets/brand/covisca-logo-koyu-zemin.svg" alt="Covisca">
    <h1><?= view_e($title) ?></h1>
    <p><?= view_e($description) ?></p>
    <?php if ($href !== ''): ?><a href="<?= view_e($href) ?>"><?= view_e($label) ?></a><?php endif; ?>
  </main>
</body>
</html>
    <?php
}
