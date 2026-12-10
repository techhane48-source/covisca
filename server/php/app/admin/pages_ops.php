<?php
declare(strict_types=1);

/*
 * covisca — Super Admin: finans, e-posta, entegrasyon, sistem, destek, personel, site.
 */

require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/../../lib/subscription.php';
require_once __DIR__ . '/../../lib/billing.php';
require_once __DIR__ . '/../../lib/payment_admin.php';
require_once __DIR__ . '/../../lib/mail.php';
require_once __DIR__ . '/../../lib/mail_events.php';
require_once __DIR__ . '/../../lib/sync.php';
require_once __DIR__ . '/../../lib/sync_run.php';

function admin_csv(string $filename, array $header, array $rows): never {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, $header, ';');
    foreach ($rows as $r) fputcsv($out, $r, ';');
    fclose($out);
    exit;
}

/* ---------------- Finans ---------------- */

function admin_finance_page(PDO $db): void {
    $admin = admin_require($db, 'finance.view');
    $msg = '';
    $tab = (string)($_GET['tab'] ?? 'gelir');

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!admin_can($db, $admin, 'finance.manage')) { http_response_code(403); exit; }
        if (!admin_csrf_valid($_POST['_csrf'] ?? null)) { $msg = 'CSRF hatası.'; }
        else {
            admin_reauth_require($db);
            $action = (string)($_POST['action'] ?? '');
            if ($action === 'expense') {
                $r = admin_expense_add($db, $_POST, (string)$admin['email']);
                $msg = !empty($r['ok']) ? 'Gider kaydedildi.' : (string)($r['error'] ?? '');
            } elseif ($action === 'fee') {
                $r = admin_provider_fee_set($db, (int)$_POST['payment_id'], (float)str_replace(',', '.', (string)$_POST['fee']), (string)($_POST['note'] ?? ''));
                $msg = !empty($r['ok']) ? 'Sağlayıcı komisyonu kaydedildi.' : (string)($r['error'] ?? '');
            } elseif ($action === 'refund') {
                admin_reauth_require($db);
                $r = billing_refund($db, (int)$_POST['payment_id'], (float)str_replace(',', '.', (string)$_POST['amount']), (string)($_POST['reason'] ?? ''), (string)$admin['email']);
                $msg = !empty($r['ok']) ? 'İade kaydedildi: ' . (string)($r['payment_status'] ?? '') : (string)($r['error'] ?? 'İade yapılamadı.');
                if (!empty($r['ok'])) admin_notify_security($db, (int)$admin['id'], 'finance_refund', 'Kritik finansal işlem: iade', 'Payment #' . (int)$_POST['payment_id'] . ' • Tutar: ' . (string)($_POST['amount'] ?? ''));
            } elseif ($action === 'reconcile') {
                $r = billing_reconcile($db, (string)($_POST['from'] ?? ''), (string)($_POST['to'] ?? ''));
                $msg = 'Mutabakat: ' . $r['checked'] . ' işlem, ' . $r['mismatched'] . ' uyuşmazlık.';
            }
        }
    }

    if (isset($_GET['export'])) {
        $type = (string)$_GET['export'];
        if ($type === 'payments') {
            $rows = [];
            foreach ($db->query("SELECT p.id, u.email, p.amount, p.currency, p.status, p.paid_at, p.provider_payment_id
                                 FROM payments p JOIN users u ON u.id = p.user_id ORDER BY p.id DESC") as $r) {
                $rows[] = [$r['id'], $r['email'], $r['amount'], $r['currency'], $r['status'], $r['paid_at'], $r['provider_payment_id']];
            }
            admin_audit($db, 'finance.export', 'payments');
            admin_csv('covisca-odemeler.csv', ['ID', 'Müşteri', 'Tutar', 'Para', 'Durum', 'Tarih', 'İşlem'], $rows);
        }
        if ($type === 'expenses') {
            $rows = [];
            foreach ($db->query('SELECT * FROM expenses ORDER BY expense_date DESC') as $r) {
                $rows[] = [$r['id'], $r['category'], $r['vendor'], $r['amount'], $r['expense_date'], $r['note']];
            }
            admin_audit($db, 'finance.export', 'expenses');
            admin_csv('covisca-giderler.csv', ['ID', 'Kategori', 'Tedarikçi', 'Tutar', 'Tarih', 'Not'], $rows);
        }
    }

    $m = admin_metrics($db);
    $expenses = $db->query('SELECT * FROM expenses ORDER BY expense_date DESC, id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    $payments = admin_payments_list($db, ['limit' => 100]);
    $refunds = $db->query('SELECT r.*, p.provider_payment_id, u.email FROM refunds r JOIN payments p ON p.id = r.payment_id
                           JOIN users u ON u.id = p.user_id ORDER BY r.id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    $events = $db->query("SELECT * FROM payment_events ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);

    admin_layout_start($db, $admin, 'Finans', '/admin/finans');
    if ($msg !== '') echo '<div class="alert ok">' . admin_e($msg) . '</div>';
    ?>
    <div class="grid g4">
      <div class="kpi"><div class="l">Gelir</div><div class="v"><?= admin_money($m['revenue']) ?></div></div>
      <div class="kpi"><div class="l">İade</div><div class="v"><?= admin_money($m['refunds']) ?></div></div>
      <div class="kpi"><div class="l">Gider</div><div class="v"><?= admin_money($m['expenses']) ?></div></div>
      <div class="kpi"><div class="l">Vergi öncesi</div><div class="v"><?= admin_money($m['pre_tax']) ?></div></div>
    </div>

    <div class="tabs" style="margin-top:14px">
      <?php foreach (['gelir'=>'Gelirler','gider'=>'Giderler','iade'=>'İadeler','komisyon'=>'Komisyon','olaylar'=>'Olaylar','mutabakat'=>'Mutabakat'] as $k=>$l): ?>
        <a class="<?= $tab===$k?'on':'' ?>" href="/admin/finans?tab=<?= $k ?>"><?= admin_e($l) ?></a>
      <?php endforeach; ?>
      <a href="/admin/finans?export=payments">Ödemeler CSV</a>
      <a href="/admin/finans?export=expenses">Giderler CSV</a>
    </div>

    <?php if ($tab === 'gelir'): ?>
      <div class="card"><table><thead><tr><th>#</th><th>Müşteri</th><th class="num">Tutar</th><th>Durum</th><th>Tarih</th><th>İşlem</th><th></th></tr></thead><tbody>
      <?php foreach ($payments as $p): ?>
        <tr><td><?= (int)$p['id'] ?></td><td class="small"><?= admin_e((string)$p['email']) ?></td>
        <td class="num"><?= admin_money((float)$p['amount']) ?></td><td><?= admin_badge((string)$p['status']) ?></td>
        <td class="small"><?= admin_dt((string)($p['paid_at'] ?? $p['created_at'])) ?></td>
        <td class="mono small"><?= admin_e((string)$p['provider_payment_id']) ?></td>
        <td><a class="btn ghost sm" href="/admin/musteri?id=<?= (int)$p['user_id'] ?>">Müşteri</a></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?php elseif ($tab === 'gider'): ?>
      <div class="card">
        <h2>Gider ekle</h2>
        <form method="post" action="/admin/finans" class="row">
          <?= admin_csrf_field() ?><input type="hidden" name="action" value="expense">
          <div><label>Kategori</label><select name="category"><?php foreach (['hosting','pazarlama','personel','yazılım','diğer'] as $c): ?><option><?= $c ?></option><?php endforeach; ?></select></div>
          <div><label>Tedarikçi</label><input name="vendor"></div>
          <div><label>Tutar ₺</label><input name="amount" inputmode="decimal" required></div>
          <div><label>Tarih</label><input type="date" name="expense_date" value="<?= date('Y-m-d') ?>" required></div>
          <div><label>Not</label><input name="note"></div>
          <div style="display:flex;align-items:flex-end"><button class="btn" type="submit">Kaydet</button></div>
        </form>
      </div>
      <div class="card"><table><thead><tr><th>#</th><th>Kategori</th><th>Tedarikçi</th><th class="num">Tutar</th><th>Tarih</th><th>Not</th></tr></thead><tbody>
      <?php foreach ($expenses as $e): ?>
        <tr><td><?= (int)$e['id'] ?></td><td><?= admin_e((string)$e['category']) ?></td><td class="small"><?= admin_e((string)$e['vendor']) ?></td>
        <td class="num"><?= admin_money((float)$e['amount']) ?></td><td class="small"><?= admin_e((string)$e['expense_date']) ?></td>
        <td class="small muted"><?= admin_e((string)$e['note']) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?php elseif ($tab === 'iade'): ?>
      <div class="card">
        <h2>İade oluştur</h2>
        <p class="hint">Kritik işlem — yeniden doğrulama gerekir. Tutar kalan bakiyeyi aşamaz.</p>
        <form method="post" action="/admin/finans" class="row">
          <?= admin_csrf_field() ?><input type="hidden" name="action" value="refund">
          <div><label>Ödeme ID</label><input name="payment_id" inputmode="numeric" required></div>
          <div><label>Tutar ₺</label><input name="amount" inputmode="decimal" required></div>
          <div><label>Gerekçe</label><input name="reason" required></div>
          <div style="display:flex;align-items:flex-end"><button class="btn danger" type="submit">İade et</button></div>
        </form>
      </div>
      <div class="card"><table><thead><tr><th>#</th><th>Ödeme</th><th>Müşteri</th><th class="num">Tutar</th><th>Durum</th><th>Gerekçe</th></tr></thead><tbody>
      <?php foreach ($refunds as $r): ?>
        <tr><td><?= (int)$r['id'] ?></td><td class="mono small"><?= admin_e((string)$r['provider_payment_id']) ?></td>
        <td class="small"><?= admin_e((string)$r['email']) ?></td><td class="num"><?= admin_money((float)$r['amount']) ?></td>
        <td><?= admin_badge((string)$r['status']) ?></td><td class="small"><?= admin_e((string)$r['reason']) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?php elseif ($tab === 'komisyon'): ?>
      <div class="card">
        <h2>Sağlayıcı komisyonu kaydet</h2>
        <form method="post" action="/admin/finans" class="row">
          <?= admin_csrf_field() ?><input type="hidden" name="action" value="fee">
          <div><label>Ödeme ID</label><input name="payment_id" inputmode="numeric" required></div>
          <div><label>Komisyon ₺</label><input name="fee" inputmode="decimal" required></div>
          <div><label>Not</label><input name="note"></div>
          <div style="display:flex;align-items:flex-end"><button class="btn" type="submit">Kaydet</button></div>
        </form>
      </div>
    <?php elseif ($tab === 'olaylar'): ?>
      <div class="card"><table><thead><tr><th>#</th><th>Sağlayıcı</th><th>Olay</th><th>Tip</th><th>Durum</th><th>Zaman</th></tr></thead><tbody>
      <?php foreach ($events as $e): ?>
        <tr><td><?= (int)$e['id'] ?></td><td><?= admin_e((string)$e['provider']) ?></td><td class="mono small"><?= admin_e((string)$e['event_id']) ?></td>
        <td class="small"><?= admin_e((string)$e['type']) ?></td><td><?= admin_badge((string)$e['status']) ?></td>
        <td class="small"><?= admin_dt((string)$e['received_at']) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?php else: ?>
      <div class="card">
        <h2>Mutabakat çalıştır</h2>
        <p class="hint">Yerel kontrol: ödenen işlem ↔ fatura ↔ iade toplamı. Sağlayıcı ekstre karşılaştırması canlı anahtar sonrası genişler.</p>
        <form method="post" action="/admin/finans" class="row">
          <?= admin_csrf_field() ?><input type="hidden" name="action" value="reconcile">
          <div><label>Başlangıç (UTC)</label><input name="from" placeholder="2026-01-01 00:00:00"></div>
          <div><label>Bitiş (UTC)</label><input name="to" placeholder="2026-12-31 23:59:59"></div>
          <div style="display:flex;align-items:flex-end"><button class="btn" type="submit">Çalıştır</button></div>
        </form>
      </div>
      <div class="card"><table><thead><tr><th>#</th><th>Sağlayıcı</th><th>Aralık</th><th class="num">Kontrol</th><th class="num">Uyuşmazlık</th><th>Tarih</th></tr></thead><tbody>
      <?php foreach ($db->query('SELECT * FROM reconciliation_runs ORDER BY id DESC LIMIT 20') as $r): ?>
        <tr><td><?= (int)$r['id'] ?></td><td><?= admin_e((string)$r['provider']) ?></td>
        <td class="small"><?= admin_e(substr((string)$r['from_at'],0,10)) ?> → <?= admin_e(substr((string)$r['to_at'],0,10)) ?></td>
        <td class="num"><?= (int)$r['checked'] ?></td><td class="num"><?= (int)$r['mismatched'] ?></td>
        <td class="small"><?= admin_dt((string)$r['created_at']) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
    <?php
    admin_layout_end();
}

/* ---------------- E-posta ---------------- */

function admin_email_sample_vars(): array {
    return [
        'CUSTOMER_NAME' => 'Test Alıcı',
        'CODE' => '000000', 'EXPIRE_MINUTES' => '5', 'HOURS_LEFT' => '24',
        'DASHBOARD_URL' => covisca_app_url() . '/panel',
        'RESET_URL' => covisca_app_url() . '/sifre-sifirla?token=ornek',
        'DEVICE' => 'Chrome · Windows', 'IP_ADDRESS' => '0.0.0.0', 'LOGIN_TIME' => mail_datetime(mail_istanbul_now()),
        'SECURITY_URL' => covisca_app_url() . '/panel/ayarlar?tab=guvenlik',
        'PLAN_NAME' => 'Başlangıç', 'STORE_NAME' => 'Örnek Mağaza',
        'BILLING_PERIOD' => 'Aylık', 'PERIOD_END' => '10 Ocak 2027',
        'BILLING_URL' => covisca_app_url() . '/panel/abonelik',
        'AMOUNT' => '499,00 ₺', 'PAYMENT_DATE' => '10 Aralık 2026',
        'TRANSACTION_ID' => 'TEST-0001', 'RENEWAL_DATE' => '10 Ocak 2027',
        'TRIAL_END' => '17 Aralık 2026', 'PLANS_URL' => covisca_app_url() . '/panel/abonelik',
        'REPORT_DATE' => '9 Aralık 2026', 'NET_SALES' => '0,00 ₺', 'ORDER_COUNT' => '0',
        'COMMISSION' => '0,00 ₺', 'SHIPPING_COST' => '0,00 ₺', 'RETURN_COST' => '0,00 ₺',
        'NET_PROFIT' => '0,00 ₺', 'PROFIT_MARGIN' => '%0,00',
        'REPORT_URL' => covisca_app_url() . '/panel/rapor/siparis-karlilik',
        'LAST_SYNC' => '9 Aralık 2026 · 18:00', 'ERROR_SUMMARY' => 'Örnek hata',
        'INTEGRATIONS_URL' => covisca_app_url() . '/panel/entegrasyon',
        'INVOICE_NUMBER' => 'CVS-2026-000001', 'INVOICE_DATE' => '10 Aralık 2026',
        'INVOICE_URL' => covisca_app_url() . '/panel/abonelik',
    ];
}

function admin_email_page(PDO $db): void {
    $admin = admin_require($db, 'email.view');
    $msg = '';
    $tab = (string)($_GET['tab'] ?? 'sablonlar');

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!admin_can($db, $admin, 'email.manage')) { http_response_code(403); exit; }
        if (!admin_csrf_valid($_POST['_csrf'] ?? null)) { $msg = 'CSRF hatası.'; }
        else {
            admin_reauth_require($db);
            $action = (string)($_POST['action'] ?? '');
            if ($action === 'test') {
                $tpl = (string)$_POST['template'];
                $to = trim((string)$_POST['to']);
                $vars = admin_email_sample_vars() + ['CUSTOMER_NAME' => 'Test Alıcı'];
                $p = mail_prepare($tpl, $vars);
                if (empty($p['ok'])) { $msg = 'Şablon hazırlanamadı: ' . (string)($p['error'] ?? ''); }
                else {
                    $cfg = mail_config($db, (int)($db->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 1));
                    $r = smtp_send_mime($cfg, $to, '[TEST] ' . (string)$p['subject'], (array)$p['mime']);
                    $msg = !empty($r['ok']) ? 'Test e-postası gönderildi: ' . $to : 'Gönderilemedi: ' . (string)($r['error'] ?? '');
                    admin_audit($db, 'email.test', 'template', 0, [], ['template' => $tpl, 'to' => $to, 'ok' => !empty($r['ok'])]);
                }
            } elseif ($action === 'trigger') {
                $tpl = (string)$_POST['template'];
                $val = !empty($_POST['enabled']) ? '1' : '0';
                sys_setting_set($db, 'mail_trigger_' . $tpl, $val);
                admin_audit($db, 'email.trigger', 'template', 0, [], ['template' => $tpl, 'enabled' => $val]);
                $msg = 'Tetikleyici güncellendi.';
            } elseif ($action === 'retry') {
                $id = (int)$_POST['id'];
                $db->prepare("UPDATE mail_outbox SET status = 'pending', attempts = 0, next_at = ?, last_error = NULL WHERE id = ?")
                    ->execute([billing_now(), $id]);
                admin_audit($db, 'email.retry', 'mail', $id);
                $msg = 'Yeniden denemeye alındı.';
            } elseif ($action === 'process') {
                $s = mail_process_queue($db, 50);
                $msg = 'Kuyruk: gönderilen ' . (int)$s['sent'] . ', hata ' . (int)$s['failed'] . ', atlanan ' . (int)$s['skipped'];
            }
        }
    }

    $templates = mail_manifest();
    $outbox = $db->query('SELECT * FROM mail_outbox ORDER BY id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    $failed = (int)$db->query("SELECT COUNT(*) FROM mail_outbox WHERE status = 'failed'")->fetchColumn();
    $pending = (int)$db->query("SELECT COUNT(*) FROM mail_outbox WHERE status = 'pending'")->fetchColumn();

    admin_layout_start($db, $admin, 'E-posta merkezi', '/admin/eposta');
    if ($msg !== '') echo '<div class="alert ok">' . admin_e($msg) . '</div>';

    $cfg = mail_config($db, (int)($db->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 1));
    echo '<div class="grid g4">';
    echo '<div class="kpi"><div class="l">SMTP</div><div class="v" style="font-size:16px">' . (mail_configured($cfg) ? 'bağlı' : 'eksik') . '</div><div class="f">' . admin_e((string)$cfg['host']) . ':' . (int)$cfg['port'] . ' · ' . admin_e((string)$cfg['secure']) . '</div></div>';
    echo '<div class="kpi"><div class="l">Kuyruk</div><div class="v">' . $pending . '</div><div class="f">bekleyen</div></div>';
    echo '<div class="kpi"><div class="l">Başarısız</div><div class="v">' . $failed . '</div><div class="f">yeniden denenebilir</div></div>';
    echo '<div class="kpi"><div class="l">Şablon</div><div class="v">' . count($templates) . '</div><div class="f">13 kurumsal şablon</div></div>';
    echo '</div>';

    echo '<div class="tabs" style="margin-top:14px">';
    foreach (['sablonlar'=>'Şablonlar','kuyruk'=>'Gönderimler','tetikleyici'=>'Tetikleyiciler'] as $k=>$l)
        echo '<a class="' . ($tab===$k?'on':'') . '" href="/admin/eposta?tab=' . $k . '">' . admin_e($l) . '</a>';
    echo '</div>';

    if ($tab === 'sablonlar') {
        echo '<div class="card"><table><thead><tr><th>Şablon</th><th>Konu</th><th>Değişken</th><th>Test</th></tr></thead><tbody>';
        foreach ($templates as $id => $t) {
            $vars = implode(', ', (array)$t['variables']);
            echo '<tr><td class="mono small">' . admin_e($id) . '</td><td class="small">' . admin_e((string)$t['subject']) . '</td>';
            echo '<td class="small muted">' . admin_e(mb_substr($vars, 0, 70)) . '</td><td>';
            echo '<form method="post" action="/admin/eposta" style="display:flex;gap:6px">' . admin_csrf_field()
                . '<input type="hidden" name="action" value="test"><input type="hidden" name="template" value="' . admin_e($id) . '">'
                . '<input name="to" type="email" placeholder="test@alan" style="width:150px" required>'
                . '<button class="btn ghost sm" type="submit">Gönder</button></form></td></tr>';
        }
        echo '</tbody></table></div>';
        $previewId = (string)($_GET['onizle'] ?? '');
        if ($previewId !== '' && isset($templates[$previewId])) {
            $r = mail_render($previewId, admin_email_sample_vars());
            echo '<div class="card"><h2>Önizleme: ' . admin_e($previewId) . '</h2>';
            if (empty($r['ok'])) echo '<div class="alert bad">' . admin_e((string)($r['error'] ?? '')) . '</div>';
            else echo '<iframe style="width:100%;height:640px;border:1px solid var(--line);border-radius:12px" srcdoc="' . admin_e((string)$r['html']) . '"></iframe>';
            echo '</div>';
        }
    } elseif ($tab === 'kuyruk') {
        echo '<div class="card"><form method="post" action="/admin/eposta" style="margin-bottom:10px">' . admin_csrf_field()
            . '<input type="hidden" name="action" value="process"><button class="btn sm" type="submit">Kuyruğu işle</button></form>';
        echo '<table><thead><tr><th>#</th><th>Şablon</th><th>Alıcı</th><th>Durum</th><th>Deneme</th><th>Hata</th><th></th></tr></thead><tbody>';
        foreach ($outbox as $o) {
            echo '<tr><td>' . (int)$o['id'] . '</td><td class="small">' . admin_e((string)$o['template']) . '</td>';
            echo '<td class="small">' . admin_e((string)$o['to_email']) . '</td><td>' . admin_badge((string)$o['status']) . '</td>';
            echo '<td class="num">' . (int)$o['attempts'] . '</td><td class="small muted">' . admin_e(mb_substr((string)($o['last_error'] ?? ''), 0, 50)) . '</td><td>';
            if ((string)$o['status'] === 'failed') {
                echo '<form method="post" action="/admin/eposta">' . admin_csrf_field() . '<input type="hidden" name="action" value="retry"><input type="hidden" name="id" value="' . (int)$o['id'] . '"><button class="btn ghost sm" type="submit">Yeniden dene</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
    } else {
        echo '<div class="card"><h2>Otomatik tetikleyiciler</h2><p class="hint">Güvenlik e-postaları (doğrulama, şifre sıfırlama, yeni cihaz) kapatılamaz.</p>';
        echo '<table><thead><tr><th>Şablon</th><th>Durum</th><th></th></tr></thead><tbody>';
        foreach ($templates as $id => $t) {
            $locked = in_array($id, ['01-dogrulama','03-sifre-sifirlama','04-yeni-giris'], true);
            $enabled = $locked || mail_trigger_enabled($db, $id);
            echo '<tr><td class="small">' . admin_e((string)$t['subject']) . ' <span class="mono muted">(' . admin_e($id) . ')</span></td>';
            echo '<td>' . ($enabled ? '<span class="adm-badge ok">açık</span>' : '<span class="adm-badge muted">kapalı</span>') . '</td><td>';
            if (!$locked) {
                echo '<form method="post" action="/admin/eposta">' . admin_csrf_field() . '<input type="hidden" name="action" value="trigger">'
                    . '<input type="hidden" name="template" value="' . admin_e($id) . '">'
                    . '<input type="hidden" name="enabled" value="' . ($enabled ? '0' : '1') . '">'
                    . '<button class="btn ghost sm" type="submit">' . ($enabled ? 'Kapat' : 'Aç') . '</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    admin_layout_end();
}

/* ---------------- Entegrasyon ---------------- */

function admin_integrations_page(PDO $db): void {
    $admin = admin_require($db, 'integrations.view');
    $msg = '';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!admin_can($db, $admin, 'integrations.sync')) { http_response_code(403); exit; }
        if (!admin_csrf_valid($_POST['_csrf'] ?? null)) { $msg = 'CSRF hatası.'; }
        else {
            admin_reauth_require($db);
            $iid = (int)$_POST['integration_id'];
            $st = $db->prepare('SELECT * FROM integrations WHERE id = ?');
            $st->execute([$iid]);
            $intg = $st->fetch(PDO::FETCH_ASSOC);
            if (!$intg) { $msg = 'Mağaza bulunamadı.'; }
            else {
                $creds = integration_credentials($db, (int)$intg['user_id'], (string)$intg['marketplace']);
                if ($creds === null) { $msg = 'Kimlik bilgileri çözülemedi.'; }
                else {
                    @set_time_limit(300);
                    $r = sync_trendyol($db, (int)$intg['user_id'], $creds, $iid, null, ['products' => false, 'windows' => 1, 'invoices' => false]);
                    admin_audit($db, 'integration.sync', 'integration', $iid, [], ['ok' => !empty($r['ok']), 'orders' => $r['orders'] ?? 0]);
                    $msg = !empty($r['ok']) ? 'Senkron tamam: ' . (int)$r['orders'] . ' sipariş.' : 'Senkron hatası: ' . (string)($r['error'] ?? '');
                }
            }
        }
    }

    $rows = $db->query(
        "SELECT i.*, u.email, (SELECT COUNT(*) FROM mail_outbox m WHERE m.user_id = i.user_id AND m.status = 'pending') pending_mail
         FROM integrations i JOIN users u ON u.id = i.user_id ORDER BY i.id DESC"
    )->fetchAll(PDO::FETCH_ASSOC);
    $unmatched = (int)$db->query("SELECT COUNT(*) FROM payment_events WHERE status IN ('unmatched','error')")->fetchColumn();
    $queued = (int)$db->query("SELECT COUNT(*) FROM mail_outbox WHERE status = 'pending'")->fetchColumn();

    admin_layout_start($db, $admin, 'Entegrasyon merkezi', '/admin/entegrasyon');
    if ($msg !== '') echo '<div class="alert ' . (str_contains($msg, 'hata') ? 'bad' : 'ok') . '">' . admin_e($msg) . '</div>';
    ?>
    <div class="grid g4">
      <div class="kpi"><div class="l">Mağaza</div><div class="v"><?= count($rows) ?></div></div>
      <div class="kpi"><div class="l">Hatalı</div><div class="v"><?= (int)$db->query("SELECT COUNT(*) FROM integrations WHERE status='error'")->fetchColumn() ?></div></div>
      <div class="kpi"><div class="l">Bekleyen e-posta</div><div class="v"><?= $queued ?></div></div>
      <div class="kpi"><div class="l">Eşleşmemiş ödeme olayı</div><div class="v"><?= $unmatched ?></div></div>
    </div>
    <div class="card" style="margin-top:14px">
      <h2>Mağazalar</h2>
      <p class="hint">API anahtarları maskelenir. Manuel senkron kritik işlemdir (yeniden doğrulama + denetim kaydı).</p>
      <table><thead><tr><th>#</th><th>Müşteri</th><th>Mağaza</th><th>Satıcı</th><th>Durum</th><th>Son senkron</th><th>Son hata</th><th></th></tr></thead><tbody>
      <?php foreach ($rows as $r): ?>
        <tr><td><?= (int)$r['id'] ?></td><td class="small"><?= admin_e((string)$r['email']) ?></td>
        <td class="small"><?= admin_e((string)($r['store_name'] ?: '—')) ?></td>
        <td class="mono"><?= admin_e(substr((string)$r['seller_id'], 0, 3) . '***') ?></td>
        <td><?= admin_badge((string)$r['status']) ?></td>
        <td class="small"><?= admin_dt((string)($r['last_sync_at'] ?? '')) ?></td>
        <td class="small muted"><?= admin_e(mb_substr((string)($r['last_error'] ?? ''), 0, 50)) ?></td>
        <td><form method="post" action="/admin/entegrasyon"><?= admin_csrf_field() ?><input type="hidden" name="integration_id" value="<?= (int)$r['id'] ?>"><button class="btn ghost sm" type="submit">Manuel senkron</button></form></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    </div>
    <?php
    admin_layout_end();
}

/* ---------------- Sistem ---------------- */

function admin_system_page(PDO $db): void {
    $admin = admin_require($db, 'system.view');
    $msg = '';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!admin_can($db, $admin, 'system.manage')) { http_response_code(403); exit; }
        if (!admin_csrf_valid($_POST['_csrf'] ?? null)) { $msg = 'CSRF hatası.'; }
        else {
            $action = (string)($_POST['action'] ?? '');
            if ($action === 'maintenance') {
                admin_reauth_require($db);
                $on = !empty($_POST['enabled']) ? '1' : '0';
                sys_setting_set($db, 'maintenance_mode', $on);
                admin_audit($db, 'system.maintenance', 'setting', 0, [], ['enabled' => $on]);
                $msg = 'Bakım modu ' . ($on === '1' ? 'açıldı' : 'kapatıldı') . '.';
            } elseif ($action === 'deploy') {
                $db->prepare('INSERT INTO deploy_history (version, note, deployed_by, deployed_at) VALUES (?, ?, ?, ?)')
                    ->execute([trim((string)$_POST['version']), mb_substr((string)$_POST['note'], 0, 200), (string)$admin['email'], billing_now()]);
                sys_setting_set($db, 'app_version', trim((string)$_POST['version']));
                admin_audit($db, 'system.deploy', 'deploy', (int)$db->lastInsertId());
                $msg = 'Deployment kaydedildi.';
            }
        }
    }

    $integrity = $db->query('PRAGMA integrity_check')->fetchColumn();
    $dbFile = covisca_data_dir() . '/app.sqlite';
    $dbSize = is_file($dbFile) ? filesize($dbFile) : 0;
    $backups = glob(covisca_data_dir() . '/backups/*.sqlite') ?: [];
    rsort($backups);
    $heartbeats = $db->query('SELECT * FROM cron_heartbeats ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    $failedMail = (int)$db->query("SELECT COUNT(*) FROM mail_outbox WHERE status = 'failed'")->fetchColumn();
    $errEvents = $db->query("SELECT * FROM payment_events WHERE status = 'error' ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
    $syncErrors = $db->query("SELECT id, user_id, last_error FROM integrations WHERE last_error IS NOT NULL AND last_error <> '' ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);

    admin_layout_start($db, $admin, 'Sistem', '/admin/sistem');
    if ($msg !== '') echo '<div class="alert ok">' . admin_e($msg) . '</div>';
    ?>
    <div class="grid g4">
      <div class="kpi"><div class="l">Veritabanı</div><div class="v" style="font-size:16px"><?= $integrity === 'ok' ? 'sağlıklı' : admin_e((string)$integrity) ?></div><div class="f"><?= number_format($dbSize / 1048576, 1, ',', '.') ?> MB</div></div>
      <div class="kpi"><div class="l">PHP</div><div class="v" style="font-size:16px"><?= PHP_VERSION ?></div><div class="f"><?= PHP_SAPI ?></div></div>
      <div class="kpi"><div class="l">Bakım modu</div><div class="v" style="font-size:16px"><?= sys_setting($db,'maintenance_mode') === '1' ? 'açık' : 'kapalı' ?></div><div class="f">müşteri paneli</div></div>
      <div class="kpi"><div class="l">Başarısız e-posta</div><div class="v"><?= $failedMail ?></div><div class="f">kuyruk</div></div>
    </div>

    <div class="card" style="margin-top:14px">
      <h2>Bakım modu</h2>
      <p class="hint">Açıldığında müşteri paneli bakım ekranı gösterir; yönetici paneli etkilenmez.</p>
      <form method="post" action="/admin/sistem" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
        <?= admin_csrf_field() ?><input type="hidden" name="action" value="maintenance">
        <div><label>Durum</label><select name="enabled"><option value="0">Kapalı</option><option value="1" <?= sys_setting($db,'maintenance_mode')==='1'?'selected':'' ?>>Açık</option></select></div>
        <button class="btn" type="submit">Uygula</button>
      </form>
    </div>

    <div class="grid g3">
      <div class="card">
        <h2>Cron durumu</h2>
        <table><thead><tr><th>İş</th><th>Son çalışma</th><th>Durum</th></tr></thead><tbody>
        <?php foreach ($heartbeats as $h): ?>
          <tr><td class="mono small"><?= admin_e((string)$h['name']) ?></td><td class="small"><?= admin_dt((string)($h['last_run_at'] ?? '')) ?></td><td><?= admin_badge((string)$h['last_status']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$heartbeats): ?><tr><td colspan="3" class="muted small">Heartbeat yok (cron henüz çalışmadı).</td></tr><?php endif; ?>
        </tbody></table>
      </div>
      <div class="card">
        <h2>Yedekler</h2>
        <?php foreach (array_slice($backups, 0, 8) as $b): ?>
          <p class="small mono"><?= admin_e(basename($b)) ?> · <?= number_format(filesize($b) / 1048576, 1, ',', '.') ?> MB</p>
        <?php endforeach; ?>
        <?php if (!$backups): ?><p class="muted small">Yedek yok.</p><?php endif; ?>
        <p class="hint">Geri yükleme CLI ile yapılır; kayıtlar burada listelenir.</p>
      </div>
      <div class="card">
        <h2>Deployment geçmişi</h2>
        <?php foreach ($db->query('SELECT * FROM deploy_history ORDER BY id DESC LIMIT 8') as $d): ?>
          <p class="small"><strong><?= admin_e((string)$d['version']) ?></strong> · <?= admin_dt((string)$d['deployed_at']) ?><br>
             <span class="muted"><?= admin_e((string)$d['note']) ?></span></p>
        <?php endforeach; ?>
        <form method="post" action="/admin/sistem" style="margin-top:8px">
          <?= admin_csrf_field() ?><input type="hidden" name="action" value="deploy">
          <div class="f"><label>Sürüm</label><input name="version" placeholder="1.0.1" required></div>
          <div class="f"><label>Not</label><input name="note"></div>
          <button class="btn ghost sm" type="submit">Kaydet</button>
        </form>
      </div>
    </div>

    <div class="card">
      <h2>Hata kayıtları</h2>
      <table><thead><tr><th>Kaynak</th><th>Detay</th><th></th></tr></thead><tbody>
      <?php foreach ($syncErrors as $e): ?>
        <tr><td class="small">Senkron #<?= (int)$e['id'] ?></td><td class="small muted"><?= admin_e(mb_substr((string)$e['last_error'], 0, 120)) ?></td><td><a href="/admin/entegrasyon">git</a></td></tr>
      <?php endforeach; ?>
      <?php foreach ($errEvents as $e): ?>
        <tr><td class="small">Ödeme olayı #<?= (int)$e['id'] ?></td><td class="small muted"><?= admin_e(mb_substr((string)($e['error'] ?? ''), 0, 120)) ?></td><td><a href="/admin/finans?tab=olaylar">git</a></td></tr>
      <?php endforeach; ?>
      <?php if (!$syncErrors && !$errEvents): ?><tr><td colspan="3" class="muted small">Kayıtlı hata yok.</td></tr><?php endif; ?>
      </tbody></table>
    </div>
    <?php
    /* ---- Aşama 4: API/senkron sağlığı ---- */
    try {
        require_once __DIR__ . '/../../lib/resilience.php';
        resilience_migrate($db);
        $api = api_metrics_summary($db, 60);
        $jobs = job_queue_counts($db);
        $locks = $db->query('SELECT integration_id, owner, expires_at FROM sync_locks ORDER BY integration_id LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
        $hearts = $db->query('SELECT name, last_status, last_run_at FROM cron_heartbeats ORDER BY name LIMIT 10')->fetchAll(PDO::FETCH_ASSOC);
        $h429 = (int)$db->query('SELECT COUNT(*) FROM api_metrics WHERE http_code = 429')->fetchColumn();
    ?>
    <div class="card">
      <h2>API / Senkron sağlığı (son 60 dk)</h2>
      <div class="grid g4">
        <div class="kpi"><div class="l">API çağrısı</div><div class="v"><?= (int)$api['total'] ?></div><div class="f">429: <?= (int)$api['http_429'] ?> · 5xx: <?= (int)$api['http_5xx'] ?></div></div>
        <div class="kpi"><div class="l">Ort. gecikme</div><div class="v"><?= (float)$api['avg_latency_ms'] ?> ms</div><div class="f">tüm 429 geçmişi: <?= $h429 ?></div></div>
        <div class="kpi"><div class="l">Kuyruk</div><div class="v"><?= (int)$jobs['pending'] + (int)$jobs['running'] ?></div><div class="f">dead: <?= (int)$jobs['dead'] ?> · done: <?= (int)$jobs['done'] ?></div></div>
        <div class="kpi"><div class="l">Kilitler</div><div class="v"><?= count($locks) ?></div><div class="f">aktif mağaza senkron kilidi</div></div>
      </div>
      <h3 style="margin-top:12px">Cron nabızları</h3>
      <table><thead><tr><th>İsim</th><th>Durum</th><th>Son nabız (UTC)</th></tr></thead><tbody>
      <?php foreach ($hearts as $hr): ?>
        <tr><td class="small"><?= admin_e((string)$hr['name']) ?></td>
            <td><?= admin_badge((string)$hr['last_status']) ?></td>
            <td class="small muted"><?= admin_e((string)$hr['last_run_at']) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
      <p class="hint" style="margin-top:8px">Sorun durumunda kurucuya ops.health bildirimi gönderilir: <code>php ops.php notify</code>. Kuyruk işleme: <code>php ops.php queue 5</code>.</p>
    </div>
    <?php } catch (Throwable $e) { /* resilience tabloları yoksa panel bozulmasın */ }
    admin_layout_end();
}

/* ---------------- Destek ---------------- */

function admin_support_page(PDO $db): void {
    $admin = admin_require($db, 'support.view');
    $msg = '';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!admin_can($db, $admin, 'support.manage')) { http_response_code(403); exit; }
        if (!admin_csrf_valid($_POST['_csrf'] ?? null)) { $msg = 'CSRF hatası.'; }
        else {
            $action = (string)($_POST['action'] ?? '');
            $tid = (int)($_POST['ticket_id'] ?? 0);
            if ($action === 'reply') {
                $r = admin_ticket_reply($db, $tid, (int)$admin['id'], (string)$_POST['body']);
                $msg = !empty($r['ok']) ? 'Yanıt gönderildi.' : (string)($r['error'] ?? '');
            } elseif ($action === 'status') {
                $r = admin_ticket_set_status($db, $tid, (string)$_POST['status']);
                $msg = !empty($r['ok']) ? 'Durum güncellendi.' : (string)($r['error'] ?? '');
            } elseif ($action === 'assign') {
                admin_ticket_assign($db, $tid, (int)$_POST['assigned_admin_id']);
                $msg = 'Atama yapıldı.';
            } elseif ($action === 'create') {
                $r = admin_ticket_create($db, (int)$_POST['user_id'], (string)$_POST['subject'], (string)$_POST['body'],
                                         (string)$_POST['priority'], (int)$admin['id']);
                $msg = !empty($r['ok']) ? 'Talep oluşturuldu: #' . (int)$r['id'] : (string)($r['error'] ?? '');
            }
        }
    }

    $status = (string)($_GET['durum'] ?? '');
    $where = $status !== '' ? 'WHERE t.status = ' . $db->quote($status) : '';
    $tickets = $db->query(
        "SELECT t.*, u.email, a.name assigned_name,
                (SELECT COUNT(*) FROM support_messages m WHERE m.ticket_id = t.id) msg_count
         FROM support_tickets t JOIN users u ON u.id = t.user_id LEFT JOIN admin_users a ON a.id = t.assigned_admin_id
         $where ORDER BY t.id DESC LIMIT 100"
    )->fetchAll(PDO::FETCH_ASSOC);
    $selected = (int)($_GET['ticket'] ?? 0);
    $messages = [];
    if ($selected > 0) {
        $st = $db->prepare('SELECT * FROM support_messages WHERE ticket_id = ? ORDER BY id');
        $st->execute([$selected]);
        $messages = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    $staff = $db->query('SELECT id, name, email FROM admin_users WHERE is_active = 1 ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);

    admin_layout_start($db, $admin, 'Destek', '/admin/destek');
    if ($msg !== '') echo '<div class="alert ok">' . admin_e($msg) . '</div>';
    ?>
    <div class="tabs">
      <?php foreach ([''=>'Tümü','open'=>'Açık','answered'=>'Yanıtlanan','closed'=>'Kapalı'] as $k=>$l): ?>
        <a class="<?= $status===$k?'on':'' ?>" href="/admin/destek?durum=<?= $k ?>"><?= admin_e($l) ?></a>
      <?php endforeach; ?>
    </div>

    <div class="card">
      <h2>Talep oluştur</h2>
      <form method="post" action="/admin/destek" class="row">
        <?= admin_csrf_field() ?><input type="hidden" name="action" value="create">
        <div><label>Kullanıcı ID</label><input name="user_id" inputmode="numeric" required></div>
        <div><label>Konu</label><input name="subject" required></div>
        <div><label>Öncelik</label><select name="priority"><option>normal</option><option>low</option><option>high</option><option>urgent</option></select></div>
        <div style="grid-column:1/-1"><label>Mesaj</label><textarea name="body" rows="3" required></textarea></div>
        <div><button class="btn" type="submit">Oluştur</button></div>
      </form>
    </div>

    <div class="card">
      <h2>Talepler</h2>
      <table><thead><tr><th>#</th><th>Konu</th><th>Müşteri</th><th>Öncelik</th><th>Durum</th><th>Atanan</th><th>SLA</th></tr></thead><tbody>
      <?php foreach ($tickets as $t):
          $sla = $t['first_response_at'] ? round((strtotime((string)$t['first_response_at'] . ' UTC') - strtotime((string)$t['created_at'] . ' UTC')) / 3600, 1) : null;
      ?>
        <tr><td><a href="/admin/destek?ticket=<?= (int)$t['id'] ?>">#<?= (int)$t['id'] ?></a></td>
        <td class="small"><?= admin_e((string)$t['subject']) ?></td><td class="small"><?= admin_e((string)$t['email']) ?></td>
        <td><?= admin_e((string)$t['priority']) ?></td><td><?= admin_badge((string)$t['status']) ?></td>
        <td class="small"><?= admin_e((string)($t['assigned_name'] ?? '—')) ?></td>
        <td class="small"><?= $sla !== null ? $sla . ' sa' : '—' ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    </div>

    <?php if ($selected > 0): ?>
      <div class="card">
        <h2>Talep #<?= $selected ?></h2>
        <?php foreach ($messages as $m): ?>
          <div style="border-left:3px solid <?= $m['author_type'] === 'admin' ? '#229bff' : '#d6e0ee' ?>;padding:6px 10px;margin-bottom:8px">
            <div class="small muted"><?= admin_e((string)$m['author_type']) ?> · <?= admin_dt((string)$m['created_at']) ?></div>
            <div><?= nl2br(admin_e((string)$m['body'])) ?></div>
          </div>
        <?php endforeach; ?>
        <form method="post" action="/admin/destek" style="margin-top:10px">
          <?= admin_csrf_field() ?><input type="hidden" name="action" value="reply"><input type="hidden" name="ticket_id" value="<?= $selected ?>">
          <div class="f"><label>Yanıt</label><textarea name="body" rows="3" required></textarea></div>
          <button class="btn" type="submit">Yanıtla</button>
        </form>
        <div style="display:flex;gap:10px;margin-top:10px;flex-wrap:wrap">
          <form method="post" action="/admin/destek"><?= admin_csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="ticket_id" value="<?= $selected ?>">
            <select name="status"><option>open</option><option>answered</option><option>closed</option></select><button class="btn ghost sm" type="submit">Durum</button></form>
          <form method="post" action="/admin/destek"><?= admin_csrf_field() ?><input type="hidden" name="action" value="assign"><input type="hidden" name="ticket_id" value="<?= $selected ?>">
            <select name="assigned_admin_id"><option value="0">—</option><?php foreach ($staff as $s): ?><option value="<?= (int)$s['id'] ?>"><?= admin_e((string)$s['name'] ?: (string)$s['email']) ?></option><?php endforeach; ?></select>
            <button class="btn ghost sm" type="submit">Ata</button></form>
        </div>
      </div>
    <?php endif; ?>
    <?php
    admin_layout_end();
}

/* ---------------- Personel ---------------- */

function admin_staff_page(PDO $db): void {
    $admin = admin_require($db, 'staff.manage');
    $msg = '';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!admin_csrf_valid($_POST['_csrf'] ?? null)) { $msg = 'CSRF hatası.'; }
        else {
            admin_reauth_require($db);
            $action = (string)($_POST['action'] ?? '');
            if ($action === 'create') {
                admin_reauth_require($db);
                $r = admin_user_create($db, (string)$_POST['email'], (string)$_POST['password'], (string)$_POST['name'], (string)$_POST['role']);
                if (!empty($r['ok'])) admin_audit($db, 'staff.create', 'admin', (int)$r['id'], [], ['role' => (string)$_POST['role']]);
                $msg = !empty($r['ok']) ? 'Yönetici eklendi (2FA kurulumu ilk girişte zorunlu).' : (string)($r['error'] ?? '');
            } elseif ($action === 'update') {
                $r = admin_user_update($db, (int)$_POST['id'], ['role' => (string)$_POST['role'], 'is_active' => !empty($_POST['is_active'])]);
                if (!empty($r['ok'])) admin_audit($db, 'staff.update', 'admin', (int)$_POST['id'], [], ['role' => (string)$_POST['role'], 'active' => !empty($_POST['is_active'])]);
                $msg = !empty($r['ok']) ? 'Güncellendi.' : (string)($r['error'] ?? '');
            } elseif ($action === 'reset2fa') {
                if ((int)$_POST['id'] === (int)$admin['id']) { $msg = 'Kendi 2FA’nızı buradan sıfırlayamazsınız.'; }
                else { admin_twofa_reset($db, (int)$_POST['id'], (string)$admin['email']); $msg = '2FA sıfırlandı; kullanıcı yeniden kuracak.'; }
            } elseif ($action === 'password') {
                $r = admin_user_update($db, (int)$_POST['id'], ['password' => (string)$_POST['password']]);
                if (!empty($r['ok'])) admin_audit($db, 'staff.password_reset', 'admin', (int)$_POST['id']);
                $msg = !empty($r['ok']) ? 'Parola güncellendi.' : (string)($r['error'] ?? '');
            }
        }
    }

    $admins = $db->query('SELECT * FROM admin_users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $audit = $db->query('SELECT * FROM admin_audit ORDER BY id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);

    admin_layout_start($db, $admin, 'Personel', '/admin/personel');
    if ($msg !== '') echo '<div class="alert ok">' . admin_e($msg) . '</div>';
    ?>
    <div class="card">
      <h2>Yönetici ekle</h2>
      <form method="post" action="/admin/personel" class="row">
        <?= admin_csrf_field() ?><input type="hidden" name="action" value="create">
        <div><label>E-posta</label><input name="email" type="email" required></div>
        <div><label>Ad</label><input name="name"></div>
        <div><label>Parola (min 12)</label><input name="password" type="password" required></div>
        <div><label>Rol</label><select name="role"><?php foreach (ADMIN_ROLES as $k=>$l): ?><option value="<?= $k ?>"><?= admin_e($l) ?></option><?php endforeach; ?></select></div>
        <div style="display:flex;align-items:flex-end"><button class="btn" type="submit">Ekle</button></div>
      </form>
    </div>

    <div class="card">
      <h2>Yöneticiler</h2>
      <table><thead><tr><th>#</th><th>E-posta</th><th>Ad</th><th>Rol</th><th>2FA</th><th>Durum</th><th>Son giriş</th><th></th></tr></thead><tbody>
      <?php foreach ($admins as $a): ?>
        <tr>
          <td><?= (int)$a['id'] ?></td><td class="small"><?= admin_e((string)$a['email']) ?></td><td class="small"><?= admin_e((string)$a['name']) ?></td>
          <td>
            <form method="post" action="/admin/personel" style="display:flex;gap:6px;align-items:center">
              <?= admin_csrf_field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
              <select name="role" style="width:auto"><?php foreach (ADMIN_ROLES as $k=>$l): ?><option value="<?= $k ?>" <?= (string)$a['role']===$k?'selected':'' ?>><?= admin_e($l) ?></option><?php endforeach; ?></select>
              <label style="margin:0;font-weight:400"><input type="checkbox" name="is_active" value="1" <?= (int)$a['is_active']===1?'checked':'' ?> style="width:auto"> aktif</label>
              <button class="btn ghost sm" type="submit">kaydet</button>
            </form>
          </td>
          <td><?= (int)$a['twofa_enabled'] === 1 ? '<span class="adm-badge ok">açık</span>' : '<span class="adm-badge warn">kurulmadı</span>' ?></td>
          <td><?= (int)$a['is_active'] === 1 ? '<span class="adm-badge ok">aktif</span>' : '<span class="adm-badge bad">kapalı</span>' ?></td>
          <td class="small"><?= admin_dt((string)($a['last_login_at'] ?? '')) ?></td>
          <td style="display:flex;gap:6px;flex-wrap:wrap">
            <form method="post" action="/admin/personel"><?= admin_csrf_field() ?><input type="hidden" name="action" value="reset2fa"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><button class="btn ghost sm" type="submit">2FA sıfırla</button></form>
            <form method="post" action="/admin/personel"><?= admin_csrf_field() ?><input type="hidden" name="action" value="password"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><input name="password" type="password" placeholder="yeni parola" style="width:120px"><button class="btn ghost sm" type="submit">parola</button></form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody></table>
    </div>

    <div class="card">
      <h2>Denetim kaydı</h2>
      <table><thead><tr><th>#</th><th>Zaman</th><th>Yönetici</th><th>İşlem</th><th>Varlık</th><th>IP</th></tr></thead><tbody>
      <?php foreach ($audit as $a): ?>
        <tr><td><?= (int)$a['id'] ?></td><td class="small"><?= admin_dt((string)$a['created_at']) ?></td>
        <td class="small"><?= admin_e((string)$a['admin_email']) ?></td><td class="mono"><?= admin_e((string)$a['action']) ?></td>
        <td class="small"><?= admin_e((string)$a['entity']) ?> #<?= (int)$a['entity_id'] ?></td><td class="mono small"><?= admin_e((string)$a['ip']) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    </div>
    <?php
    admin_layout_end();
}

/* ---------------- Site ---------------- */

function admin_site_page(PDO $db): void {
    $admin = admin_require($db, 'site.manage');
    $msg = '';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!admin_csrf_valid($_POST['_csrf'] ?? null)) { $msg = 'CSRF hatası.'; }
        else {
            admin_reauth_require($db);
            $action = (string)($_POST['action'] ?? '');
            if ($action === 'settings') {
                foreach (['site_name','support_email','maintenance_message','app_version'] as $k) {
                    if (array_key_exists($k, $_POST)) sys_setting_set($db, $k, trim((string)$_POST[$k]));
                }
                admin_audit($db, 'site.settings', 'setting', 0);
                $msg = 'Ayarlar kaydedildi.';
            } elseif ($action === 'announce') {
                $r = admin_announcement_create($db, (string)$_POST['title'], (string)$_POST['body'], (string)$_POST['audience'], !empty($_POST['publish']));
                $msg = !empty($r['ok']) ? 'Duyuru kaydedildi.' : (string)($r['error'] ?? '');
            } elseif ($action === 'help') {
                $r = admin_help_save($db, (string)$_POST['slug'], (string)$_POST['title'], (string)$_POST['body'], (string)$_POST['category']);
                $msg = !empty($r['ok']) ? 'Yardım içeriği kaydedildi.' : (string)($r['error'] ?? '');
            } elseif ($action === 'legal') {
                $r = admin_legal_save($db, (string)$_POST['kind'], (string)$_POST['version'], (string)$_POST['body'], !empty($_POST['reviewed']));
                $msg = !empty($r['ok']) ? 'Sözleşme sürümü kaydedildi.' : (string)($r['error'] ?? '');
            } elseif ($action === 'legal_current') {
                $r = admin_legal_set_current($db, (int)$_POST['id']);
                $msg = !empty($r['ok']) ? 'Yürürlükteki sürüm değiştirildi.' : (string)($r['error'] ?? '');
            }
        }
    }

    $anns = $db->query('SELECT * FROM announcements ORDER BY id DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
    $helps = $db->query('SELECT * FROM help_articles ORDER BY sort_order, id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
    $legals = $db->query('SELECT * FROM legal_versions ORDER BY kind, id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);

    admin_layout_start($db, $admin, 'Site yönetimi', '/admin/site');
    if ($msg !== '') echo '<div class="alert ok">' . admin_e($msg) . '</div>';
    ?>
    <div class="card">
      <h2>Genel ayarlar</h2>
      <form method="post" action="/admin/site" class="row">
        <?= admin_csrf_field() ?><input type="hidden" name="action" value="settings">
        <div><label>Site adı</label><input name="site_name" value="<?= admin_e(sys_setting($db,'site_name')) ?>"></div>
        <div><label>Destek e-posta</label><input name="support_email" value="<?= admin_e(sys_setting($db,'support_email')) ?>"></div>
        <div><label>Uygulama sürümü</label><input name="app_version" value="<?= admin_e(sys_setting($db,'app_version','1.0.0')) ?>"></div>
        <div style="grid-column:1/-1"><label>Bakım mesajı</label><textarea name="maintenance_message" rows="2"><?= admin_e(sys_setting($db,'maintenance_message')) ?></textarea></div>
        <div><button class="btn" type="submit">Kaydet</button></div>
      </form>
    </div>

    <div class="grid g3">
      <div class="card">
        <h2>Duyuru yayınla</h2>
        <form method="post" action="/admin/site">
          <?= admin_csrf_field() ?><input type="hidden" name="action" value="announce">
          <div class="f"><label>Başlık</label><input name="title" required></div>
          <div class="f"><label>İçerik</label><textarea name="body" rows="3" required></textarea></div>
          <div class="f"><label>Hedef</label><select name="audience"><option value="all">Tümü</option><option value="trial">Deneme</option><option value="paid">Ücretli</option></select></div>
          <label style="font-weight:400"><input type="checkbox" name="publish" value="1" style="width:auto" checked> yayınla</label>
          <button class="btn sm" type="submit" style="margin-top:8px">Kaydet</button>
        </form>
        <?php foreach ($anns as $a): ?>
          <p class="small" style="margin-top:10px"><strong><?= admin_e((string)$a['title']) ?></strong>
            <?= (int)$a['is_published'] === 1 ? '<span class="adm-badge ok">yayında</span>' : '<span class="adm-badge muted">taslak</span>' ?>
            <span class="muted">· <?= admin_dt((string)$a['created_at'], false) ?></span></p>
        <?php endforeach; ?>
      </div>

      <div class="card">
        <h2>Yardım içeriği</h2>
        <form method="post" action="/admin/site">
          <?= admin_csrf_field() ?><input type="hidden" name="action" value="help">
          <div class="f"><label>Slug</label><input name="slug" placeholder="nasil-abonelik" required></div>
          <div class="f"><label>Başlık</label><input name="title" required></div>
          <div class="f"><label>Kategori</label><input name="category" value="genel"></div>
          <div class="f"><label>İçerik</label><textarea name="body" rows="3" required></textarea></div>
          <button class="btn sm" type="submit">Kaydet</button>
        </form>
        <?php foreach ($helps as $h): ?><p class="small">· <?= admin_e((string)$h['title']) ?> <span class="muted">(<?= admin_e((string)$h['slug']) ?>)</span></p><?php endforeach; ?>
      </div>

      <div class="card">
        <h2>Sözleşme sürümleri</h2>
        <form method="post" action="/admin/site">
          <?= admin_csrf_field() ?><input type="hidden" name="action" value="legal">
          <div class="f"><label>Tür</label><select name="kind"><option value="kvkk">KVKK</option><option value="privacy">Gizlilik</option><option value="terms">Kullanım Şartları</option><option value="subscription">Abonelik Sözleşmesi</option><option value="refund">İptal/İade Politikası</option><option value="cookie">Çerez Politikası</option><option value="distance_sales">Mesafeli Satış Sözleşmesi</option><option value="digital_delivery">Teslimat Koşulları</option></select></div>
          <div class="f"><label>Sürüm</label><input name="version" placeholder="2026-12" required></div>
          <div class="f"><label>Metin</label><textarea name="body" rows="3" required></textarea></div>
          <label style="font-weight:400"><input type="checkbox" name="reviewed" value="1" style="width:auto"> hukuki uzman onaylandı (taslak değil)</label>
          <div class="f"><label>Metin</label><textarea name="body" rows="3" required></textarea></div>
          <button class="btn sm" type="submit">Kaydet</button>
        </form>
        <?php foreach ($legals as $l): ?>
          <p class="small"><?= admin_e((string)$l['kind']) ?> · <?= admin_e((string)$l['version']) ?> <?php if ((int)$l['reviewed'] === 0) { ?><span class="adm-badge muted">taslak</span><?php } else { ?><span class="adm-badge ok">onaylı</span><?php } ?>
            <?= (int)$l['is_current'] === 1 ? '<span class="adm-badge ok">yürürlükte</span>' : '<form method="post" action="/admin/site" style="display:inline">' . admin_csrf_field() . '<input type="hidden" name="action" value="legal_current"><input type="hidden" name="kind" value="' . admin_e((string)$l['kind']) . '"><input type="hidden" name="id" value="' . (int)$l['id'] . '"><button class="btn ghost sm" type="submit">yürürlüğe al</button></form>' ?></p>
        <?php endforeach; ?>
      </div>
    </div>
    <?php
    admin_layout_end();
}
