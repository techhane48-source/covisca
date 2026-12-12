<?php
declare(strict_types=1);

/*
 * covisca — şifre sıfırlama ekranları.
 *   /sifremi-unuttum : talep formu (hesabın varlığını sızdırmaz)
 *   /sifre-sifirla   : token ile yeni şifre belirleme (bağlantı açmak şifreyi değiştirmez)
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/verify.php';
require_once __DIR__ . '/../../lib/mail_events.php';

/** Ortak kabuk. */
function app_password_shell_start(string $title, string $sideNote): void {
    header('Content-Type: text/html; charset=utf-8');
    ?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= view_e($title) ?> · covisca</title>
<link rel="icon" href="/assets/brand/favicon.svg" type="image/svg+xml">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/tokens.css?v=<?= (int)@filemtime(__DIR__ . '/../../public/assets/tokens.css') ?>">
<link rel="stylesheet" href="/assets/app.css?v=<?= (int)@filemtime(__DIR__ . '/../../public/assets/app.css') ?>">
</head>
<body>
<div class="auth-wrap">
  <div class="auth-card">
    <aside class="auth-side">
      <div>
        <div class="brand-name">covisca</div>
        <p style="margin-top:8px">Hesap güvenliği</p>
      </div>
      <div style="display:grid;gap:10px">
        <span class="badge">Tek kullanımlık bağlantı</span>
        <span class="badge">30 dakika geçerli</span>
        <span class="badge">Tüm oturumlar kapatılır</span>
      </div>
      <p class="small" style="color:#A2938F"><?= view_e($sideNote) ?></p>
    </aside>

    <div class="auth-form">
<?php
}

function app_password_shell_end(): void {
    ?>
      <p class="small muted" style="margin-top:16px">
        <a style="color:var(--primary-dark);font-weight:600" href="/giris">Giriş ekranına dön</a>
      </p>
    </div>
  </div>
</div>
</body>
</html>
<?php
}

/** /sifremi-unuttum */
function app_forgot_page(PDO $db): void {
    // CSRF çerezi HTML çıktısından ÖNCE kurulmalı.
    covisca_session_start();

    $error = '';
    $done = false;
    $email = '';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            $error = 'Oturum doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.';
        } else {
            $email = trim((string)($_POST['email'] ?? ''));
            $req = reset_request($db, $email, verify_client_ip());
            if (!empty($req['mail'])) {
                $m = $req['mail'];
                mail_event_password_reset($db, (int)$m['user_id'], (string)$m['email'], (string)$m['token']);
            }
            // Hesap var/yok farkı sızdırılmaz.
            $done = true;
        }
    }

    app_password_shell_start('Şifremi unuttum', 'Şifrenizi unuttuysanız e-posta adresinize tek kullanımlık bir bağlantı göndeririz.');

    if ($done): ?>
      <h2 style="margin:0 0 6px">Bağlantı gönderildi</h2>
      <p class="small muted" style="margin:0 0 16px">
        Bu adres kayıtlıysa şifre sıfırlama bağlantısı e-posta ile gönderildi. Gelen kutunuzu ve spam klasörünü kontrol edin.
      </p>
      <div class="alert" style="margin-bottom:16px">Bağlantı 30 dakika geçerlidir ve yalnızca bir kez kullanılabilir.</div>
    <?php else: ?>
      <h2 style="margin:0 0 6px">Şifre sıfırlama</h2>
      <p class="small muted" style="margin:0 0 16px">Kayıtlı e-posta adresinizi girin.</p>
      <?php if ($error !== ''): ?>
        <div class="alert bad" style="margin-bottom:16px"><?= view_e($error) ?></div>
      <?php endif; ?>
      <form method="post" action="/sifremi-unuttum">
        <?= csrf_field() ?>
        <div class="field">
          <label for="email">E-posta</label>
          <input class="input" id="email" name="email" type="email" autocomplete="email" required value="<?= view_e($email) ?>">
        </div>
        <button class="btn" type="submit" style="width:100%">Sıfırlama bağlantısı gönder</button>
      </form>
    <?php endif;

    app_password_shell_end();
}

/** /sifre-sifirla?token=... */
function app_reset_page(PDO $db): void {
    // CSRF çerezi HTML çıktısından ÖNCE kurulmalı.
    covisca_session_start();

    $token = (string)($_POST['token'] ?? $_GET['token'] ?? '');
    $error = '';
    $row = reset_find($db, $token);

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            $error = 'Oturum doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.';
        } else {
            $pw1 = (string)($_POST['password'] ?? '');
            $pw2 = (string)($_POST['password2'] ?? '');
            if ($pw1 !== $pw2) {
                $error = 'Şifreler eşleşmiyor.';
            } else {
                $r = reset_apply($db, $token, $pw1);
                if (!empty($r['ok'])) {
                    // Eski oturum varsa kapat.
                    covisca_logout();
                    header('Location: /giris?cikti=1');
                    exit;
                }
                $error = (string)($r['error'] ?? 'Şifre güncellenemedi.');
                $row = reset_find($db, $token);
            }
        }
    }

    app_password_shell_start('Yeni şifre', 'Şifre sıfırlama bağlantısı tek kullanımlıktır ve 30 dakika sonra geçersiz olur.');

    if ($row === null): ?>
      <h2 style="margin:0 0 6px">Bağlantı geçersiz</h2>
      <p class="small muted" style="margin:0 0 16px">
        Bu bağlantı kullanılmış veya süresi dolmuş olabilir. Yeni bir sıfırlama talebi oluşturun.
      </p>
      <a class="btn" href="/sifremi-unuttum" style="width:100%;text-align:center">Yeni bağlantı iste</a>
    <?php else: ?>
      <h2 style="margin:0 0 6px">Yeni şifre belirleyin</h2>
      <p class="small muted" style="margin:0 0 16px"><strong><?= view_e($row['email']) ?></strong> hesabı için.</p>
      <?php if ($error !== ''): ?>
        <div class="alert bad" style="margin-bottom:16px"><?= view_e($error) ?></div>
      <?php endif; ?>
      <form method="post" action="/sifre-sifirla">
        <?= csrf_field() ?>
        <input type="hidden" name="token" value="<?= view_e($token) ?>">
        <div class="field">
          <label for="password">Yeni şifre</label>
          <input class="input" id="password" name="password" type="password" autocomplete="new-password" minlength="8" required>
          <div class="hint">En az 8 karakter.</div>
        </div>
        <div class="field">
          <label for="password2">Yeni şifre (tekrar)</label>
          <input class="input" id="password2" name="password2" type="password" autocomplete="new-password" minlength="8" required>
        </div>
        <button class="btn" type="submit" style="width:100%">Şifreyi güncelle</button>
      </form>
    <?php endif;

    app_password_shell_end();
}
