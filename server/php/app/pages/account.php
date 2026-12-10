<?php
declare(strict_types=1);

/*
 * covisca — hesabım / veri hakları (Aşama 3).
 *   app_account_page():    /panel/hesabim   — pazarlama izni, rıza kayıtları, silme talebi
 *   app_account_export():  /panel/verilerim — KVKK m.11 veri dışa aktarım (JSON indirme)
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/experience.php';

/** /panel/hesabim */
function app_account_page(PDO $db): void {
    $uid = app_require_user();
    $email = app_user_email($db, $uid);
    $error = '';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            $error = 'Oturum doğrulaması başarısız.';
        } else {
            $action = (string)($_POST['action'] ?? '');
            if ($action === 'marketing') {
                marketing_consent_set($db, $uid, (string)($_POST['granted'] ?? '') === '1');
                flash_set('ok', (string)($_POST['granted'] ?? '') === '1'
                    ? 'Pazarlama izni verildi (dilediğiniz an geri alabilirsiniz).'
                    : 'Pazarlama izni kaldırıldı.');
                header('Location: /panel/hesabim');
                exit;
            }
            if ($action === 'delete_request') {
                $r = account_deletion_request($db, $uid, (string)($_POST['reason'] ?? ''), 'user');
                if (!empty($r['ok'])) {
                    flash_set('warn', 'Silme talebiniz oluşturuldu. Aktif aboneliklerinizde otomatik yenileme durduruldu; '
                        . 'dönem sonuna kadar erişim sürer. Talep ' . (string)$r['scheduled_at'] . ' UTC itibarıyla işlenir.');
                } else {
                    flash_set('bad', (string)($r['error'] ?? 'Talep oluşturulamadı.'));
                }
                header('Location: /panel/hesabim');
                exit;
            }
            if ($action === 'delete_cancel') {
                $r = account_deletion_cancel($db, $uid);
                flash_set($r['ok'] ? 'ok' : 'bad', $r['ok'] ? 'Silme talebiniz iptal edildi.' : (string)($r['error'] ?? ''));
                header('Location: /panel/hesabim');
                exit;
            }
        }
    }

    $pending = account_deletion_status($db, $uid);
    app_layout_start('Hesabım', '/panel/hesabim', ['email' => $email]);
    app_page_head('Hesabım', 'Pazarlama izni, veri hakları ve hesap silme');
    flash_render();
    if ($error !== '') echo '<div class="alert bad">' . view_e($error) . '</div>';
    ?>
    <div class="card">
      <h3>Pazarlama izni</h3>
      <p class="small muted">Varsayılan: kapalı. Dilerseniz kampanya/duyuru e-postaları için ayrı izin verin.</p>
      <form method="post" action="/panel/hesabim" style="display:flex;gap:10px;align-items:center">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="marketing">
        <input type="hidden" name="granted" value="<?= marketing_consent($db, $uid) ? '0' : '1' ?>">
        <button class="btn <?= marketing_consent($db, $uid) ? 'ghost' : '' ?>" type="submit">
          <?= marketing_consent($db, $uid) ? 'Pazarlama iznini kaldır' : 'Pazarlama izni ver' ?>
        </button>
        <span class="small muted">Durum: <?= marketing_consent($db, $uid) ? 'izinli' : 'kapalı' ?></span>
      </form>
    </div>

    <div class="card" style="margin-top:14px">
      <h3>Verilerim</h3>
      <p class="small muted">Hesap, abonelik, ödeme, sipariş özeti, destek ve rıza kayıtlarınızı JSON olarak indirin (KVKK m.11).</p>
      <a class="btn" href="/panel/verilerim">Verilerimi indir (JSON)</a>
    </div>

    <div class="card" style="margin-top:14px">
      <h3>Sözleşme kabullerim</h3>
      <?php $cons = consents_of($db, $uid); ?>
      <?php if (!$cons): ?><p class="small muted">Kayıt yok.</p><?php endif; ?>
      <?php if ($cons): ?>
      <table><thead><tr><th>Metin</th><th>Sürüm</th><th>Kaynak</th><th>Tarih (UTC)</th></tr></thead><tbody>
        <?php foreach ($cons as $c): ?>
          <tr><td class="small"><?= view_e((string)$c['kind']) ?></td><td class="small"><?= view_e((string)$c['version']) ?></td>
              <td class="small"><?= view_e((string)$c['source']) ?></td><td class="small muted"><?= view_e((string)$c['created_at']) ?></td></tr>
        <?php endforeach; ?>
      </tbody></table>
      <?php endif; ?>
    </div>

    <div class="card" style="margin-top:14px">
      <h3>Hesap silme talebi</h3>
      <?php if ($pending !== null): ?>
        <div class="alert warn">
          Açık talep var — planlanan işleme: <?= view_e((string)$pending['scheduled_at']) ?> UTC (<?= COVISCA_DELETE_GRACE_DAYS ?> gün bekleme).
          Bu süre içinde iptal edebilirsiniz. İşlemde: kimlik verileriniz anonimleşir, API anahtarlarınız imha edilir,
          tüm oturumlarınız kapatılır; finans kayıtları yasal saklama için anonim olarak kalır.
        </div>
        <form method="post" action="/panel/hesabim">
          <?= csrf_field() ?><input type="hidden" name="action" value="delete_cancel">
          <button class="btn ghost" type="submit">Silme talebini iptal et</button>
        </form>
      <?php else: ?>
        <p class="small muted">Silme talebi oluşturursanız aktif aboneliklerinizde otomatik yenileme durdurulur;
          dönem sonuna kadar erişim sürer. Veriler <?= COVISCA_DELETE_GRACE_DAYS ?> gün bekleme süresi sonunda
          anonimleştirilir (finans kayıtları yasal saklama için anonim kalır; eski yedeklerdeki kopyalar
          yedek rotasyonuna kadar bulunabilir).</p>
        <form method="post" action="/panel/hesabim">
          <?= csrf_field() ?><input type="hidden" name="action" value="delete_request">
          <div class="field"><label>Sebep (isteğe bağlı)</label><textarea class="input" name="reason" rows="2" maxlength="300"></textarea></div>
          <button class="btn" type="submit">Hesap silme talebi oluştur</button>
        </form>
      <?php endif; ?>
    </div>
<?php
    app_layout_end();
}

/** /panel/verilerim — JSON indirme (kendi verisi; indirme erişimi audit dışı, salt okuma). */
function app_account_export(PDO $db): void {
    $uid = app_require_user();
    $data = account_data_export($db, $uid);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="covisca-verilerim-' . gmdate('Ymd-His') . '.json"');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}
