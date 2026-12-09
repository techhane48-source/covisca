<?php
declare(strict_types=1);

/*
 * covisca — giriş / kayıt ekranı.
 * POST: action=login|register. Başarıda /panel'e yönlendirir.
 */

require_once __DIR__ . '/../layout.php';

function app_login_page(PDO $db): void {
    $mode = (($_GET['kayit'] ?? '') === '1') ? 'register' : 'login';
    $error = '';
    $email = '';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $mode = (($_POST['action'] ?? 'login') === 'register') ? 'register' : 'login';
        $email = trim((string)($_POST['email'] ?? ''));
        $password = (string)($_POST['password'] ?? '');

        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            $error = 'Oturum doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.';
        } else {
            $r = $mode === 'register'
                ? handle_register($db, ['email' => $email, 'password' => $password])
                : handle_login($db, ['email' => $email, 'password' => $password]);

            if (!empty($r['ok'])) {
                covisca_login_user((int)$r['id']);
                header('Location: /panel');
                exit;
            }
            $error = (string)($r['error'] ?? 'Giriş yapılamadı.');
        }
    }

    header('Content-Type: text/html; charset=utf-8');
    ?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $mode === 'register' ? 'Kayıt' : 'Giriş' ?> · covisca</title>
<link rel="stylesheet" href="/assets/app.css">
</head>
<body>
<div class="auth-wrap">
  <div class="auth-card">
    <aside class="auth-side">
      <div>
        <div class="brand-name">covisca</div>
        <p style="margin-top:8px">Trendyol ve Hepsiburada satıcıları için gerçek net kâr.</p>
      </div>
      <div style="display:grid;gap:10px">
        <span class="badge">Komisyon · Kargo · Net KDV · Stopaj</span>
        <span class="badge">Sipariş ve ürün bazında kârlılık</span>
        <span class="badge">Saatlik otomatik senkron</span>
      </div>
      <p class="small" style="color:#A2938F">melontik ile birebir aynı hesap motoru.</p>
    </aside>

    <div class="auth-form">
      <div class="auth-tabs">
        <a class="auth-tab<?= $mode === 'login' ? ' is-active' : '' ?>" href="/giris">Giriş</a>
        <a class="auth-tab<?= $mode === 'register' ? ' is-active' : '' ?>" href="/giris?kayit=1">Kayıt</a>
      </div>

      <?php if ($error !== ''): ?>
        <div class="alert bad" style="margin-bottom:16px"><?= view_e($error) ?></div>
      <?php endif; ?>

      <form method="post" action="<?= $mode === 'register' ? '/giris?kayit=1' : '/giris' ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= $mode === 'register' ? 'register' : 'login' ?>">
        <div class="field">
          <label for="email">E-posta</label>
          <input class="input" id="email" name="email" type="email" autocomplete="email" required value="<?= view_e($email) ?>">
        </div>
        <div class="field">
          <label for="password">Parola</label>
          <input class="input" id="password" name="password" type="password"
                 autocomplete="<?= $mode === 'register' ? 'new-password' : 'current-password' ?>" required>
          <?php if ($mode === 'register'): ?><div class="hint">En az 8 karakter.</div><?php endif; ?>
        </div>
        <button class="btn" type="submit" style="width:100%">
          <?= $mode === 'register' ? 'Hesap oluştur' : 'Giriş yap' ?>
        </button>
      </form>

      <p class="small muted" style="margin-top:16px">
        <?= $mode === 'register' ? 'Hesabın var mı?' : 'Hesabın yok mu?' ?>
        <a style="color:var(--primary-dark);font-weight:600" href="<?= $mode === 'register' ? '/giris' : '/giris?kayit=1' ?>">
          <?= $mode === 'register' ? 'Giriş yap' : 'Kayıt ol' ?>
        </a>
      </p>
    </div>
  </div>
</div>
</body>
</html>
<?php
}
