<?php
declare(strict_types=1);

/*
 * covisca — Ayarlar: Genel, Kargo, Uyarılar, Ürün Kârlılık Listesi,
 * Kâr Marjı Renklendirme, Eposta Bildirimleri, Toplu İşlemler.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/settings.php';
require_once __DIR__ . '/../../lib/recalc.php';
require_once __DIR__ . '/../../lib/cargo.php';
require_once __DIR__ . '/../../lib/verify.php';
require_once __DIR__ . '/../../lib/mail.php';
require_once __DIR__ . '/../../lib/mail_events.php';

function app_settings_page(PDO $db): void {
    $uid = app_require_user();
    $mk = 'trendyol';

    $tabs = [
        'genel' => 'Genel Ayarlar',
        'kargo' => 'Kargo Ayarları',
        'uyarilar' => 'Uyarılar',
        'urun-karlilik' => 'Ürün Kârlılık Listesi',
        'renklendirme' => 'Kâr Marjı Renklendirme',
        'guvenlik' => 'Güvenlik',
        'eposta' => 'Eposta Bildirimleri',
        'toplu' => 'Toplu İşlemler',
    ];
    $tab = (string)($_GET['tab'] ?? 'genel');
    if (!isset($tabs[$tab])) $tab = 'genel';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            flash_set('bad', 'Oturum doğrulaması başarısız. Tekrar deneyin.');
            header('Location: /panel/ayarlar?tab=' . urlencode($tab));
            exit;
        }
        $postTab = (string)($_POST['tab'] ?? 'genel');
        if (!isset($tabs[$postTab])) $postTab = 'genel';

        if ($postTab === 'genel') {
            $r = settings_save($db, $uid, [
                'net_vat_mode' => (string)($_POST['net_vat_mode'] ?? 'floor0'),
                'stopaj' => (string)($_POST['stopaj'] ?? '1'),
                'order_expense' => (string)($_POST['order_expense'] ?? '0'),
                'currency' => (string)($_POST['currency'] ?? 'TRY'),
                'target_margin' => (string)($_POST['target_margin'] ?? '25'),
            ]);
            if (!empty($r['ok'])) {
                $n = orders_recalculate($db, $uid, $mk, settings_get($db, $uid));
                flash_set('ok', 'Ayarlar kaydedildi · ' . $n . ' sipariş yeniden hesaplandı.');
            } else {
                flash_set('bad', (string)($r['error'] ?? 'Kaydedilemedi.'));
            }
        } elseif ($postTab === 'uyarilar') {
            $r = settings_save($db, $uid, [
                'alert_disabled' => isset($_POST['alert_disabled']) ? 1 : 0,
                'alert_min_margin' => (string)($_POST['alert_min_margin'] ?? '0'),
            ]);
            flash_set(!empty($r['ok']) ? 'ok' : 'bad', !empty($r['ok']) ? 'Uyarı ayarları kaydedildi.' : (string)($r['error'] ?? 'Kaydedilemedi.'));
        } elseif ($postTab === 'urun-karlilik') {
            $r = settings_save($db, $uid, ['profit_basis' => (string)($_POST['profit_basis'] ?? 'ratio')]);
            flash_set(!empty($r['ok']) ? 'ok' : 'bad', !empty($r['ok']) ? 'Kaydedildi.' : (string)($r['error'] ?? 'Kaydedilemedi.'));
        } elseif ($postTab === 'renklendirme') {
            $pairs = [];
            for ($i = 0; $i < 8; $i++) {
                $pairs[] = [(string)($_POST['min'][$i] ?? '0'), (string)($_POST['max'][$i] ?? '0')];
            }
            $r = settings_save($db, $uid, ['margin_colors' => $pairs]);
            flash_set(!empty($r['ok']) ? 'ok' : 'bad', !empty($r['ok']) ? 'Renk eşikleri kaydedildi.' : (string)($r['error'] ?? 'Kaydedilemedi.'));
        } elseif ($postTab === 'guvenlik') {
            $action = (string)($_POST['action'] ?? '');

            if ($action === 'name') {
                $r = auth_set_name($db, $uid, (string)($_POST['name'] ?? ''));
                flash_set(!empty($r['ok']) ? 'ok' : 'bad', !empty($r['ok']) ? 'Ad soyad kaydedildi.' : (string)($r['error'] ?? 'Kaydedilemedi.'));
            } elseif ($action === 'password') {
                $r = password_change($db, $uid, (string)($_POST['current_password'] ?? ''), (string)($_POST['new_password'] ?? ''));
                if (!empty($r['ok'])) {
                    // Bu oturum ayakta kalır; diğer tüm oturumlar düşer.
                    covisca_session_set_epoch((int)($r['epoch'] ?? user_session_epoch($db, $uid)));
                    flash_set('ok', 'Şifreniz güncellendi. Diğer cihazlardaki oturumlar kapatıldı.');
                } else {
                    flash_set('bad', (string)($r['error'] ?? 'Şifre güncellenemedi.'));
                }
            } elseif ($action === 'logout_all') {
                $epoch = user_bump_session_epoch($db, $uid);
                covisca_session_set_epoch($epoch);
                flash_set('ok', 'Diğer tüm cihazlardaki oturumlar kapatıldı.');
            } elseif ($action === 'resend_verify') {
                require_once __DIR__ . '/../../lib/mail_events.php';
                $sent = mail_event_verification($db, $uid, verify_client_ip());
                flash_set(!empty($sent['ok']) ? 'ok' : 'bad', !empty($sent['ok'])
                    ? 'Doğrulama kodu e-posta adresinize gönderildi.'
                    : (string)($sent['error'] ?? 'Kod gönderilemedi.'));
            } else {
                flash_set('warn', 'Bilinmeyen işlem.');
            }
        } elseif ($postTab === 'eposta') {
            $flags = [];
            foreach ((array)($_POST['flags'] ?? []) as $k => $v) $flags[$k] = $v;
            $r = settings_save($db, $uid, [
                'email_flags' => $flags,
                'smtp_host' => (string)($_POST['smtp_host'] ?? ''),
                'smtp_port' => (string)($_POST['smtp_port'] ?? '587'),
                'smtp_user' => (string)($_POST['smtp_user'] ?? ''),
                'smtp_pass' => (string)($_POST['smtp_pass'] ?? ''),
                'smtp_clear_pass' => isset($_POST['smtp_clear_pass']) ? 1 : 0,
                'smtp_secure' => (string)($_POST['smtp_secure'] ?? 'tls'),
                'mail_from' => (string)($_POST['mail_from'] ?? ''),
                'mail_from_name' => (string)($_POST['mail_from_name'] ?? 'covisca'),
                'mail_daily' => isset($_POST['mail_daily']) ? 1 : 0,
            ]);
            if (empty($r['ok'])) {
                flash_set('bad', (string)($r['error'] ?? 'Kaydedilemedi.'));
            } elseif (isset($_POST['smtp_test'])) {
                require_once __DIR__ . '/../../lib/mailer.php';
                $cfg = mail_config($db, $uid);
                $to = app_user_email($db, $uid);
                $body = mail_wrap('covisca test e-postası', '<p>Bu e-posta covisca panelinden gönderildi.</p>'
                    . '<p>SMTP ayarların çalışıyor. Günlük özet e-postaları <strong>Ayarlar → E-posta</strong> tercihine göre gönderilir.</p>');
                $send = smtp_send($cfg, $to, 'covisca · test e-postası', $body);
                flash_set($send['ok'] ? 'ok' : 'bad',
                    $send['ok'] ? 'Test e-postası gönderildi: ' . $to : 'Gönderilemedi: ' . (string)($send['error'] ?? 'bilinmeyen hata'));
            } else {
                flash_set('ok', 'E-posta ayarları kaydedildi.');
            }
        } elseif ($postTab === 'toplu') {
            $r = settings_save($db, $uid, [
                'feed_url' => (string)($_POST['feed_url'] ?? ''),
                'feed_format' => (string)($_POST['feed_format'] ?? 'auto'),
                'feed_fields' => (array)($_POST['feed_fields'] ?? []),
            ]);
            if (empty($r['ok'])) {
                flash_set('bad', (string)($r['error'] ?? 'Kaydedilemedi.'));
            } elseif (isset($_POST['feed_now'])) {
                require_once __DIR__ . '/../../lib/feed.php';
                $run = feed_run($db, $uid, $mk);
                if ($run['ok']) {
                    $st = $run['stats'] ?? [];
                    flash_set('ok', sprintf('Besleme uygulandı · %d satır, %d eşleşti, %d güncellendi, %d eşleşmedi, %d maliyet değişti',
                        (int)($st['rows'] ?? 0), (int)($st['matched'] ?? 0), (int)($st['updated'] ?? 0),
                        (int)($st['missing'] ?? 0), (int)($st['cost_changed'] ?? 0)));
                } else {
                    flash_set('bad', (string)$run['message']);
                }
            } else {
                flash_set('ok', 'Besleme ayarları kaydedildi.');
            }
        } elseif ($postTab === 'kargo') {
            $rates = [];
            $bad = false;
            foreach ((array)($_POST['fee'] ?? []) as $desi => $raw) {
                $d = (int)$desi;
                if ($d < 1 || $d > 60) continue;
                $v = trim((string)$raw);
                if ($v === '') continue;
                $v = str_replace([',', ' '], ['.', ''], $v);
                if (!is_numeric($v) || (float)$v < 0) { $bad = true; continue; }
                $rates[$d] = (float)$v;
            }
            if ($bad) {
                flash_set('warn', 'Geçersiz tutarlar atlandı. Yalnız 0 ve üzeri sayılar kaydedildi.');
            }
            $n = cargo_rates_save($db, $uid, $rates, $mk);
            flash_set('ok', $n . ' desi bandı kaydedildi. Yeni tahminler bir sonraki senkronda uygulanır (kesilmiş faturalar değişmez).');
        }

        header('Location: /panel/ayarlar?tab=' . urlencode($postTab));
        exit;
    }

    $s = settings_get($db, $uid);

    $st = $db->prepare('SELECT COUNT(*) c FROM cargo_rates WHERE user_id = ? AND marketplace = ?');
    $st->execute([$uid, $mk]);
    $rateCount = (int)$st->fetchColumn();
    $rateMap = [];
    if ($rateCount > 0) {
        $st = $db->prepare('SELECT desi, fee FROM cargo_rates WHERE user_id = ? AND marketplace = ? ORDER BY desi');
        $st->execute([$uid, $mk]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $rateMap[(int)$r['desi']] = (float)$r['fee'];
    }
    $maxDesi = 0;
    if ($rateMap) $maxDesi = max(array_keys($rateMap));
    $maxDesi = max(10, min(60, $maxDesi));

    $email = app_user_email($db, $uid);
    $emailVerified = user_is_verified($db, $uid);
    $userName = auth_name($db, $uid);
    $devices = device_list($db, $uid);
    $queueStats = mail_outbox_stats($db, $uid);
    app_layout_start('Ayarlar', '/panel/ayarlar', ['email' => $email]);
    app_page_head('Ayarlar', 'Kâr hesabını ve bildirimleri etkileyen tercihler');
    flash_render();

    echo '<div class="tabs" style="margin-bottom:14px;flex-wrap:wrap">';
    foreach ($tabs as $k => $label) {
        echo '<a class="tab' . ($tab === $k ? ' is-active' : '') . '" href="/panel/ayarlar?tab=' . urlencode($k) . '">' . view_e($label) . '</a>';
    }
    echo '</div>';

    if ($tab === 'genel'): ?>
      <div class="card">
        <div class="card-head"><h3>Genel Ayarlar</h3></div>
        <form method="post" action="/panel/ayarlar">
          <?= csrf_field() ?>
          <input type="hidden" name="tab" value="genel">
          <div class="field">
            <label for="net_vat_mode">Net KDV</label>
            <select class="input" id="net_vat_mode" name="net_vat_mode">
              <option value="floor0" <?= $s['net_vat_mode'] === 'floor0' ? 'selected' : '' ?>>Negatif KDV hesaba katılmasın (0 kabul edilir)</option>
              <option value="negative" <?= $s['net_vat_mode'] === 'negative' ? 'selected' : '' ?>>Negatif KDV hesaba katılsın</option>
            </select>
          </div>
          <div class="field">
            <label for="stopaj">Stopaj kesintisi</label>
            <select class="input" id="stopaj" name="stopaj">
              <option value="1" <?= (int)$s['stopaj'] === 1 ? 'selected' : '' ?>>Hesaba katılsın</option>
              <option value="0" <?= (int)$s['stopaj'] === 0 ? 'selected' : '' ?>>Hesaba katılmasın</option>
            </select>
          </div>
          <div class="field">
            <label for="order_expense">Sipariş başına gider (₺)</label>
            <input class="input" id="order_expense" name="order_expense" inputmode="decimal"
                   value="<?= calc_format((float)$s['order_expense']) ?>" style="max-width:220px">
            <div class="hint">Paketleme gibi her sipariş için ödenen sabit tutar; geçmiş siparişler de yeniden hesaplanır.</div>
          </div>
          <div class="field">
            <label for="target_margin">Hedef kâr marjı (%)</label>
            <input class="input" id="target_margin" name="target_margin" inputmode="decimal"
                   value="<?= calc_format((float)$s['target_margin']) ?>" style="max-width:220px">
            <div class="hint">Ürün Fiyatlandırma ekranında varsayılan hedef; kategori özel hedefi yoksa kullanılır.</div>
          </div>
          <div class="field">
            <label for="currency">Varsayılan para birimi</label>
            <select class="input" id="currency" name="currency">
              <?php foreach (['TRY' => 'Türk Lirası (₺)', 'USD' => 'Amerikan Doları ($)', 'EUR' => 'Euro (€)'] as $k => $lab): ?>
                <option value="<?= $k ?>" <?= $s['currency'] === $k ? 'selected' : '' ?>><?= view_e($lab) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <button class="btn" type="submit">Kaydet ve yeniden hesapla</button>
        </form>
      </div>

    <?php elseif ($tab === 'kargo'): ?>
      <div class="card">
        <div class="card-head"><h3>Kargo Ayarları</h3>
          <span style="margin-left:auto" class="small muted"><?= $rateCount ?> desi bandı</span>
        </div>
        <p class="small muted" style="margin-bottom:12px">
          Kargo tahmini sırası: kişisel anlaşma (desi) → taşıyıcı tarifesi → barem. Fatura kesildiğinde kesin tutar yansır.
          Buradaki tablo <strong>senin kargo anlaşman</strong>dır; KDV dahil tutarları gir.
        </p>
        <form method="post" action="/panel/ayarlar">
          <?= csrf_field() ?>
          <input type="hidden" name="tab" value="kargo">
          <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:10px">
            <?php for ($d = 1; $d <= $maxDesi; $d++): ?>
              <div class="field" style="margin:0">
                <label for="fee<?= $d ?>"><?= $d ?> desi</label>
                <input class="input" id="fee<?= $d ?>" name="fee[<?= $d ?>]" inputmode="decimal"
                       value="<?= isset($rateMap[$d]) ? calc_format($rateMap[$d]) : '' ?>" placeholder="—">
              </div>
            <?php endfor; ?>
          </div>
          <div style="margin-top:12px;display:flex;gap:10px;align-items:center">
            <button class="btn" type="submit">Kargo tablosunu kaydet</button>
            <span class="small muted">Boş bırakılan desi kaydedilmez. Tutarlar KDV dahildir.</span>
          </div>
        </form>
      </div>

    <?php elseif ($tab === 'uyarilar'): ?>
      <div class="card">
        <div class="card-head"><h3>Uyarılar</h3></div>
        <form method="post" action="/panel/ayarlar">
          <?= csrf_field() ?>
          <input type="hidden" name="tab" value="uyarilar">
          <label class="small" style="display:flex;gap:8px;align-items:center;margin-bottom:14px">
            <input type="checkbox" name="alert_disabled" value="1" <?= (int)$s['alert_disabled'] === 1 ? 'checked' : '' ?>>
            Tüm ürünler için minimum kâr marjı uyarılarını kapat
          </label>
          <div class="field">
            <label for="alert_min_margin">Minimum kâr marjı oranı (%)</label>
            <input class="input" id="alert_min_margin" name="alert_min_margin" inputmode="decimal"
                   value="<?= calc_format((float)$s['alert_min_margin']) ?>" style="max-width:200px">
            <div class="hint">Bu oranın altında kalan siparişler Uyarı Sayfası'nda "eşik altı" olarak listelenir.</div>
          </div>
          <button class="btn" type="submit">Kaydet</button>
        </form>
      </div>

    <?php elseif ($tab === 'urun-karlilik'): ?>
      <div class="card">
        <div class="card-head"><h3>Ürün Kârlılık Listesi</h3></div>
        <form method="post" action="/panel/ayarlar">
          <?= csrf_field() ?>
          <input type="hidden" name="tab" value="urun-karlilik">
          <p class="small muted" style="margin-bottom:12px">Kâr marjı çeşidi (listelerde ve raporlarda hangisi öne çıksın):</p>
          <label class="small" style="display:flex;gap:8px;align-items:center;margin-bottom:8px">
            <input type="radio" name="profit_basis" value="ratio" <?= $s['profit_basis'] === 'ratio' ? 'checked' : '' ?>> Kâr / Maliyet
          </label>
          <label class="small" style="display:flex;gap:8px;align-items:center;margin-bottom:14px">
            <input type="radio" name="profit_basis" value="margin" <?= $s['profit_basis'] === 'margin' ? 'checked' : '' ?>> Kâr / Satış
          </label>
          <button class="btn" type="submit">Kaydet</button>
        </form>
      </div>

    <?php elseif ($tab === 'renklendirme'): ?>
      <div class="card">
        <div class="card-head"><h3>Kâr Marjı Renklendirme</h3></div>
        <p class="small muted" style="margin-bottom:12px">Renk eşikleri (%). Kâr Marjı Listesi'ndeki etiketler bu aralıklara göre renklenir.</p>
        <form method="post" action="/panel/ayarlar">
          <?= csrf_field() ?>
          <input type="hidden" name="tab" value="renklendirme">
          <div class="table-wrap"><table class="data">
            <thead><tr><th>Seviye</th><th class="num">Minimum (%)</th><th class="num">Maksimum (%)</th></tr></thead>
            <tbody>
            <?php
            $labels = ['Çok yüksek zarar', 'Yüksek zarar', 'Orta seviye zarar', 'Düşük seviye zarar',
                       'Düşük seviye kâr', 'Orta seviye kâr', 'Yüksek seviye kâr', 'Çok yüksek seviye kâr'];
            for ($i = 0; $i < 8; $i++):
                $min = $s['margin_colors'][$i][0] ?? 0;
                $max = $s['margin_colors'][$i][1] ?? 0;
            ?>
              <tr>
                <td><?= view_e($labels[$i]) ?></td>
                <td class="num"><input class="input input-sm" name="min[<?= $i ?>]" value="<?= calc_format((float)$min) ?>" inputmode="decimal"></td>
                <td class="num"><input class="input input-sm" name="max[<?= $i ?>]" value="<?= calc_format((float)$max) ?>" inputmode="decimal"></td>
              </tr>
            <?php endfor; ?>
            </tbody>
          </table></div>
          <button class="btn" type="submit" style="margin-top:12px">Kaydet</button>
        </form>
      </div>

    <?php elseif ($tab === 'guvenlik'): ?>
      <div class="card">
        <div class="card-head"><h3>Hesap Güvenliği</h3>
          <span style="margin-left:auto">
            <?php if ($emailVerified): ?>
              <span class="badge ok">e-posta doğrulandı</span>
            <?php else: ?>
              <span class="badge bad">e-posta doğrulanmadı</span>
            <?php endif; ?>
          </span>
        </div>

        <p class="small muted" style="margin-bottom:12px">
          Hesap: <strong><?= view_e($email) ?></strong>
          <?php if (!$emailVerified): ?>
            · <form method="post" action="/panel/ayarlar" class="inline">
                <?= csrf_field() ?>
                <input type="hidden" name="tab" value="guvenlik">
                <input type="hidden" name="action" value="resend_verify">
                <button class="btn btn-ghost btn-sm" type="submit">Doğrulama kodu gönder</button>
              </form>
          <?php endif; ?>
        </p>

        <h4 style="margin:14px 0 8px">Ad soyad</h4>
        <form method="post" action="/panel/ayarlar">
          <?= csrf_field() ?>
          <input type="hidden" name="tab" value="guvenlik">
          <input type="hidden" name="action" value="name">
          <div class="field">
            <label for="name">E-postalarda kullanılacak ad</label>
            <input class="input" id="name" name="name" maxlength="80" value="<?= view_e($userName) ?>" style="max-width:360px">
            <div class="hint">Boş bırakırsanız e-postalar "Merhaba," diye başlar.</div>
          </div>
          <button class="btn btn-ghost btn-sm" type="submit">Kaydet</button>
        </form>

        <h4 style="margin:20px 0 8px">Şifre değiştir</h4>
        <form method="post" action="/panel/ayarlar">
          <?= csrf_field() ?>
          <input type="hidden" name="tab" value="guvenlik">
          <input type="hidden" name="action" value="password">
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px">
            <div class="field" style="margin:0">
              <label for="current_password">Mevcut şifre</label>
              <input class="input" id="current_password" name="current_password" type="password" autocomplete="current-password" required>
            </div>
            <div class="field" style="margin:0">
              <label for="new_password">Yeni şifre</label>
              <input class="input" id="new_password" name="new_password" type="password" autocomplete="new-password" minlength="8" required>
            </div>
          </div>
          <div style="margin-top:12px">
            <button class="btn" type="submit">Şifreyi güncelle</button>
            <span class="small muted">En az 8 karakter. Diğer cihazlardaki oturumlar kapanır.</span>
          </div>
        </form>

        <h4 style="margin:20px 0 8px">Oturum açan cihazlar</h4>
        <?php if (!$devices): ?>
          <p class="small muted">Henüz kayıtlı cihaz yok.</p>
        <?php else: ?>
          <div class="table-wrap"><table class="table">
            <thead><tr><th>Cihaz</th><th>IP</th><th>İlk görülme</th><th>Son görülme</th></tr></thead>
            <tbody>
              <?php foreach ($devices as $d): ?>
                <tr>
                  <td><?= view_e((string)$d['device_label']) ?></td>
                  <td class="mono small"><?= view_e((string)($d['ip'] ?? '—')) ?></td>
                  <td class="small"><?= view_date((string)$d['first_seen'], true) ?></td>
                  <td class="small"><?= view_date((string)$d['last_seen'], true) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
        <?php endif; ?>
        <form method="post" action="/panel/ayarlar" style="margin-top:12px">
          <?= csrf_field() ?>
          <input type="hidden" name="tab" value="guvenlik">
          <input type="hidden" name="action" value="logout_all">
          <button class="btn btn-ghost" type="submit">Tüm cihazlardaki oturumları kapat</button>
        </form>

        <h4 style="margin:20px 0 8px">E-posta kuyruğu</h4>
        <p class="small muted">
          Bekleyen: <strong><?= (int)$queueStats['pending'] ?></strong> ·
          Hatalı: <strong><?= (int)$queueStats['failed'] ?></strong>
          <br>Doğrulama ve şifre sıfırlama postaları güvenlik nedeniyle kuyruğa yazılmaz, anında gönderilir.
        </p>
      </div>

    <?php elseif ($tab === 'eposta'): ?>
      <div class="card">
        <div class="card-head"><h3>Eposta Bildirimleri</h3></div>
        <form method="post" action="/panel/ayarlar">
          <?= csrf_field() ?>
          <input type="hidden" name="tab" value="eposta">

          <?php if (covisca_env_smtp_active()): ?>
            <div class="alert" style="margin-bottom:12px">
              SMTP ayarları sunucu ortam değişkenlerinden (<code>server/.env</code>) yönetiliyor.
              Buradaki alanlar yalnızca .env tanımlı değilse kullanılır. Şifre .env dosyasında tutulur ve Git'e girmez.
            </div>
          <?php endif; ?>

          <h4 style="margin:4px 0 10px">SMTP (gönderim sunucusu)</h4>
          <div style="display:grid;grid-template-columns:2fr 1fr 1fr;gap:10px">
            <div class="field" style="margin:0">
              <label for="smtp_host">Sunucu</label>
              <input class="input" id="smtp_host" name="smtp_host" value="<?= view_e($s['smtp_host']) ?>" placeholder="smtp.hostinger.com">
            </div>
            <div class="field" style="margin:0">
              <label for="smtp_port">Port</label>
              <input class="input" id="smtp_port" name="smtp_port" value="<?= (int)$s['smtp_port'] ?>" inputmode="numeric">
            </div>
            <div class="field" style="margin:0">
              <label for="smtp_secure">Güvenlik</label>
              <select class="input" id="smtp_secure" name="smtp_secure">
                <?php foreach (['tls' => 'STARTTLS (587)', 'ssl' => 'SSL (465)', 'none' => 'Yok'] as $k => $lab): ?>
                  <option value="<?= $k ?>" <?= $s['smtp_secure'] === $k ? 'selected' : '' ?>><?= view_e($lab) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:10px">
            <div class="field" style="margin:0">
              <label for="smtp_user">Kullanıcı</label>
              <input class="input" id="smtp_user" name="smtp_user" value="<?= view_e($s['smtp_user']) ?>" autocomplete="off">
            </div>
            <div class="field" style="margin:0">
              <label for="smtp_pass">Şifre <?= $s['smtp_pass_enc'] !== '' ? '<span class="small muted">(kayıtlı — boş bırakırsan değişmez)</span>' : '' ?></label>
              <input class="input" id="smtp_pass" name="smtp_pass" type="password" value="" autocomplete="new-password" placeholder="<?= $s['smtp_pass_enc'] !== '' ? '••••••••' : '' ?>">
            </div>
          </div>
          <div style="display:grid;grid-template-columns:2fr 1fr;gap:10px;margin-top:10px">
            <div class="field" style="margin:0">
              <label for="mail_from">Gönderen adresi</label>
              <input class="input" id="mail_from" name="mail_from" value="<?= view_e($s['mail_from']) ?>" placeholder="bildirim@alanadin.com">
            </div>
            <div class="field" style="margin:0">
              <label for="mail_from_name">Gönderen adı</label>
              <input class="input" id="mail_from_name" name="mail_from_name" value="<?= view_e($s['mail_from_name']) ?>">
            </div>
          </div>
          <?php if ($s['smtp_pass_enc'] !== ''): ?>
            <label class="small" style="display:flex;gap:8px;align-items:center;margin-top:10px">
              <input type="checkbox" name="smtp_clear_pass" value="1"> Kayıtlı SMTP şifresini sil
            </label>
          <?php endif; ?>

          <label class="small" style="display:flex;gap:8px;align-items:center;margin:14px 0 10px">
            <input type="hidden" name="mail_daily" value="0">
            <input type="checkbox" name="mail_daily" value="1" <?= (int)$s['mail_daily'] === 1 ? 'checked' : '' ?>>
            Günlük özet e-postası gönder (her gün 09:00)
          </label>

          <h4 style="margin:14px 0 8px">Bildirim tercihleri</h4>
          <?php
          $items = [
              'returns' => 'İade edilen ürün bilgilendirmelerini aç',
              'missing_cost' => 'Eksik maliyet bilgilendirmelerini aç',
              'finance' => 'Finansal rapor bilgilendirmelerini aç',
              'alerts' => 'Uyarı bilgilendirmelerini aç',
              'ads' => 'Reklam kârlılık bilgilendirmelerini aç',
              'commissions' => 'Yeni komisyon oranları bilgilendirmelerini aç',
              'api_missing' => 'Eksik/girilmemiş API bilgilendirmelerini aç',
              'best_products' => 'En kârlı ürünler bilgilendirmelerini aç',
              'support' => 'Destek talebi durum bilgilendirmelerini aç',
          ];
          foreach ($items as $k => $label): ?>
            <label class="small" style="display:flex;gap:8px;align-items:center;margin-bottom:8px">
              <input type="hidden" name="flags[<?= $k ?>]" value="0">
              <input type="checkbox" name="flags[<?= $k ?>]" value="1" <?= (int)($s['email_flags'][$k] ?? 0) === 1 ? 'checked' : '' ?>>
              <?= view_e($label) ?>
            </label>
          <?php endforeach; ?>

          <div style="display:flex;gap:10px;margin-top:12px;flex-wrap:wrap">
            <button class="btn" type="submit">Kaydet</button>
            <button class="btn btn-ghost" type="submit" name="smtp_test" value="1">Test e-postası gönder</button>
          </div>
        </form>
        <p class="small muted" style="margin-top:10px">
          Günlük özet cron ile gönderilir: <code>php server/php/notify.php</code> (her gün 09:00).
          Kuyruk işçisi: <code>php server/php/mail_queue.php</code> (5 dakikada bir).
          SMTP şifresi <code>server/.env</code> içinde tutulur.
        </p>
      </div>

      <div class="card">
        <div class="card-head"><h3>E-posta şablonları</h3>
          <span style="margin-left:auto" class="small muted">13 şablon · 6 bağlı</span>
        </div>
        <p class="small muted" style="margin-bottom:10px">
          Abonelik/ödeme/fatura altyapısı olmadığı için o şablonlar sahte olayla tetiklenmez.
          Altyapı kurulduğunda aynı kuyruk üzerinden tek yerden bağlanır.
        </p>
        <div class="table-wrap"><table class="table">
          <thead><tr><th>Şablon</th><th>Konu</th><th>Durum</th></tr></thead>
          <tbody>
            <?php foreach (mail_template_coverage() as $t): ?>
              <tr>
                <td class="mono small"><?= view_e($t['id']) ?></td>
                <td class="small"><?= view_e($t['subject']) ?></td>
                <td>
                  <?php if ($t['connected']): ?>
                    <span class="badge ok">bağlı</span>
                    <span class="small muted"><?= view_e($t['note']) ?></span>
                  <?php else: ?>
                    <span class="badge warn">bekliyor</span>
                    <span class="small muted"><?= view_e($t['note']) ?></span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
      </div>

    <?php elseif ($tab === 'toplu'): ?>
      <div class="card">
        <div class="card-head"><h3>XML / CSV Beslemesi</h3>
          <span style="margin-left:auto" class="small muted"><?= $s['feed_last_run'] !== '' ? 'son çalışma: ' . view_e($s['feed_last_run']) : 'henüz çalışmadı' ?></span>
        </div>
        <p class="small muted" style="margin-bottom:12px">
          Tedarikçi/ERP XML veya CSV adresini gir; maliyet, stok, fiyat ve desi bilgileri periyodik olarak çekilip ürünlere yazılır.
          Barkod alanı zorunludur. Yalnız işaretlediğin alanlar güncellenir; maliyet değişiklikleri maliyet geçmişine yazılır.
        </p>
        <form method="post" action="/panel/ayarlar">
          <?= csrf_field() ?>
          <input type="hidden" name="tab" value="toplu">
          <div style="display:grid;grid-template-columns:3fr 1fr;gap:10px">
            <div class="field" style="margin:0">
              <label for="feed_url">Besleme adresi (XML / CSV)</label>
              <input class="input" id="feed_url" name="feed_url" value="<?= view_e($s['feed_url']) ?>" placeholder="https://ornek.com/urunler.xml">
            </div>
            <div class="field" style="margin:0">
              <label for="feed_format">Biçim</label>
              <select class="input" id="feed_format" name="feed_format">
                <?php foreach (['auto' => 'Otomatik', 'xml' => 'XML', 'csv' => 'CSV'] as $k => $lab): ?>
                  <option value="<?= $k ?>" <?= $s['feed_format'] === $k ? 'selected' : '' ?>><?= view_e($lab) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
          <div style="display:flex;gap:16px;flex-wrap:wrap;margin-top:12px">
            <?php foreach (['cost' => 'Maliyet', 'stock' => 'Stok', 'price' => 'Fiyat', 'desi' => 'Desi'] as $k => $lab): ?>
              <label class="small" style="display:flex;gap:6px;align-items:center">
                <input type="hidden" name="feed_fields[<?= $k ?>]" value="0">
                <input type="checkbox" name="feed_fields[<?= $k ?>]" value="1" <?= (int)($s['feed_fields'][$k] ?? 0) === 1 ? 'checked' : '' ?>>
                <?= view_e($lab) ?>
              </label>
            <?php endforeach; ?>
          </div>
          <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:14px">
            <button class="btn" type="submit">Kaydet</button>
            <button class="btn btn-ghost" type="submit" name="feed_now" value="1">Şimdi çek ve uygula</button>
          </div>
        </form>
        <?php if ($s['feed_last_status'] !== ''): ?>
          <div class="alert" style="margin-top:12px">Son sonuç: <?= view_e($s['feed_last_status']) ?></div>
        <?php endif; ?>
        <p class="small muted" style="margin-top:10px">
          Otomatik çekim için cron: <code>php server/php/feed.php</code> (ör. saatte 1 veya günde 1).
        </p>
      </div>
    <?php endif; ?>

    <?php
    app_layout_end();
}
