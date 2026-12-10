<?php
declare(strict_types=1);

/*
 * covisca — giriş / kayıt ekranı.
 * POST: action=login|register. Başarıda /panel'e (doğrulanmamışsa /dogrula'ya) yönlendirir.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/verify.php';
require_once __DIR__ . '/../../lib/mail_events.php';
require_once __DIR__ . '/../../lib/throttle.php';

function app_login_page(PDO $db): void {
    $mode = (($_GET['kayit'] ?? '') === '1') ? 'register' : 'login';
    $error = '';
    $notice = '';
    $email = '';
    $name = '';

    if ((string)($_GET['expired'] ?? '') === '1') {
        $notice = 'Oturumunuz sona erdi. Güvenlik için yeniden giriş yapın.';
    }
    if ((string)($_GET['cikti'] ?? '') === '1') {
        $notice = 'Şifreniz güncellendi. Yeni şifrenizle giriş yapabilirsiniz.';
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $mode = (($_POST['action'] ?? 'login') === 'register') ? 'register' : 'login';
        $email = trim((string)($_POST['email'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $name = trim((string)($_POST['name'] ?? ''));

        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            $error = 'Oturum doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.';
        } elseif ($mode === 'register') {
            $thr = register_throttle_check($db, verify_client_ip());
            if (empty($thr['ok'])) {
                $error = (string)($thr['error'] ?? 'Çok fazla kayıt denemesi.');
            } else {
                // Yayın modu kapısı: PRE_LAUNCH/BETA yalnız davetli/beta üyesi e-postalar.
                require_once __DIR__ . '/../../lib/experience.php';
                require_once __DIR__ . '/../../lib/founder.php';
                $regGate = registration_open($db, $email);
                if (empty($regGate['ok'])) {
                    $error = (string)$regGate['error'];
                } else {
                $r = handle_register($db, ['email' => $email, 'password' => $password, 'name' => $name]);
                if (empty($r['ok'])) {
                    $error = (string)($r['error'] ?? 'Kayıt yapılamadı.');
                } else {
                    register_throttle_record($db, verify_client_ip());
                    $uid = (int)$r['id'];
                    covisca_login_user($uid, mb_strtolower($email), user_session_epoch($db, $uid));

                    // Doğrulama kodu: işlem kesinleştikten sonra doğrudan gönderilir.
                    $sent = mail_event_verification($db, $uid, verify_client_ip());
                    if (empty($sent['ok'])) {
                        flash_set('warn', 'Hesabınız oluşturuldu ancak doğrulama e-postası gönderilemedi: '
                            . (string)($sent['error'] ?? 'bilinmeyen hata') . ' · Yeni kod isteyebilirsiniz.');
                    } else {
                        flash_set('ok', 'Doğrulama kodu e-posta adresinize gönderildi. Kod 5 dakika geçerlidir.');
                    }
                    header('Location: /dogrula');
                    exit;
                }
                }
            }
        } else {
            $ip = verify_client_ip();
            $thr = login_throttle_check($db, $email, $ip);
            if (empty($thr['ok'])) {
                $error = (string)($thr['error'] ?? 'Çok fazla başarısız deneme.');
            } else {
                $r = handle_login($db, ['email' => $email, 'password' => $password]);
                if (empty($r['ok'])) {
                    login_throttle_fail($db, $email, $ip);
                    $error = (string)($r['error'] ?? 'Giriş yapılamadı.');
                } else {
                    login_throttle_clear($db, $email, $ip);
                    $uid = (int)$r['id'];
                    covisca_login_user($uid, (string)($r['email'] ?? $email), user_session_epoch($db, $uid));

                    // Gerçek yeni cihaz bildirimi (ilk cihaz hariç, günde 1).
                    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
                    $dev = device_register($db, $uid, $ua, $ip);
                    if (!empty($dev['notify'])) {
                        mail_event_new_device($db, $uid, (string)$dev['label'], $ip);
                    }

                    if (!user_is_verified($db, $uid)) {
                        header('Location: /dogrula');
                        exit;
                    }
                    header('Location: /panel');
                    exit;
                }
            }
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

      <?php if ($notice !== ''): ?>
        <div class="alert" style="margin-bottom:16px"><?= view_e($notice) ?></div>
      <?php endif; ?>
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
        <?php if ($mode === 'register'): ?>
          <div class="field">
            <label for="name">Ad soyad <span class="small muted">(isteğe bağlı)</span></label>
            <input class="input" id="name" name="name" type="text" autocomplete="name" maxlength="80" value="<?= view_e($name) ?>">
            <div class="hint">E-postalardaki selamlama için kullanılır.</div>
          </div>
        <?php endif; ?>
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

      <?php if ($mode === 'login'): ?>
        <p class="small muted" style="margin-top:12px">
          <a style="color:var(--primary-dark);font-weight:600" href="/sifremi-unuttum">Şifremi unuttum</a>
        </p>
      <?php endif; ?>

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
