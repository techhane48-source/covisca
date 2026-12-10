<?php
declare(strict_types=1);

/*
 * covisca — ödeme / checkout ekranları.
 *   app_checkout_page()   : paket satın alma formu + sağlayıcı yönlendirmesi
 *   app_payment_result()  : dönüş sayfası (tarayıcıdan gelen "başarılı" tek başına yetmez)
 *   app_mock_pay_page()   : yalnız mock sağlayıcı için sandbox formu
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/billing.php';
require_once __DIR__ . '/../../lib/verify.php';
require_once __DIR__ . '/../../lib/experience.php';
require_once __DIR__ . '/public_info.php';


/**
 * Ön Bilgilendirme Formu — ödeme öncesi, siparişe özel gerçek değerlerle.
 * Kaynak: iyzico başvuru metinleri (10 Aralık 2026 hukuki inceleme taslağı).
 */
function app_pre_billing_html(PDO $db, array $plan, int $integrationId, string $period, array $quote): string {
    $ci = company_info($db);
    $store = null;
    try {
        $st = $db->prepare('SELECT * FROM integrations WHERE id = ? LIMIT 1');
        $st->execute([$integrationId]);
        $store = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {}
    $storeName = $store !== null ? (string)($store['store_name'] ?: ('Mağaza #' . $store['seller_id'])) : '—';
    $total = !empty($quote['ok']) ? (float)$quote['amount'] : (float)($plan['price_' . ($period === 'yearly' ? 'yearly' : 'monthly')]);
    $regInfo = trim((string)$ci['company_registry_no']) !== ''
        ? view_e((string)$ci['company_registry_no'])
        : 'ticari kayıt bilgisi — teyit bekliyor';
    $start = gmdate('d.m.Y');
    $end = $period === 'yearly' ? gmdate('d.m.Y', strtotime('+1 year')) : gmdate('d.m.Y', strtotime('+1 month'));
    $renew = auto_renewal_enabled($db)
        ? 'Dönem sonunda otomatik yenileme açık: yenileme bedeli aynı tutardadır ve iptal Abonelik ekranından yapılabilir.'
        : 'Otomatik yenileme şu anda kapalı: dönem sonunda erişim sona erer; devam için yeniden satın almanız gerekir.';
    $provider = payment_provider()->code() === 'mock' ? 'Test ortamı (mock)' : 'iyzico ile kart';
    $features = [];
    try {
        $st = $db->prepare('SELECT feature_key FROM plan_features WHERE plan_id = ? AND enabled = 1 ORDER BY feature_key LIMIT 8');
        $st->execute([(int)$plan['id']]);
        $features = array_map(static fn($k) => sub_feature_label((string)$k), $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {}
    $featTxt = $features !== [] ? implode(', ', $features) : 'Panel özellikleri';

    $html  = '<div class="card" style="margin:10px 0">';
    $html .= '<h4 style="margin:0 0 8px">Ön Bilgilendirme Formu</h4>';
    $html .= '<table class="small" style="line-height:1.8">';
    $html .= '<tr><td class="muted" style="white-space:nowrap">Sağlayıcı</td><td>' . view_e((string)$ci['company_title']) . ' · '
        . view_e((string)$ci['company_address']) . ' · ' . view_e((string)exp_setting($db, 'support_email'))
        . ' · ' . view_e((string)$ci['company_phone']) . ' · ' . $regInfo . '</td></tr>';
    $html .= '<tr><td class="muted">Hizmet</td><td>' . view_e((string)$plan['name']) . ' — ' . view_e($featTxt) . ' · '
        . view_e($storeName) . ' · <strong>tek mağaza kullanım hakkı</strong></td></tr>';
    $html .= '<tr><td class="muted">Dönem ve bedel</td><td>' . ($period === 'yearly' ? 'Yıllık' : 'Aylık') . ' · '
        . '<strong>vergiler dahil toplam: ' . number_format($total, 2, ',', '.') . ' ₺</strong>'
        . (!empty($quote['ok']) && (float)$quote['discount'] > 0 ? ' (liste fiyatı ' . number_format((float)$quote['list_price'], 2, ',', '.') . ' ₺ − indirim ' . number_format((float)$quote['discount'], 2, ',', '.') . ' ₺)' : '')
        . ' · Ödeme yöntemi: ' . view_e($provider) . '</td></tr>';
    $html .= '<tr><td class="muted">Başlangıç / bitiş</td><td>Ödeme doğrulandığında dijital erişim başlar. Dönem: ' . $start . ' – ' . $end . '</td></tr>';
    $html .= '<tr><td class="muted">Yenileme / iptal</td><td>' . view_e($renew)
        . ' Koşullar: <a href="/hukuki/refund" target="_blank">/hukuki/refund</a></td></tr>';
    $html .= '<tr><td class="muted">Cayma / iade</td><td>Tüketici işlemlerinde uygulanabilir 14 günlük cayma hakkı ve iade
        koşulları <a href="/hukuki/refund" target="_blank">İptal, Cayma ve İade Politikası</a>\'nda; sözleşmenin tam metni
        <a href="/hukuki/distance_sales" target="_blank">Mesafeli Satış Sözleşmesi</a>\'nde.</td></tr>';
    $html .= '<tr><td class="muted">Şikâyet / hak arama</td><td>info@covisca.com · Tüketici uyuşmazlıklarında görev ve
        parasal sınır kurallarına göre tüketici hakem heyeti veya tüketici mahkemesi</td></tr>';
    $html .= '</table>';
    $html .= '<label style="display:flex;gap:8px;align-items:flex-start;margin-top:10px;font-weight:400">'
        . '<input type="checkbox" name="pre_billing_consent" value="1" required style="width:auto;margin-top:3px">'
        . '<span><strong>"Ön Bilgilendirme Formunu ve Mesafeli Satış Sözleşmesini okudum."</strong> — '
        . 'Bu sayfadaki bilgileri saklayabilirsiniz; onayınız hesabınızda kayda geçer.</span></label>';
    $html .= '</div>';
    return $html;
}

/** Tutar bağlama: onaylanan tutar ile güncel teklif aynı kuruşta mı? */
function app_checkout_verify_amount(array $quote, string $postedAmount): bool {
    if (empty($quote['ok'])) return false;
    $posted = str_replace([',', ' '], '', $postedAmount);
    if ($posted === '' || !is_numeric($posted)) return false;
    return abs((float)$quote['amount'] - (float)$posted) < 0.005;
}

/**
 * Ödeme oturumuna kabul kaydı: müşterinin gördüğü Ön Bilgilendirme içeriği (okunabilir metin)
 * + kabul edilen tüm sözleşme sürümleri. KVKK kanıt zinciri için saklanır.
 */
function app_checkout_record_consent(PDO $db, string $token, array $plan, int $integrationId,
                                     string $period, array $quote, string $coupon): void {
    $html = app_pre_billing_html($db, $plan, $integrationId, $period, $quote);
    $text = html_entity_decode(trim((string)preg_replace('/\s+/u', ' ', strip_tags($html))), ENT_QUOTES, 'UTF-8');
    $versions = [];
    foreach (COVISCA_LEGAL_KINDS as $k) {
        $row = legal_current($db, $k);
        $versions[$k] = (string)($row['version'] ?? '');
    }
    $db->prepare('UPDATE payment_checkouts SET pre_billing_json = ?, consent_versions_json = ? WHERE token = ?')
        ->execute([
            json_encode([
                'text' => $text,
                'total' => round((float)$quote['amount'], 2),
                'list_price' => round((float)($quote['list_price'] ?? 0), 2),
                'discount' => round((float)($quote['discount'] ?? 0), 2),
                'coupon' => trim($coupon),
                'plan' => (string)$plan['code'],
                'period' => $period,
                'integration_id' => $integrationId,
                'accepted_at' => gmdate('Y-m-d H:i:s') . ' UTC',
            ], JSON_UNESCAPED_UNICODE),
            json_encode($versions, JSON_UNESCAPED_UNICODE),
            $token,
        ]);
}

/** /panel/abonelik/satin-al — iki adım: 1) kupon+profil → ön bilgilendirme önizlemesi; 2) onay → checkout */
function app_checkout_page(PDO $db): void {
    $uid = app_require_user();
    $planCode = (string)($_GET['plan'] ?? $_POST['plan'] ?? '');
    $period = (string)($_GET['period'] ?? $_POST['period'] ?? 'monthly');
    if (!in_array($period, ['monthly', 'yearly'], true)) $period = 'monthly';
    $plan = sub_plan($db, $planCode);
    if ($plan === null || (int)$plan['is_public'] !== 1) {
        flash_set('bad', 'Paket bulunamadı.');
        header('Location: /panel/abonelik');
        exit;
    }

    $stores = $db->prepare('SELECT * FROM integrations WHERE user_id = ? ORDER BY id');
    $stores->execute([$uid]);
    $stores = $stores->fetchAll(PDO::FETCH_ASSOC);
    if (!$stores) {
        flash_set('warn', 'Önce bir mağaza bağlayın.');
        header('Location: /panel/entegrasyon');
        exit;
    }
    $integrationId = (int)($_GET['store'] ?? $_POST['integration_id'] ?? $stores[0]['id']);
    $owned = false;
    foreach ($stores as $s) if ((int)$s['id'] === $integrationId) $owned = true;
    if (!$owned) { $integrationId = (int)$stores[0]['id']; }

    $profile = billing_profile($db, $uid) ?? [];
    $error = '';
    $previewReady = false;   // adım 2: ön bilgilendirme + onay ekranı
    $amountChanged = false;
    $postedCoupon = (string)($_POST['coupon'] ?? '');
    $postedAmount = (string)($_POST['expected_amount'] ?? '');
    $op = (string)($_POST['op'] ?? 'preview');
    $quote = [];

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            $error = 'Oturum doğrulaması başarısız.';
        } else {
            $saved = billing_profile_save($db, $uid, [
                'name' => (string)($_POST['name'] ?? ''),
                'surname' => (string)($_POST['surname'] ?? ''),
                'gsm' => (string)($_POST['gsm'] ?? ''),
                'identity_number' => (string)($_POST['identity_number'] ?? ''),
                'address' => (string)($_POST['address'] ?? ''),
                'city' => (string)($_POST['city'] ?? ''),
                'country' => (string)($_POST['country'] ?? 'Türkiye'),
            ]);
            if (empty($saved['ok'])) {
                $error = (string)($saved['error'] ?? 'Bilgiler kaydedilemedi.');
            } else {
                $profile = billing_profile($db, $uid) ?? [];
                // Kupon onaydan ÖNCE uygulanır; müşteri kesin tutarı görür.
                $quote = billing_quote($db, $uid, $plan, $period, $postedCoupon);
                if (empty($quote['ok'])) {
                    $error = (string)($quote['error'] ?? 'Fiyat hesaplanamadı.');
                } elseif ($op === 'confirm') {
                    if ((string)($_POST['pre_billing_consent'] ?? '') !== '1') {
                        $error = 'Ödeme için Ön Bilgilendirme Formunu ve Mesafeli Satış Sözleşmesini okuduğunuzu onaylamanız gerekir.';
                    }
                    // Onay bağlama: kabul edilen tutar ≠ güncel tutar ise yeniden onay zorunlu.
                    elseif (!app_checkout_verify_amount($quote, $postedAmount)) {
                        $amountChanged = true;
                        $error = 'Tutar değişti — güncel tutar (' . number_format((float)$quote['amount'], 2, ',', '.')
                            . ' ₺) için Ön Bilgilendirmeyi yeniden onaylamanız gerekir.';
                    } else {
                        // Onay kayda geçer: distance_sales + subscription sürümleri.
                        consents_record($db, $uid, 'distance_sales', 'checkout', verify_client_ip());
                        consents_record($db, $uid, 'subscription', 'checkout', verify_client_ip());
                        $co = billing_checkout_create($db, $uid, $integrationId, (string)$plan['code'], $period, $postedCoupon);
                        if (!empty($co['ok'])) {
                            app_checkout_record_consent($db, (string)$co['token'], $plan, $integrationId, $period, $quote, $postedCoupon);
                        }
                        if (empty($co['ok'])) {
                            $error = (string)($co['error'] ?? 'Ödeme başlatılamadı.');
                        } elseif (!empty($co['redirect_url'])) {
                            header('Location: ' . $co['redirect_url']);
                            exit;
                        } elseif (!empty($co['html'])) {
                            // iyzico barındırılan ödeme formu (kart bilgisi Covisca'ya girmez).
                            app_layout_start('Ödeme', '/panel/abonelik', ['email' => app_user_email($db, $uid)]);
                            app_page_head('Güvenli ödeme', 'Kart bilgileriniz yalnızca ödeme sağlayıcısında işlenir');
                            echo '<div class="card">' . $co['html'] . '</div>';
                            app_layout_end();
                            return;
                        } else {
                            $error = 'Ödeme formu alınamadı.';
                        }
                    }
                } else {
                    $previewReady = true; // adım 1 tamam → ön bilgilendirme önizlemesi
                }
            }
        }
    } else {
        $quote = billing_quote($db, $uid, $plan, $period, '');
    }
    if ($quote === []) $quote = billing_quote($db, $uid, $plan, $period, $postedCoupon);
    $amount = !empty($quote['ok']) ? (float)$quote['amount'] : 0.0;
    if ($amountChanged) { $previewReady = true; } // değişen tutar için yeni onay ekranı

    $email = app_user_email($db, $uid);
    app_layout_start('Ödeme', '/panel/abonelik', ['email' => $email]);
    app_page_head('Abonelik satın al', view_e((string)$plan['name']) . ' · ' . ($period === 'yearly' ? 'Yıllık' : 'Aylık'));
    flash_render();
    if ($error !== '') echo '<div class="alert bad">' . view_e($error) . '</div>';
    ?>
    <div class="card">
      <div class="card-head"><h3><?= view_e((string)$plan['name']) ?></h3>
        <span style="margin-left:auto"><?= number_format($amount, 2, ',', '.') ?> ₺ / <?= $period === 'yearly' ? 'yıl' : 'ay' ?></span>
      </div>
      <?php if (!payment_ready()): ?>
        <div class="alert warn">
          Ödeme sağlayıcısı yapılandırılmadı. Yönetici <code>PAYMENT_PROVIDER</code> ve sağlayıcı anahtarlarını tanımlamalı.
        </div>
      <?php endif; ?>
      <?= payment_logos_html($db) ?>
      <form method="post" action="/panel/abonelik/satin-al">
        <?= csrf_field() ?>
        <input type="hidden" name="plan" value="<?= view_e((string)$plan['code']) ?>">
        <input type="hidden" name="period" value="<?= view_e($period) ?>">
        <input type="hidden" name="integration_id" value="<?= (int)$integrationId ?>">
        <input type="hidden" name="op" value="<?= $previewReady ? 'confirm' : 'preview' ?>">
        <?php if ($previewReady): ?><input type="hidden" name="expected_amount" value="<?= number_format($amount, 2, '.', '') ?>"><?php endif; ?>
        <input type="hidden" name="coupon" value="<?= view_e($postedCoupon) ?>">

        <?php if (!$previewReady): ?>
          <h4 style="margin:10px 0 8px">Mağaza</h4>
          <div class="field" style="max-width:420px">
            <select class="input" name="integration_id">
              <?php foreach ($stores as $s): ?>
                <option value="<?= (int)$s['id'] ?>" <?= (int)$s['id'] === $integrationId ? 'selected' : '' ?>>
                  <?= view_e((string)($s['store_name'] ?: ('Mağaza #' . $s['seller_id']))) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <div class="hint">Her abonelik tek mağaza içindir.</div>
          </div>

          <h4 style="margin:16px 0 8px">Fatura bilgileri</h4>
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px">
            <div class="field" style="margin:0"><label for="name">Ad</label><input class="input" id="name" name="name" value="<?= view_e((string)($profile['name'] ?? '')) ?>" required></div>
            <div class="field" style="margin:0"><label for="surname">Soyad</label><input class="input" id="surname" name="surname" value="<?= view_e((string)($profile['surname'] ?? '')) ?>" required></div>
            <div class="field" style="margin:0"><label for="gsm">Telefon</label><input class="input" id="gsm" name="gsm" placeholder="+905555555555" value="<?= view_e((string)($profile['gsm'] ?? '')) ?>" required></div>
            <div class="field" style="margin:0"><label for="identity_number">Kimlik No</label><input class="input" id="identity_number" name="identity_number" inputmode="numeric" maxlength="11" value="<?= view_e((string)($profile['identity_number'] ?? '')) ?>" required></div>
            <div class="field" style="margin:0"><label for="city">Şehir</label><input class="input" id="city" name="city" value="<?= view_e((string)($profile['city'] ?? '')) ?>" required></div>
            <div class="field" style="margin:0"><label for="country">Ülke</label><input class="input" id="country" name="country" value="<?= view_e((string)($profile['country'] ?? 'Türkiye')) ?>"></div>
          </div>
          <div class="field"><label for="address">Adres</label><input class="input" id="address" name="address" value="<?= view_e((string)($profile['address'] ?? '')) ?>" required></div>
          <div class="field" style="max-width:260px"><label for="coupon">Kupon kodu (isteğe bağlı)</label><input class="input" id="coupon" name="coupon" value="<?= view_e($postedCoupon) ?>"></div>

          <div class="alert" style="margin:10px 0">
            Kupon kodunuz <strong>bu adımda uygulanır</strong>; bir sonraki adımda vergiler dahil kesin tutarı
            Ön Bilgilendirme Formu ile görüp onaylarsınız. Kart bilgileriniz Covisca veritabanına
            <strong>kaydedilmez</strong>; ödeme sağlayıcısının güvenli formunda işlenir.
          </div>

          <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
            <button class="btn" type="submit" <?= payment_ready() ? '' : 'disabled' ?>>Devam et — kesin tutarı gör</button>
            <a class="btn btn-ghost" href="/panel/abonelik">Vazgeç</a>
          </div>

        <?php else: ?>
          <div class="alert ok" style="margin:10px 0">
            Kupon <?= trim($postedCoupon) !== '' ? '<strong>' . view_e($postedCoupon) . '</strong> uygulandı ·' : '' ?>
            tahsil edilecek <strong>kesin tutar: <?= number_format($amount, 2, ',', '.') ?> ₺</strong> (vergiler dahil).
            <?php if ($amountChanged): ?>Tutar değiştiği için onayınız yenilendi<?php endif; ?>
          </div>
          <?= app_pre_billing_html($db, $plan, $integrationId, $period, $quote) ?>
          <div class="alert" style="margin:10px 0">
            Kart bilgileriniz Covisca veritabanına <strong>kaydedilmez</strong>; ödeme sağlayıcısının güvenli formunda işlenir.
          </div>
          <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
            <button class="btn" type="submit" <?= payment_ready() ? '' : 'disabled' ?>>Ödeme yap ve aboneliği başlat — <?= number_format($amount, 2, ',', '.') ?> ₺</button>
            <a class="btn btn-ghost" href="/panel/abonelik/satin-al?plan=<?= view_e((string)$plan['code']) ?>&period=<?= view_e($period) ?>">Geri dön (kuponu değiştir)</a>
          </div>
        <?php endif; ?>
      </form>
    </div>

    <?php if (!$previewReady && !empty($quote['ok']) && (float)$quote['discount'] > 0): ?>
      <div class="card"><p class="small">Kupon indirimi: <strong><?= number_format((float)$quote['discount'], 2, ',', '.') ?> ₺</strong>
        · Liste fiyatı: <?= number_format((float)$quote['list_price'], 2, ',', '.') ?> ₺ · Kesin tutar: <strong><?= number_format($amount, 2, ',', '.') ?> ₺</strong></p></div>
    <?php endif; ?>
    <?php
    app_layout_end();
}

/** /odeme/sonuc — yalnız sunucu doğrulaması sonrası durum gösterir. */
function app_payment_result(PDO $db): void {
    $uid = app_require_user();
    $token = (string)($_GET['token'] ?? '');
    $checkout = billing_checkout_by_token($db, $token);
    if ($checkout === null || (int)$checkout['user_id'] !== $uid) {
        flash_set('bad', 'Ödeme oturumu bulunamadı.');
        header('Location: /panel/abonelik');
        exit;
    }

    // iyzico: tarayıcı dönüşünde yalnızca abonelik referansı eşlenir; süre UZATILMAZ.
    if ((string)$checkout['provider'] === 'iyzico' && (string)$checkout['status'] === 'pending') {
        $verify = payment_provider()->verifyPayment($token);
        if (!empty($verify['ok']) && ($verify['status'] ?? '') === 'success' && !empty($verify['subscription_ref'])) {
            $sub = sub_for_integration($db, (int)$checkout['integration_id']);
            if ($sub !== null && (string)($sub['provider_subscription_ref'] ?? '') === '') {
                $db->prepare('UPDATE subscriptions SET provider_subscription_ref = ?, updated_at = ? WHERE id = ?')
                    ->execute([(string)$verify['subscription_ref'], billing_now(), (int)$sub['id']]);
            }
        }
    }

    $checkout = billing_checkout_by_token($db, $token) ?? $checkout;
    $status = (string)$checkout['status'];

    $email = app_user_email($db, $uid);
    app_layout_start('Ödeme sonucu', '/panel/abonelik', ['email' => $email]);
    app_page_head('Ödeme sonucu', 'Abonelik durumu sunucu doğrulamasıyla güncellenir');

    if ($status === 'paid') {
        echo '<div class="alert ok"><div><strong>Ödeme alındı.</strong> Aboneliğiniz aktif. Fatura e-posta ile gönderildi.</div></div>';
    } elseif ($status === 'failed') {
        echo '<div class="alert bad"><div><strong>Ödeme tamamlanamadı.</strong> Kartınızdan çekim yapılmadı veya işlem reddedildi.</div></div>';
    } else {
        echo '<div class="alert warn"><div><strong>Ödeme onayı bekleniyor.</strong> Sağlayıcı bildirimi birkaç saniye içinde işlenecek. Bu sayfayı yenileyebilirsiniz.</div></div>';
    }

    echo '<p style="margin-top:14px"><a class="btn" href="/panel/abonelik">Aboneliğe dön</a></p>';
    app_layout_end();
}

/** /odeme/mock — yalnız mock sağlayıcı (test). */
function app_mock_pay_page(PDO $db): void {
    if (payment_provider()->code() !== 'mock') {
        http_response_code(404);
        exit('Bulunamadı');
    }
    $uid = covisca_current_user();
    if ($uid === null) { header('Location: /giris'); exit; }
    $token = (string)($_GET['token'] ?? $_POST['token'] ?? '');
    $checkout = billing_checkout_by_token($db, $token);
    if ($checkout === null || (int)$checkout['user_id'] !== $uid) { http_response_code(404); exit('Ödeme oturumu yok'); }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) { http_response_code(400); exit('CSRF'); }
        $outcome = (string)($_POST['outcome'] ?? 'success');
        $r = billing_mock_complete($db, $token, $outcome === 'failure' ? 'failure' : 'success');
        header('Location: /odeme/sonuc?token=' . urlencode($token));
        exit;
    }

    $email = app_user_email($db, (int)$uid);
    app_layout_start('Mock ödeme', '/panel/abonelik', ['email' => $email]);
    app_page_head('Sandbox ödeme', 'Mock sağlayıcı — gerçek kart çekilmez');
    ?>
    <div class="card">
      <p>Tutar: <strong><?= number_format((float)$checkout['amount'], 2, ',', '.') ?> ₺</strong>
         · <?= view_e((string)$checkout['billing_period']) ?></p>
      <form method="post" action="/odeme/mock" style="display:flex;gap:10px;flex-wrap:wrap">
        <?= csrf_field() ?>
        <input type="hidden" name="token" value="<?= view_e($token) ?>">
        <button class="btn" type="submit" name="outcome" value="success">Ödemeyi onayla (mock)</button>
        <button class="btn btn-ghost" type="submit" name="outcome" value="failure">Başarısız göster</button>
      </form>
    </div>
    <?php
    app_layout_end();
}
