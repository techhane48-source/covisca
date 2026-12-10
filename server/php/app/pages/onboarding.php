<?php
declare(strict_types=1);

/*
 * covisca — onboarding kurulum sihirbazı (Aşama 3).
 *   app_onboarding_page(): /panel/kurulum — adım adım ilerleme (tamamı gerçek veriden türetilir),
 *   Trendyol API yardım bağlantıları, senkron ilerlemesi, hata çözüm önerileri, deneme süresi durumu.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/experience.php';
require_once __DIR__ . '/../../lib/verify.php';

/** /panel/kurulum */
function app_onboarding_page(PDO $db): void {
    $uid = app_require_user();
    $email = app_user_email($db, $uid);
    $state = onboarding_state($db, $uid);

    app_layout_start('Kurulum Sihirbazı', '/panel/kurulum', ['email' => $email]);
    app_page_head('Kurulum sihirbazı', 'Kaldığınız yerden devam edin — ilerleme gerçek verilerinizden hesaplanır');
    flash_render();
    ?>
    <div class="card">
      <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
        <h3 style="margin:0">İlerleme</h3>
        <div style="flex:1;min-width:160px;height:10px;background:#1b2a44;border-radius:999px;overflow:hidden">
          <div style="width:<?= (int)$state['progress'] ?>%;height:100%;background:#39bdf8"></div>
        </div>
        <strong><?= (int)$state['progress'] ?>%</strong>
      </div>
      <?php if (($state['trial']['trial_ends_at'] ?? '') !== '' && in_array((string)($state['trial']['status'] ?? ''), ['trialing'], true)):
          $end = sub_ts((string)$state['trial']['trial_ends_at']);
          $days = (int)ceil(max(0, $end - time()) / 86400); ?>
        <div class="alert <?= $days <= 2 ? 'warn' : 'ok' ?>" style="margin-top:12px">
          Ücretsiz deneme: başlangıç <?= view_e((string)$state['trial']['trial_started_at']) ?> · bitiş
          <?= view_e((string)$state['trial']['trial_ends_at']) ?> UTC (kalan ≈ <?= $days ?> gün).
          <?php if ($days <= 2): ?> Deneme bitmeden abonelik satın alarak erişimi kesintisiz sürdürün:
            <a href="/panel/abonelik/satin-al">Paket satın al</a><?php endif; ?>
        </div>
      <?php endif; ?>
    </div>

    <?php if ($state['advice'] !== ''): ?>
      <div class="alert warn" style="margin-top:14px">
        <strong>Senkronizasyon sorunu:</strong> <?= view_e($state['advice']) ?>
      </div>
    <?php endif; ?>

    <div class="card" style="margin-top:14px">
      <h3>Adımlar</h3>
      <?php foreach ($state['steps'] as $s): ?>
        <div style="display:flex;gap:10px;align-items:flex-start;padding:10px 0;border-bottom:1px solid rgba(255,255,255,.08)">
          <span style="font-size:18px;<?= $s['done'] ? 'color:#4ade80' : 'color:#8aa2c7' ?>"><?= $s['done'] ? '✓' : '○' ?></span>
          <div style="flex:1">
            <div style="font-weight:600"><?= view_e((string)$s['label']) ?><?= $s['done'] ? '' : ' — bekliyor' ?></div>
            <div class="small muted" style="white-space:pre-wrap"><?= view_e((string)$s['detail']) ?></div>
          </div>
          <a class="btn ghost sm" href="<?= view_e((string)$s['href']) ?>"><?= $s['done'] ? 'Aç' : 'Devam et' ?></a>
        </div>
      <?php endforeach; ?>
    </div>

    <div class="card" style="margin-top:14px">
      <h3>Yardım</h3>
      <ul style="margin:0;padding-left:18px;line-height:2">
        <li><a href="/yardim/trendyol-api-nasil-alinir">Trendyol API bilgileri nasıl alınır?</a></li>
        <li><a href="/yardim/ilk-senkronizasyon">İlk senkronizasyon nasıl çalışır?</a></li>
        <li><a href="/yardim/maliyet-tanima">Ürün maliyetleri nasıl tanımlanır?</a></li>
        <li><a href="/panel/destek">Sorun devam ederse destek talebi oluşturun</a></li>
      </ul>
    </div>
<?php
    app_layout_end();
}
