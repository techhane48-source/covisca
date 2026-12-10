<?php
declare(strict_types=1);

/*
 * covisca — abonelik / premium ekranları.
 *   app_subscription_page() : planlar, deneme durumu, mağaza abonelikleri
 *   app_premium_page()      : yetkisiz özellik için kurumsal premium ekran
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/subscription.php';
require_once __DIR__ . '/../../lib/billing.php';

/** Durum → [etiket, ton]. */
function sub_status_label(string $status): array {
    return match ($status) {
        'trialing' => ['Deneme', 'info'],
        'active' => ['Aktif', 'ok'],
        'past_due' => ['Ödeme bekleniyor', 'warn'],
        'canceled' => ['İptal edildi', 'warn'],
        'expired' => ['Süresi doldu', 'bad'],
        'suspended' => ['Askıda', 'bad'],
        default => ['Abonelik yok', 'muted'],
    };
}

function sub_money(float $v): string {
    return number_format($v, 2, ',', '.') . ' ₺';
}

/** Panelde kullanılan mağaza (ilk entegrasyon) + aboneliği. */
function sub_current_row(PDO $db, int $uid): array {
    $ent = sub_entitlements($db, $uid);
    return $ent;
}

function app_subscription_page(PDO $db): void {
    $uid = app_require_user();
    $notice = '';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            flash_set('bad', 'Oturum doğrulaması başarısız. Tekrar deneyin.');
            header('Location: /panel/abonelik');
            exit;
        }
        $action = (string)($_POST['action'] ?? '');
        $integrationId = (int)($_POST['integration_id'] ?? 0);

        if ($action === 'trial') {
            $r = sub_start_trial($db, $uid, $integrationId);
            flash_set(!empty($r['ok']) ? 'ok' : 'bad', !empty($r['ok'])
                ? '7 günlük ücretsiz denemeniz başladı. İyi kazançlar!'
                : (string)($r['error'] ?? 'Deneme başlatılamadı.'));
        } elseif ($action === 'cancel') {
            $r = sub_cancel($db, $uid, (int)($_POST['subscription_id'] ?? 0));
            flash_set(!empty($r['ok']) ? 'ok' : 'bad', !empty($r['ok'])
                ? 'Aboneliğiniz dönem sonunda kapanacak. Verileriniz korunur.'
                : (string)($r['error'] ?? 'İptal edilemedi.'));
        } elseif ($action === 'change_plan') {
            $r = billing_change_plan($db, $uid, $integrationId, (string)($_POST['plan_code'] ?? ''), (string)($_POST['billing_period'] ?? 'monthly'), 'user');
            if (empty($r['ok'])) {
                flash_set('bad', (string)($r['error'] ?? 'Paket değiştirilemedi.'));
            } elseif (($r['mode'] ?? '') === 'immediate') {
                flash_set('ok', 'Paketiniz yükseltildi. Yeni dönem başladı.');
            } else {
                flash_set('ok', 'Paket düşürme dönem sonunda uygulanacak.');
            }
        } else {
            flash_set('warn', 'Ödeme entegrasyonu ikinci aşamada açılacak.');
        }
        header('Location: /panel/abonelik');
        exit;
    }

    $ent = sub_entitlements($db, $uid);
    $subs = sub_user_subscriptions($db, $uid);
    $plans = sub_plans($db, true);
    $stores = $db->prepare('SELECT * FROM integrations WHERE user_id = ? ORDER BY id');
    $stores->execute([$uid]);
    $stores = $stores->fetchAll(PDO::FETCH_ASSOC);

    $status = (string)$ent['status'];
    [$statusLabel, $statusTone] = sub_status_label($status);
    $daysLeft = sub_days_left($ent['sub']);

    $email = app_user_email($db, $uid);
    app_layout_start('Abonelik', '/panel/abonelik', ['email' => $email]);
    app_page_head('Abonelik', 'Mağaza başına paket, deneme ve faturalandırma');
    flash_render();
    ?>

    <div class="kpi-grid" style="grid-template-columns:repeat(3,minmax(0,1fr))">
      <div class="kpi">
        <div class="kpi-label">Abonelik durumu</div>
        <div class="kpi-value" style="font-size:18px"><span class="badge <?= view_e($statusTone) ?>"><?= view_e($statusLabel) ?></span></div>
        <div class="kpi-foot"><?= $ent['plan'] !== null ? view_e((string)$ent['plan']['name']) : 'Paket seçilmedi' ?></div>
      </div>
      <div class="kpi">
        <div class="kpi-label"><?= $status === 'trialing' ? 'Deneme bitişi' : 'Dönem bitişi' ?></div>
        <div class="kpi-value" style="font-size:18px">
          <?= $ent['sub'] !== null ? view_date((string)($ent['sub']['trial_ends_at'] ?: $ent['sub']['current_period_end']), false) : '—' ?>
        </div>
        <div class="kpi-foot"><?= $status === 'trialing' ? $daysLeft . ' gün kaldı' : ($ent['plan'] !== null && (int)$ent['plan']['grace_days'] > 0 ? (int)$ent['plan']['grace_days'] . ' gün ödeme grace' : '') ?></div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Mağaza</div>
        <div class="kpi-value" style="font-size:18px"><?= $ent['integration'] !== null ? view_e((string)($ent['integration']['store_name'] ?: ('Mağaza #' . $ent['integration']['seller_id']))) : 'Bağlı değil' ?></div>
        <div class="kpi-foot">Her abonelik tek mağaza için geçerlidir</div>
      </div>
    </div>

    <?php if ($status === 'expired' || $status === 'none' || $status === 'suspended'): ?>
      <div class="alert <?= $status === 'suspended' ? 'bad' : 'warn' ?>" style="margin-bottom:14px">
        <div>
          <strong>Premium özellikler kapalı.</strong>
          Geçmiş verileriniz silinmedi; yeniden abonelikle tüm rapor ve araçlara erişiminiz geri açılır.
        </div>
      </div>
    <?php endif; ?>

    <div class="card">
      <div class="card-head"><h3>Mağazalarınız</h3></div>
      <p class="small muted" style="margin-bottom:10px">
        Bir abonelik yalnızca <strong>tek mağaza</strong> için geçerlidir. Aynı hesaptan farklı mağazalar için
        ayrı abonelik başlatabilirsiniz.
      </p>
      <div class="table-wrap"><table class="table">
        <thead><tr><th>Mağaza</th><th>Pazaryeri</th><th>Abonelik</th><th>Bitiş</th><th></th></tr></thead>
        <tbody>
        <?php if (!$stores): ?>
          <tr><td colspan="5" class="small muted" style="padding:20px;text-align:center">Henüz mağaza bağlanmadı. <a href="/panel/entegrasyon">Entegrasyon</a> ekranından ekleyin.</td></tr>
        <?php endif; ?>
        <?php foreach ($stores as $st):
            $s = sub_for_integration($db, (int)$st['id']);
            if ($s !== null) $s = sub_refresh($db, $s);
            $ss = $s !== null ? (string)$s['status'] : 'none';
            [$lab, $tone] = sub_status_label($ss);
            $end = $s !== null ? (string)($s['trial_ends_at'] ?: $s['current_period_end']) : '';
            $trialUsed = sub_trial_used($db, (string)$st['marketplace'], (string)$st['seller_id']);
        ?>
          <tr>
            <td><?= view_e((string)($st['store_name'] ?: ('Mağaza #' . $st['seller_id']))) ?></td>
            <td class="small"><?= view_e((string)$st['marketplace']) ?></td>
            <td><span class="badge <?= view_e($tone) ?>"><?= view_e($lab) ?></span></td>
            <td class="small"><?= $end !== '' ? view_date($end, false) : '—' ?></td>
            <td style="text-align:right">
              <?php if ($ss === 'none' || $ss === 'expired' || $ss === 'canceled'): ?>
                <?php if (!$trialUsed): ?>
                  <form method="post" action="/panel/abonelik" class="inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="trial">
                    <input type="hidden" name="integration_id" value="<?= (int)$st['id'] ?>">
                    <button class="btn btn-ghost btn-sm" type="submit">7 gün ücretsiz dene</button>
                  </form>
                <?php else: ?>
                  <span class="small muted">Deneme kullanıldı</span>
                <?php endif; ?>
              <?php elseif ($ss === 'active' && $s !== null): ?>
                <form method="post" action="/panel/abonelik" class="inline" style="display:flex;gap:6px;justify-content:flex-end;flex-wrap:wrap">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="change_plan">
                  <input type="hidden" name="integration_id" value="<?= (int)$st['id'] ?>">
                  <select class="input" name="plan_code" style="width:auto;padding:4px 8px">
                    <?php foreach ($plans as $p2): if ((int)$p2['id'] === (int)$s['plan_id']) continue; ?>
                      <option value="<?= view_e((string)$p2['code']) ?>"><?= view_e((string)$p2['name']) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <select class="input" name="billing_period" style="width:auto;padding:4px 8px">
                    <option value="monthly">Aylık</option>
                    <option value="yearly">Yıllık</option>
                  </select>
                  <button class="btn btn-ghost btn-sm" type="submit">Paket değiştir</button>
                </form>
                <?php if ((int)$s['cancel_at_period_end'] === 0): ?>
                  <form method="post" action="/panel/abonelik" class="inline" style="margin-top:6px">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="cancel">
                    <input type="hidden" name="subscription_id" value="<?= (int)$s['id'] ?>">
                    <button class="btn btn-ghost btn-sm" type="submit">Dönem sonunda iptal</button>
                  </form>
                <?php else: ?>
                  <div class="small muted" style="margin-top:6px">Dönem sonunda kapanacak</div>
                <?php endif; ?>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>

    <div class="card">
      <div class="card-head"><h3>Paketler</h3>
        <span style="margin-left:auto" class="small muted">Fiyatlar sunucudan (veritabanı) gelir</span>
      </div>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:14px">
        <?php foreach ($plans as $p):
            $feats = sub_plan_features($db, (int)$p['id']);
            $lims = sub_plan_limits($db, (int)$p['id']);
        ?>
          <div style="border:1px solid var(--line,#e6e8ee);border-radius:14px;padding:16px;display:flex;flex-direction:column;gap:10px">
            <div style="display:flex;align-items:center;gap:8px">
              <strong style="font-size:16px"><?= view_e((string)$p['name']) ?></strong>
              <?php if ((string)$p['code'] === 'pro'): ?><span class="badge ok">en kapsamlı</span><?php endif; ?>
            </div>
            <div style="font-size:26px;font-weight:700">
              <?= sub_money((float)$p['price_monthly']) ?><span class="small muted" style="font-weight:400"> / ay</span>
            </div>
            <ul class="small" style="margin:0;padding-left:18px;line-height:1.8">
              <?php foreach ($feats as $fk => $on): if (!$on || !isset(SUB_FEATURES[$fk])) continue; ?>
                <li><?= view_e(SUB_FEATURES[$fk]) ?></li>
              <?php endforeach; ?>
              <li><?= (int)$p['trial_days'] > 0 ? (int)$p['trial_days'] . ' gün ücretsiz deneme' : 'Deneme yok' ?></li>
              <li><?= sub_limit(['limits' => $lims, 'active' => true], 'report_days', 0) ?> günlük rapor geçmişi</li>
            </ul>
            <div style="margin-top:auto">
              <div style="display:flex;gap:8px;flex-wrap:wrap">
                <a class="btn" href="/panel/abonelik/satin-al?plan=<?= view_e((string)$p['code']) ?>&period=monthly" style="flex:1;text-align:center">Aylık al</a>
                <a class="btn btn-ghost" href="/panel/abonelik/satin-al?plan=<?= view_e((string)$p['code']) ?>&period=yearly" style="flex:1;text-align:center">Yıllık al</a>
              </div>
              <div class="small muted" style="margin-top:6px">
                <?= $period === 'yearly' ? '' : '' ?>
                <?php if (!payment_ready()): ?>Ödeme sağlayıcısı yapılandırılmadı.<?php endif; ?>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <?php if ($ent['sub'] !== null):
        $events = sub_events($db, (int)$ent['sub']['id'], 10);
    ?>
      <div class="card">
        <div class="card-head"><h3>Abonelik geçmişi</h3></div>
        <div class="table-wrap"><table class="table">
          <thead><tr><th>Tarih</th><th>Geçiş</th><th>Not</th></tr></thead>
          <tbody>
            <?php foreach ($events as $e): ?>
              <tr>
                <td class="small"><?= view_date((string)$e['created_at'], true) ?></td>
                <td class="mono small"><?= view_e((string)$e['from_status']) ?> → <?= view_e((string)$e['to_status']) ?></td>
                <td class="small muted"><?= view_e((string)$e['reason']) ?></td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$events): ?><tr><td colspan="3" class="small muted">Kayıt yok.</td></tr><?php endif; ?>
          </tbody>
        </table></div>
      </div>
    <?php endif; ?>

    <?php
    app_layout_end();
}

