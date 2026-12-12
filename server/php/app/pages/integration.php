<?php
declare(strict_types=1);

/*
 * covisca — Entegrasyon: Trendyol API bilgileri, bağlantı durumu, manuel hızlı senkron.
 */

require_once __DIR__ . '/../layout.php';

function app_integration_page(PDO $db): void {
    $uid = app_require_user();
    $mk = 'trendyol';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            flash_set('bad', 'Oturum doğrulaması başarısız. Tekrar deneyin.');
            header('Location: /panel/entegrasyon');
            exit;
        }
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'save') {
            $r = handle_integration_save($db, $uid, [
                'marketplace' => $mk,
                'seller_id' => (string)($_POST['seller_id'] ?? ''),
                'api_key' => (string)($_POST['api_key'] ?? ''),
                'api_secret' => (string)($_POST['api_secret'] ?? ''),
                'store_name' => (string)($_POST['store_name'] ?? ''),
            ]);
            if (empty($r['ok'])) {
                flash_set('bad', (string)($r['error'] ?? 'Kaydedilemedi.'));
            } elseif (!empty($r['connected'])) {
                flash_set('ok', 'Bağlantı doğrulandı ve kaydedildi.');
            } else {
                flash_set('warn', 'Bilgiler kaydedildi ama bağlantı doğrulanamadı: ' . (string)($r['error'] ?? ''));
            }
            header('Location: /panel/entegrasyon');
            exit;
        }

        if ($action === 'sync') {
            $creds = integration_credentials($db, $uid, $mk);
            if ($creds === null) {
                flash_set('bad', 'Önce API bilgilerini kaydedin.');
                header('Location: /panel/entegrasyon');
                exit;
            }
            $st = $db->prepare("SELECT id FROM integrations WHERE user_id = ? AND marketplace = ?");
            $st->execute([$uid, $mk]);
            $id = (int)$st->fetchColumn();

            @set_time_limit(900);
            @ini_set('memory_limit', '1024M');
            // TAM senkron: ürünler + siparişler + faturalar (müşteri butona basınca ürünleri bekler)
            $r = sync_trendyol($db, $uid, $creds, $id, null, ['products' => true, 'windows' => COVISCA_ORDER_WINDOWS, 'invoices' => true]);
            if (!empty($r['ok'])) {
                flash_set('ok', 'Senkron tamam: ' . (int)($r['products'] ?? 0) . ' ürün, ' . (int)($r['orders'] ?? 0) . ' sipariş güncellendi.');
            } else {
                flash_set('bad', 'Senkron başarısız. Ayrıntı: ' . (string)($r['error'] ?? 'bilinmeyen hata'));
            }
            header('Location: /panel/entegrasyon');
            exit;
        }
    }

    $st = $db->prepare('SELECT seller_id, store_name, status, last_error, last_sync_at, last_full_sync_at FROM integrations WHERE user_id = ? AND marketplace = ? ORDER BY id LIMIT 1');
    $st->execute([$uid, $mk]);
    $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;

    $email = app_user_email($db, $uid);
    app_layout_start('Entegrasyon', '/panel/entegrasyon', ['email' => $email]);
    app_page_head('Entegrasyon', 'Trendyol API bağlantısı ve senkron durumu');
    flash_render();
    ?>

    <div class="kpi-grid" style="grid-template-columns:repeat(3,minmax(0,1fr))">
      <div class="kpi">
        <div class="kpi-label">Bağlantı durumu</div>
        <div class="kpi-value" style="font-size:18px">
          <?php if ($row === null): ?>
            <span class="badge warn">kurulmadı</span>
          <?php elseif (($row['status'] ?? '') === 'ok'): ?>
            <span class="badge ok">çalışıyor</span>
          <?php else: ?>
            <span class="badge bad">hata</span>
          <?php endif; ?>
        </div>
        <div class="kpi-foot"><?= $row !== null ? 'Satıcı ID: ' . view_e((string)$row['seller_id']) : 'API bilgisi bekleniyor' ?></div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Son senkron</div>
        <div class="kpi-value" style="font-size:18px"><?= view_date((string)($row['last_sync_at'] ?? ''), true) ?></div>
        <div class="kpi-foot">Saatlik cron ile otomatik</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Son tam senkron</div>
        <div class="kpi-value" style="font-size:18px"><?= view_date((string)($row['last_full_sync_at'] ?? ''), true) ?></div>
        <div class="kpi-foot">Ürün kataloğu + 98 gün</div>
      </div>
    </div>

    <?php if ($row !== null && ($row['status'] ?? '') !== 'ok' && !empty($row['last_error'])): ?>
      <div class="alert bad"><div><strong>Son hata:</strong> <?= view_e((string)$row['last_error']) ?></div></div>
    <?php endif; ?>

    <div class="card">
      <div class="card-head"><h3>Trendyol API bilgileri</h3></div>
      <p class="small muted" style="margin-bottom:14px">
        Güvenlik için kayıtlı anahtarlar gösterilmez. Değiştirmek için yeni bilgileri gir ve kaydet.
      </p>
      <form method="post" action="/panel/entegrasyon">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <div class="field">
          <label for="seller_id">Satıcı ID</label>
          <input class="input" id="seller_id" name="seller_id" value="<?= view_e((string)($row['seller_id'] ?? '')) ?>" placeholder="örn. 1234567" required>
        </div>
        <div class="field">
          <label for="store_name">Mağaza adı</label>
          <input class="input" id="store_name" name="store_name" maxlength="120"
                 value="<?= view_e((string)($row['store_name'] ?? '')) ?>" placeholder="örn. Aura Tekstil">
          <div class="hint">E-postalarda ve raporlarda görünür. Boş bırakılırsa satıcı ID kullanılır.</div>
        </div>
        <div class="field">
          <label for="api_key">API Key</label>
          <input class="input" id="api_key" name="api_key" type="password" autocomplete="off" placeholder="••••••••" required>
        </div>
        <div class="field">
          <label for="api_secret">API Secret</label>
          <input class="input" id="api_secret" name="api_secret" type="password" autocomplete="off" placeholder="••••••••" required>
        </div>
        <button class="btn" type="submit">Kaydet ve bağlantıyı doğrula</button>
      </form>
    </div>

    <div class="card">
      <div class="card-head">
        <h3>Senkron</h3>
        <span class="spacer"></span>
        <form method="post" action="/panel/entegrasyon" class="inline">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="sync">
          <button class="btn btn-dark btn-sm" type="submit" <?= $row === null ? 'disabled' : '' ?>>Şimdi hızlı senkron</button>
        </form>
      </div>
      <p class="small muted">
        Hızlı senkron son 7 günün siparişlerini ve durum değişikliklerini çeker (tahmini komisyonları da düzeltir).
        Ürün kataloğu ve kargo faturaları günde bir kez tam senkronda alınır.
      </p>
      <div class="breakdown" style="margin-top:12px">
        <div class="b-item"><span class="b-label">Hızlı senkron</span><span class="b-value">saatte 1 · otomatik</span></div>
        <div class="b-item"><span class="b-label">Tam senkron</span><span class="b-value">günde 1 · 20 saatten eskiyse</span></div>
        <div class="b-item"><span class="b-label">Manuel</span><span class="b-value">bu ekrandan</span></div>
      </div>
    </div>

    <div class="card">
      <div class="card-head"><h3>Hepsiburada</h3></div>
      <p class="small muted">
        Hepsiburada entegrasyonu sıradaki fazda açılacak. Önemli kısıt: Hepsiburada, API bilgisi
        girildiği tarihten sonraki siparişleri verir; geçmiş siparişler çekilemez.
      </p>
    </div>
    <?php

    app_layout_end();
}
