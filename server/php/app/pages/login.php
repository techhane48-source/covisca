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
        <h2 class="auth-side-h">Trendyol kârını<br><span class="grad-text">kuruşuna kadar</span> gör.</h2>
        <p style="margin-top:12px">Maliyet, kargo, komisyon ve reklam tek ekranda birleşir — panel senkron edildikçe hesap kendiliğinden akar.</p>
      </div>
      <div style="display:grid;gap:10px">
        <span class="badge">Komisyon · Kargo · Net KDV · Stopaj</span>
        <span class="badge">Sipariş ve ürün bazında kârlılık</span>
        <span class="badge">Saatlik otomatik senkron</span>
      </div>
      <div class="calc playing" id="calc" aria-hidden="true">
        <div class="c-order">
          <div class="c-thumb"><img src="/assets/brand/covisca-simge.svg" alt=""></div>
          <div>
            <div style="font-size:12.5px;font-weight:700;color:#fff">ROMA Fon Perde 300×250</div>
            <div style="font-size:10.5px;color:#8fa0c4">Sipariş #11929168797 · Trendyol</div>
          </div>
          <span style="margin-left:auto;font-size:9.5px;font-weight:800;color:#7ee2a8;letter-spacing:.08em">CANLI</span>
        </div>
        <div class="c-row"><span>Satış tutarı</span><b>429,90 ₺</b></div>
        <div class="c-row cost"><span>Ürün maliyeti</span><b>−142,50 ₺</b></div>
        <div class="c-row cost"><span>Kargo (desi 4)</span><b>−34,90 ₺</b></div>
        <div class="c-row cost"><span>Trendyol komisyonu (%12,5)</span><b>−53,74 ₺</b></div>
        <div class="c-row cost"><span>Reklam (Beyaz Rakip)</span><b>−21,00 ₺</b></div>
        <div class="c-total">
          <span class="lab">NET KÂR</span>
          <span class="v" id="calcProfit">+0,00 ₺</span>
          <span class="c-badge">KÂRLI ✓</span>
        </div>
        <div class="c-foot">Bu hesap panelinde her sipariş için otomatik yapılır</div>
      </div>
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

      <?php if ($mode === 'register'): ?>
        <form method="post" action="/giris?kayit=1">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="register">
          <div class="field">
            <label for="email">E-posta</label>
            <input class="input" id="email" name="email" type="email" autocomplete="email" required value="<?= view_e($email) ?>">
          </div>
          <div class="field">
            <label for="name">Ad soyad <span class="small muted">(isteğe bağlı)</span></label>
            <input class="input" id="name" name="name" type="text" autocomplete="name" maxlength="80" value="<?= view_e($name) ?>">
            <div class="hint">E-postalardaki selamlama için kullanılır.</div>
          </div>
          <div class="field">
            <label for="password">Parola</label>
            <input class="input" id="password" name="password" type="password" autocomplete="new-password" required>
            <div class="hint">En az 8 karakter.</div>
          </div>
          <button class="btn" type="submit" style="width:100%">Hesap oluştur</button>
        </form>
        <p class="small muted" style="margin-top:14px">Hesabı oluştur → e-postana gelen kodu gir → 7 gün ücretsiz denemeye başla.</p>
      <?php endif; ?>

      <?php if ($mode === 'login'): ?>
        <form id="pin-form" method="post" action="/giris" onsubmit="return false">
          <?= csrf_field() ?>
          <div class="field" id="pin-step-email">
            <label for="email">E-posta</label>
            <input class="input" id="email" name="email" type="email" autocomplete="email" required value="<?= view_e($email) ?>">
            <div class="hint">Giriş kodu bu adrese gönderilir.</div>
          </div>
          <div class="field" id="pin-step-code" style="display:none">
            <label for="pincode">Giriş kodu</label>
            <input class="input" id="pincode" name="code" inputmode="numeric" maxlength="6" autocomplete="one-time-code" placeholder="6 hane">
            <div class="hint">Kod 5 dakika geçerlidir. <a href="#" id="pin-resend" style="color:var(--primary-dark);font-weight:600;display:none">Yeniden gönder</a></div>
          </div>
          <button class="btn" type="submit" id="pin-btn" style="width:100%">Giriş kodu gönder</button>
        </form>
        <input type="hidden" id="pin-email" value="<?= view_e($email) ?>">
        <script>
        (function () {
          var st = 1, emailEl = document.getElementById('email'), codeEl = document.getElementById('pincode'),
              emailStep = document.getElementById('pin-step-email'), codeStep = document.getElementById('pin-step-code'),
              btn = document.getElementById('pin-btn'), resend = document.getElementById('pin-resend'),
              err = function (t) { var a = document.querySelector('.auth-form .alert.bad') || null;
                if (!a) { a = document.createElement('div'); a.className = 'alert bad'; a.style.marginBottom = '16px';
                  document.querySelector('.auth-tabs').after(a); } a.textContent = t; };
          var clearErr = function () { var a = document.querySelector('.auth-form .alert.bad'); if (a) a.remove(); };
          var busy = false;
          document.getElementById('pin-form').addEventListener('submit', function (ev) {
            ev.preventDefault();
            if (busy) return;
            busy = true; clearErr();
            var url = st === 1 ? '/api/login-pin-request' : '/api/login-pin-verify';
            var body = st === 1 ? { email: emailEl.value.trim() } : { email: emailEl.value.trim(), code: codeEl.value.trim() };
            fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin', body: JSON.stringify(body) })
              .then(function (r) { return r.json(); })
              .then(function (d) {
                busy = false;
                if (!d || !d.ok) { err(d && d.error ? d.error : 'Bir hata oluştu.'); if (d && d.retry_after) { /* bekleyip tekrar */ } return; }
                if (st === 1) {
                  st = 2;
                  emailStep.style.display = 'none';
                  codeStep.style.display = 'block';
                  btn.textContent = 'Giriş yap';
                  if (resend) resend.style.display = 'inline';
                  codeEl.focus();
                } else {
                  window.location.href = d.redirect || '/panel';
                }
              })
              .catch(function () { busy = false; err('Bağlantı hatası. Tekrar deneyin.'); });
          });
          if (resend) resend.addEventListener('click', function (ev) {
            ev.preventDefault();
            if (busy) return; busy = true;
            fetch('/api/login-pin-request', { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin', body: JSON.stringify({ email: emailEl.value.trim() }) })
              .then(function (r) { return r.json(); })
              .then(function (d) { busy = false; if (!d || !d.ok) err(d && d.error ? d.error : 'Gönderilemedi.'); });
          });
        })();
        </script>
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
<script>
(function () {
  var el = document.getElementById('calc');
  if (!el) return;
  var target = 177.76;
  function fmt(v) { return '+' + v.toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ₺'; }
  function play() {
    el.classList.remove('playing'); void el.offsetWidth; el.classList.add('playing');
    var p = document.getElementById('calcProfit');
    if (!p) return;
    var t0 = performance.now(), delay = 2200, dur = 1400;
    p.textContent = '+0,00 ₺';
    var iv = setInterval(function () {
      var e = performance.now() - t0;
      if (e < delay) return;
      var k = Math.min(1, (e - delay) / dur);
      p.textContent = fmt(target * k);
      if (k >= 1) clearInterval(iv);
    }, 50);
  }
  play();
  setInterval(play, 6200);
})();
</script>
</body>
</html>
<?php
}