/**
 * Yetkisiz özellik için kurumsal premium ekranı (403).
 * @param string $feature SUB_FEATURES anahtarı
 */
function app_premium_page(PDO $db, string $feature, string $reason = ''): void {
    $uid = covisca_current_user() ?? 0;
    $ent = $uid > 0 ? sub_entitlements($db, $uid) : null;
    $plans = sub_plans($db, true);
    $label = SUB_FEATURES[$feature] ?? 'Premium özellik';
    $email = $uid > 0 ? app_user_email($db, $uid) : '';

    if (!headers_sent()) http_response_code(403);
    app_layout_start('Premium', '/panel/abonelik', ['email' => $email]);
    ?>
    <div style="border-radius:18px;overflow:hidden;background:linear-gradient(140deg,#081426,#0d2a67);color:#fff;padding:34px 30px;position:relative">
      <div style="font-size:11px;letter-spacing:2px;font-weight:700;color:#7ecbff">COVISCA PREMIUM</div>
      <h2 style="margin:10px 0 8px;font-size:30px;line-height:1.2;color:#fff">
        Bu ekran <span style="color:#39bdf8">premium</span> aboneliğe dahil.
      </h2>
      <p style="margin:0;max-width:640px;color:#c7d6ea;line-height:1.6">
        <strong style="color:#fff"><?= view_e($label) ?></strong> özelliği ücretli paketlerde açılır.
        <?= $reason !== '' ? view_e($reason) : 'Mevcut verileriniz silinmez; abonelik başladığında tüm geçmişinizle birlikte erişim geri açılır.' ?>
      </p>
      <div style="display:flex;gap:10px;margin-top:20px;flex-wrap:wrap">
        <a class="btn" href="/panel/abonelik" style="background:#229bff;border-color:#229bff;color:#fff">Paketleri görüntüle</a>
        <a class="btn btn-ghost" href="/panel" style="color:#c7d6ea;border-color:#2a4a7a">Panele dön</a>
      </div>
    </div>

    <div class="card" style="margin-top:16px">
      <div class="card-head"><h3>Neler açılır?</h3></div>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px">
        <?php foreach ($plans as $p):
            $feats = sub_plan_features($db, (int)$p['id']);
        ?>
          <div style="border:1px solid var(--line,#e6e8ee);border-radius:12px;padding:14px">
            <div style="font-weight:700;margin-bottom:6px"><?= view_e((string)$p['name']) ?> · <?= sub_money((float)$p['price_monthly']) ?>/ay</div>
            <ul class="small" style="margin:0;padding-left:16px;line-height:1.7">
              <?php foreach ($feats as $fk => $on): if (!$on || !isset(SUB_FEATURES[$fk])) continue; ?>
                <li><?= view_e(SUB_FEATURES[$fk]) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endforeach; ?>
      </div>
      <p class="small muted" style="margin-top:12px">
        Ödeme sağlayıcısı ikinci aşamada bağlanacak. Şu anda yalnızca 7 günlük ücretsiz deneme başlatılabilir.
      </p>
    </div>
    <?php
    app_layout_end();
}
