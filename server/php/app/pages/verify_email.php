<?php
declare(strict_types=1);

/*
 * covisca — e-posta doğrulama ekranı (/dogrula).
 * Hesap doğrulanmadan panele erişim kapalıdır.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/verify.php';
require_once __DIR__ . '/../../lib/mail_events.php';

function app_verify_page(PDO $db): void {
    $uid = covisca_current_user();
    if ($uid === null) {
        header('Location: /giris');
        exit;
    }
    if (user_is_verified($db, $uid)) {
        header('Location: /panel');
        exit;
    }

    $error = '';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            $error = 'Oturum doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.';
        } else {
            $action = (string)($_POST['action'] ?? 'verify');

            if ($action === 'resend') {
                $sent = mail_event_verification($db, $uid, verify_client_ip());
                if (!empty($sent['ok'])) {
                    flash_set('ok', 'Yeni doğrulama kodu gönderildi.');
                } else {
                    flash_set('warn', (string)($sent['error'] ?? 'Kod gönderilemedi.'));
                }
                header('Location: /dogrula');
                exit;
            }

            $check = verify_check($db, $uid, (string)($_POST['code'] ?? ''), 'verify');
            if (!empty($check['ok'])) {
                user_mark_verified($db, $uid);
                mail_event_welcome($db, $uid);
                flash_set('ok', 'E-posta adresiniz doğrulandı. Hoş geldiniz!');
                header('Location: /panel');
                exit;
            }
            $error = (string)($check['error'] ?? 'Kod doğrulanamadı.');
        }
    }

    $st = $db->prepare('SELECT email FROM users WHERE id = ?');
    $st->execute([$uid]);
    $email = (string)($st->fetchColumn() ?: '');

    $cooldown = min(VERIFY_RESEND_SECONDS, verify_seconds_since_last($db, $uid, 'verify'));

    header('Content-Type: text/html; charset=utf-8');
    ?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>E-posta doğrulama · covisca</title>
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
        <div class="brand-name"><img src="/assets/brand/covisca-logo-koyu-zemin.svg" alt="Covisca"></div>
        <p style="margin-top:8px">Hesap güvenliği</p>
      </div>
      <div style="display:grid;gap:10px">
        <span class="badge">6 haneli tek kullanımlık kod</span>
        <span class="badge">5 dakika geçerli</span>
        <span class="badge">5 yanlış deneme sınırı</span>
      </div>
      <p class="small" style="color:#8fa0c4">Doğrulama tamamlanmadan panel yetkileri açılmaz.</p>
    </aside>

    <div class="auth-form">
      <h2 style="margin:0 0 6px">E-posta adresinizi doğrulayın</h2>
      <p class="small muted" style="margin:0 0 16px">
        <strong><?= view_e($email) ?></strong> adresine 6 haneli bir kod gönderdik.
      </p>

      <?php flash_render(); ?>
      <?php if ($error !== ''): ?>
        <div class="alert bad" style="margin-bottom:16px"><?= view_e($error) ?></div>
      <?php endif; ?>

      <form method="post" action="/dogrula">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="verify">
        <div class="field">
          <label for="code">Doğrulama kodu</label>
          <input class="input code-input" id="code" name="code" inputmode="numeric" autocomplete="one-time-code"
                 pattern="[0-9]{6}" maxlength="6" placeholder="000000" required autofocus>
          <div class="hint" style="text-align:center">Bu kod 5 dakika boyunca geçerlidir.</div>
        </div>
        <button class="btn" type="submit" style="width:100%">Doğrula</button>
      </form>

      <form method="post" action="/dogrula" style="margin-top:14px">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="resend">
        <button class="btn btn-ghost" type="submit" id="resend" style="width:100%" <?= $cooldown > 0 ? 'disabled' : '' ?>>
          <?= $cooldown > 0 ? 'Yeniden gönder (' . (int)$cooldown . ' sn)' : 'Kodu yeniden gönder' ?>
        </button>
      </form>

      <form method="post" action="/cikis" style="margin-top:16px">
        <?= csrf_field() ?>
        <button class="btn btn-ghost" type="submit" style="width:100%">Çıkış yap</button>
      </form>
    </div>
  </div>
</div>
<?php if ($cooldown > 0): ?>
<script>
(function () {
  var left = <?= (int)$cooldown ?>;
  var btn = document.getElementById('resend');
  if (!btn) return;
  var t = setInterval(function () {
    left--;
    if (left <= 0) {
      clearInterval(t);
      btn.disabled = false;
      btn.textContent = 'Kodu yeniden gönder';
      return;
    }
    btn.textContent = 'Yeniden gönder (' + left + ' sn)';
  }, 1000);
})();
</script>
<?php endif; ?>
</body>
</html>
<?php
}
