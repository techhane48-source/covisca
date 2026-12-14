<?php
declare(strict_types=1);

/*
 * covisca — Super Admin: dashboard, müşteri, paket, kampanya, CRM.
 */

require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/../../lib/subscription.php';
require_once __DIR__ . '/../../lib/billing.php';
require_once __DIR__ . '/../../lib/payment_admin.php';

/* ---------------- Dashboard ---------------- */

function admin_dashboard_page(PDO $db): void {
    $admin = admin_require($db, 'dashboard.view');
    $m = admin_metrics($db);
    require_once __DIR__ . '/../../lib/founder.php';
    founder_migrate($db);
    $todayF = founder_today_metrics($db);
    $acF = founder_action_center($db);
    $growth = admin_growth($db, 'day', 14);
    $month = admin_growth($db, 'month', 6);

    admin_layout_start($db, $admin, 'Genel Bakış', '/admin');
    ?>
    <section class="adm-overview" aria-labelledby="adm-overview-heading">
      <div class="adm-overview-primary">
        <h2 id="adm-overview-heading">Bugünkü gelir</h2>
        <strong><?= admin_money($todayF['revenue']) ?></strong>
        <p>Tamamlanan ödemeler</p>
      </div>
      <dl class="adm-overview-metrics">
        <div><dt>Ücretli abonelik</dt><dd><?= (int)$m['paid_subs'] ?></dd></div>
        <div><dt>Aktif mağaza</dt><dd><?= (int)$m['active_stores'] ?></dd></div>
        <div><dt>Aylık yinelenen gelir</dt><dd><?= admin_money($m['mrr']) ?></dd></div>
      </dl>
    </section>
    <div class="grid g4">
      <?php
      $cards = [
          ['Toplam üye', number_format($m['total_users'], 0, ',', '.'), 'kayıtlı hesap'],
          ['Aktif müşteri', number_format($m['active_subs'], 0, ',', '.'), 'aktif abonelik'],
          ['Deneme', number_format($m['trials'], 0, ',', '.'), 'trialing'],
          ['ARR', admin_money($m['arr']), 'yıllık projeksiyon'],
          ['Churn (30g)', admin_pct($m['churn_rate']), 'iptal/süre bitişi'],
          ['Dönüşüm', admin_pct($m['conversion']), 'deneme → ücretli'],
          ['ARPU', admin_money($m['arpu']), 'ücretli başına'],
          ['LTV', admin_money($m['ltv']), 'ARPU / churn'],
          ['CAC', admin_money($m['cac']), $m['cac'] === null ? 'pazarlama gideri yok' : 'son 30 gün'],
          ['Bugün yeni üye', number_format($todayF['new_members'], 0, ',', '.'), 'kayıt'],
          ['Bugün yeni abonelik', number_format($todayF['new_subscriptions'], 0, ',', '.'), 'ilk ödeme'],
          ['Bugün kayıp', number_format($todayF['lost'], 0, ',', '.'), 'expired/canceled'],
      ];
      foreach ($cards as [$l, $v, $f]): ?>
        <div class="kpi"><div class="l"><?= admin_e($l) ?></div><div class="v"><?= admin_e($v) ?></div><div class="f"><?= admin_e($f) ?></div></div>
      <?php endforeach; ?>
    </div>

    <div class="grid g3" style="margin-top:16px">
      <div class="card">
        <h2>Gelir özeti</h2>
        <table>
          <tr><td>Ödemeler</td><td class="num"><?= admin_money($m['revenue']) ?></td></tr>
          <tr><td>İadeler</td><td class="num">-<?= admin_money($m['refunds']) ?></td></tr>
          <tr><td>Sağlayıcı komisyonu</td><td class="num">-<?= admin_money($m['fees']) ?></td></tr>
          <tr><td>Şirket giderleri</td><td class="num">-<?= admin_money($m['expenses']) ?></td></tr>
          <tr><td><strong>Vergi öncesi</strong></td><td class="num"><strong><?= admin_money($m['pre_tax']) ?></strong></td></tr>
        </table>
      </div>
      <div class="card">
        <h2>Son 14 gün</h2>
        <table><thead><tr><th>Gün</th><th class="num">Üye</th><th class="num">Ödeme</th><th class="num">Gelir</th></tr></thead><tbody>
        <?php foreach ($growth as $g): ?>
          <tr><td class="small"><?= admin_e($g['key']) ?></td><td class="num"><?= (int)$g['users'] ?></td>
          <td class="num"><?= (int)$g['payments'] ?></td><td class="num"><?= admin_money((float)$g['revenue']) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
      </div>
      <div class="card">
        <h2>Aylık büyüme</h2>
        <table><thead><tr><th>Ay</th><th class="num">Üye</th><th class="num">Ödeme</th><th class="num">Gelir</th></tr></thead><tbody>
        <?php foreach ($month as $g): ?>
          <tr><td class="small"><?= admin_e($g['key']) ?></td><td class="num"><?= (int)$g['users'] ?></td>
          <td class="num"><?= (int)$g['payments'] ?></td><td class="num"><?= admin_money((float)$g['revenue']) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
      </div>
    </div>

    <div class="card">
      <h2>Dikkat gerektirenler</h2>
      <?php
      $pastDue = (int)$db->query("SELECT COUNT(*) FROM subscriptions WHERE status = 'past_due'")->fetchColumn();
      $failedMail = (int)$db->query("SELECT COUNT(*) FROM mail_outbox WHERE status = 'failed'")->fetchColumn();
      $unmatched = (int)$db->query("SELECT COUNT(*) FROM payment_events WHERE status IN ('unmatched','error')")->fetchColumn();
      $syncErr = (int)$db->query("SELECT COUNT(*) FROM integrations WHERE status = 'error'")->fetchColumn();
      ?>
      <table>
        <tr><td>Ödeme bekleyen abonelik</td><td class="num"><?= $pastDue ?></td><td><a href="/admin/musteriler?durum=past_due">listele</a></td></tr>
        <tr><td>Başarısız e-posta</td><td class="num"><?= $failedMail ?></td><td><a href="/admin/eposta?tab=outbox">listele</a></td></tr>
        <tr><td>Eşleşmemiş ödeme olayı</td><td class="num"><?= $unmatched ?></td><td><a href="/admin/finans?tab=olaylar">listele</a></td></tr>
        <tr><td>Senkron hatası olan mağaza</td><td class="num"><?= $syncErr ?></td><td><a href="/admin/entegrasyon">listele</a></td></tr>
        <tr><td>Yaklaşan yenileme (7 gün)</td><td class="num"><?= count($acF['upcoming_renewals']) ?></td><td><a href="/admin/kurucu">aksiyon merkezi</a></td></tr>
        <tr><td>Deneme biten (≤48 saat)</td><td class="num"><?= count($acF['trials_ending']) ?></td><td><a href="/admin/kurucu">aksiyon merkezi</a></td></tr>
        <tr><td>Başarısız ödeme (7 gün)</td><td class="num"><?= count($acF['failed_payments']) ?></td><td><a href="/admin/finans">listele</a></td></tr>
      </table>
    </div>
    <?php
    admin_layout_end();
}

/* ---------------- Müşteriler ---------------- */

function admin_customers_page(PDO $db): void {
    $admin = admin_require($db, 'customers.view');
    $q = trim((string)($_GET['q'] ?? ''));
    $status = (string)($_GET['durum'] ?? '');
    $hasStore = (string)($_GET['magaza'] ?? '');
    $page = max(1, (int)($_GET['sayfa'] ?? 1));
    $per = 50;

    $where = ['1=1'];
    $args = [];
    if ($q !== '') { $where[] = '(u.email LIKE ? OR u.name LIKE ?)'; $args[] = "%$q%"; $args[] = "%$q%"; }
    if ($status !== '') {
        $where[] = "EXISTS (SELECT 1 FROM subscriptions s JOIN integrations i ON i.id = s.integration_id WHERE i.user_id = u.id AND s.status = ?)";
        $args[] = $status;
    }
    if ($hasStore === '1') $where[] = 'EXISTS (SELECT 1 FROM integrations i WHERE i.user_id = u.id)';
    if ($hasStore === '0') $where[] = 'NOT EXISTS (SELECT 1 FROM integrations i WHERE i.user_id = u.id)';
    $whereSql = implode(' AND ', $where);

    $st = $db->prepare("SELECT COUNT(*) FROM users u WHERE $whereSql");
    $st->execute($args);
    $total = (int)$st->fetchColumn();

    $st = $db->prepare(
        "SELECT u.*, (SELECT COUNT(*) FROM integrations i WHERE i.user_id = u.id) store_count,
                (SELECT s.status FROM subscriptions s JOIN integrations i ON i.id = s.integration_id
                  WHERE i.user_id = u.id ORDER BY s.id DESC LIMIT 1) sub_status,
                (SELECT s.price_snapshot FROM subscriptions s JOIN integrations i ON i.id = s.integration_id
                  WHERE i.user_id = u.id ORDER BY s.id DESC LIMIT 1) sub_price,
                (SELECT COUNT(*) FROM products pp WHERE pp.user_id = u.id AND (pp.cost IS NULL OR pp.cost <= 0)) no_cost_products,
                (SELECT COUNT(*) FROM orders oo WHERE oo.user_id = u.id AND oo.cost_missing = 1) cost_missing_orders
         FROM users u WHERE $whereSql ORDER BY u.id DESC LIMIT $per OFFSET " . (($page - 1) * $per)
    );
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $pages = max(1, (int)ceil($total / $per));

    admin_layout_start($db, $admin, 'Müşteriler', '/admin/musteriler');
    ?>
    <div class="card">
      <form method="get" action="/admin/musteriler" class="row">
        <div><label>Ara</label><input name="q" value="<?= admin_e($q) ?>" placeholder="e-posta / ad"></div>
        <div><label>Abonelik durumu</label>
          <select name="durum"><option value="">tümü</option>
            <?php foreach (['trialing','active','past_due','canceled','expired','suspended'] as $s): ?>
              <option value="<?= $s ?>" <?= $status === $s ? 'selected' : '' ?>><?= admin_e($s) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div><label>Mağaza</label>
          <select name="magaza"><option value="">tümü</option><option value="1" <?= $hasStore === '1' ? 'selected' : '' ?>>bağlı</option><option value="0" <?= $hasStore === '0' ? 'selected' : '' ?>>bağlı değil</option></select>
        </div>
        <div style="display:flex;align-items:flex-end"><button class="btn" type="submit">Filtrele</button></div>
      </form>
    </div>
    <div class="card">
      <h2><?= number_format($total, 0, ',', '.') ?> müşteri</h2>
      <table><thead><tr><th>#</th><th>E-posta</th><th>Ad</th><th class="num">Mağaza</th><th>Abonelik</th><th class="num">Fiyat</th><th class="num">Maliyetsiz ürün</th><th class="num">Maliyet bekleyen sipariş</th><th>Kayıt</th><th>Son giriş</th><th></th></tr></thead><tbody>
      <?php foreach ($rows as $u): ?>
        <tr>
          <td><?= (int)$u['id'] ?></td>
          <td><?= admin_e((string)$u['email']) ?></td>
          <td class="small"><?= admin_e((string)($u['name'] ?? '')) ?></td>
          <td class="num"><?= (int)$u['store_count'] ?></td>
          <td><?= $u['sub_status'] ? admin_badge((string)$u['sub_status']) : '<span class="muted">yok</span>' ?></td>
          <td class="num"><?= admin_money($u['sub_price'] !== null ? (float)$u['sub_price'] : null) ?></td>
          <td class="num"><?= (int)$u['no_cost_products'] > 0 ? '<span class="adm-badge warn">' . number_format((int)$u['no_cost_products'], 0, ',', '.') . '</span>' : '<span class="adm-badge ok">tam</span>' ?></td>
          <td class="num"><?= (int)$u['cost_missing_orders'] > 0 ? number_format((int)$u['cost_missing_orders'], 0, ',', '.') : '—' ?></td>
          <td class="small"><?= admin_dt((string)$u['created_at'], false) ?></td>
          <td class="small"><?= admin_dt((string)($u['last_login_at'] ?? ''), false) ?></td>
          <td><a class="btn ghost sm" href="/admin/musteri?id=<?= (int)$u['id'] ?>">Detay</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody></table>
      <?php if ($pages > 1): ?>
        <div class="tabs" style="margin-top:12px">
          <?php for ($i = 1; $i <= min($pages, 15); $i++): ?>
            <a class="<?= $i === $page ? 'on' : '' ?>" href="/admin/musteriler?<?= http_build_query(['q'=>$q,'durum'=>$status,'magaza'=>$hasStore,'sayfa'=>$i]) ?>"><?= $i ?></a>
          <?php endfor; ?>
        </div>
      <?php endif; ?>
    </div>
    <?php
    admin_layout_end();
}

function admin_customer_detail_page(PDO $db): void {
    $admin = admin_require($db, 'customers.view');
    $uid = (int)($_GET['id'] ?? 0);
    $st = $db->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$uid]);
    $user = $st->fetch(PDO::FETCH_ASSOC);
    if (!$user) { admin_layout_start($db, $admin, 'Müşteri'); echo '<div class="card">Bulunamadı.</div>'; admin_layout_end(); return; }

    $msg = '';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!admin_csrf_valid($_POST['_csrf'] ?? null)) {
            $msg = 'Oturum doğrulaması başarısız.';
        } else {
            $action = (string)($_POST['action'] ?? '');
            $st = $db->prepare('SELECT s.* FROM subscriptions s JOIN integrations i ON i.id = s.integration_id WHERE i.user_id = ? ORDER BY s.id DESC LIMIT 1');
            $st->execute([$uid]);
            $sub = $st->fetch(PDO::FETCH_ASSOC) ?: null;

            if (in_array($action, ['extend_sub','extend_trial','custom_price','suspend','reactivate','delete_account'], true)) {
                if (!admin_reauth_ok()) { header('Location: /admin/guvenlik?reauth=1&back=/admin/musteri?id=' . $uid); exit; }
            }

            if ($action === 'extend_sub' && $sub) {
                $days = max(1, (int)($_POST['days'] ?? 30));
                $end = gmdate('Y-m-d H:i:s', max(time(), sub_ts((string)$sub['current_period_end'])) + $days * 86400);
                $db->prepare("UPDATE subscriptions SET status = 'active', current_period_end = ?, updated_at = ? WHERE id = ?")
                    ->execute([$end, billing_now(), (int)$sub['id']]);
                admin_audit($db, 'customer.extend_sub', 'subscription', (int)$sub['id'], ['end' => $sub['current_period_end']], ['end' => $end, 'days' => $days]);
                $msg = "Abonelik $days gün uzatıldı.";
            } elseif ($action === 'extend_trial' && $sub) {
                $days = max(1, (int)($_POST['days'] ?? 7));
                $end = gmdate('Y-m-d H:i:s', max(time(), sub_ts((string)$sub['trial_ends_at'])) + $days * 86400);
                $db->prepare("UPDATE subscriptions SET status = 'trialing', trial_ends_at = ?, updated_at = ? WHERE id = ?")
                    ->execute([$end, billing_now(), (int)$sub['id']]);
                admin_audit($db, 'customer.extend_trial', 'subscription', (int)$sub['id'], ['end' => $sub['trial_ends_at']], ['end' => $end, 'days' => $days]);
                $msg = "Deneme $days gün uzatıldı.";
            } elseif ($action === 'custom_price') {
                $planId = (int)($_POST['plan_id'] ?? 0);
                $price = (float)str_replace(',', '.', (string)($_POST['price'] ?? '0'));
                $r = admin_customer_price_set($db, $uid, $planId, $price, 'admin panel');
                $msg = !empty($r['ok']) ? 'Özel fiyat kaydedildi.' : (string)($r['error'] ?? 'Kaydedilemedi.');
            } elseif ($action === 'suspend' && $sub) {
                $r = admin_subscription_status($db, (int)$sub['id'], 'suspended', 'admin tarafından askıya alındı');
                $msg = !empty($r['ok']) ? 'Abonelik askıya alındı.' : (string)($r['error'] ?? 'Yapılamadı.');
            } elseif ($action === 'reactivate' && $sub) {
                $r = admin_subscription_status($db, (int)$sub['id'], 'active', 'admin tarafından geri açıldı');
                $msg = !empty($r['ok']) ? 'Abonelik geri açıldı.' : (string)($r['error'] ?? 'Yapılamadı.');
            } elseif ($action === 'terminate_sessions') {
                $epoch = user_bump_session_epoch($db, $uid);
                admin_audit($db, 'customer.sessions_terminated', 'user', $uid, [], ['epoch' => $epoch]);
                $msg = 'Tüm oturumlar sonlandırıldı.';
            } elseif ($action === 'delete_account') {
                $r = admin_schedule_deletion($db, $uid, (string)($_POST['reason'] ?? ''), 30);
                $msg = !empty($r['ok']) ? 'Hesap silme 30 gün sonrasına planlandı.' : (string)($r['error'] ?? 'Planlanamadı.');
                if (!empty($r['ok'])) admin_audit($db, 'customer.delete_scheduled', 'user', $uid, [], ['scheduled_at' => $r['scheduled_at']]);
            }
        }
    }

    if (isset($_GET['export']) && admin_can($db, $admin, 'customers.view')) {
        $data = admin_export_user($db, $uid);
        admin_audit($db, 'customer.export', 'user', $uid);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="covisca-user-' . $uid . '.json"');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }

    $st = $db->prepare('SELECT s.*, p.name plan_name, i.store_name, i.seller_id FROM subscriptions s
                        JOIN plans p ON p.id = s.plan_id JOIN integrations i ON i.id = s.integration_id
                        WHERE s.user_id = ? ORDER BY s.id DESC');
    $st->execute([$uid]);
    $subs = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $db->prepare('SELECT * FROM integrations WHERE user_id = ? ORDER BY id');
    $st->execute([$uid]);
    $stores = $st->fetchAll(PDO::FETCH_ASSOC);
    $payments = admin_payments_list($db, ['user_id' => $uid, 'limit' => 20]);
    $st = $db->prepare('SELECT * FROM support_tickets WHERE user_id = ? ORDER BY id DESC LIMIT 10');
    $st->execute([$uid]);
    $tickets = $st->fetchAll(PDO::FETCH_ASSOC);
    $deletion = $db->prepare('SELECT * FROM account_deletions WHERE user_id = ? AND purged_at IS NULL');
    $deletion->execute([$uid]);
    $del = $deletion->fetch(PDO::FETCH_ASSOC) ?: null;

    admin_layout_start($db, $admin, 'Müşteri #' . $uid, '/admin/musteriler');
    ?>
    <?php if ($msg !== ''): ?><div class="alert ok"><?= admin_e($msg) ?></div><?php endif; ?>
    <div class="grid g3">
      <div class="card">
        <h2><?= admin_e((string)$user['email']) ?></h2>
        <p class="hint">#<?= $uid ?> · kayıt <?= admin_dt((string)$user['created_at']) ?> · son giriş <?= admin_dt((string)($user['last_login_at'] ?? '')) ?></p>
        <p class="small">E-posta doğrulama: <?= !empty($user['email_verified_at']) ? 'doğrulanmış' : '<span class="adm-badge bad">doğrulanmamış</span>' ?></p>
        <p class="small">Ad: <?= admin_e((string)($user['name'] ?? '—')) ?></p>
        <?php if ($del): ?><p class="small"><span class="adm-badge warn">silme planlandı</span> <?= admin_dt((string)$del['scheduled_at']) ?></p><?php endif; ?>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px">
          <a class="btn ghost sm" href="/admin/musteri?id=<?= $uid ?>&export=1">KVKK veri dışa aktar</a>
          <form method="post" action="/admin/musteri?id=<?= $uid ?>"><?= admin_csrf_field() ?><input type="hidden" name="action" value="terminate_sessions"><button class="btn ghost sm" type="submit">Oturumları sonlandır</button></form>
        </div>
      </div>

      <?php if ($subs): $sub = $subs[0]; ?>
      <div class="card">
        <h2>Abonelik</h2>
        <p><?= admin_badge((string)$sub['status']) ?> · <?= admin_e((string)$sub['plan_name']) ?>
           · <?= admin_money((float)($sub['price_snapshot'] ?? 0)) ?> / <?= (string)$sub['billing_period'] === 'yearly' ? 'yıl' : 'ay' ?></p>
        <p class="small muted">Dönem: <?= admin_dt((string)$sub['current_period_start'], false) ?> → <?= admin_dt((string)$sub['current_period_end'], false) ?>
           <?= (int)($sub['cancel_at_period_end'] ?? 0) === 1 ? ' · iptal planlı' : '' ?></p>
        <form method="post" action="/admin/musteri?id=<?= $uid ?>" style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap">
          <?= admin_csrf_field() ?>
          <div style="flex:1"><label>Uzat (gün)</label><input name="days" value="30" inputmode="numeric"></div>
          <button class="btn sm" name="action" value="extend_sub" type="submit">Aboneliği uzat</button>
        </form>
        <form method="post" action="/admin/musteri?id=<?= $uid ?>" style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;margin-top:8px">
          <?= admin_csrf_field() ?>
          <div style="flex:1"><label>Deneme uzat (gün)</label><input name="days" value="7" inputmode="numeric"></div>
          <button class="btn ghost sm" name="action" value="extend_trial" type="submit">Deneme uzat</button>
        </form>
        <div style="display:flex;gap:8px;margin-top:8px">
          <form method="post" action="/admin/musteri?id=<?= $uid ?>"><?= admin_csrf_field() ?><input type="hidden" name="action" value="suspend"><button class="btn danger sm" type="submit">Askıya al</button></form>
          <form method="post" action="/admin/musteri?id=<?= $uid ?>"><?= admin_csrf_field() ?><input type="hidden" name="action" value="reactivate"><button class="btn ghost sm" type="submit">Geri aç</button></form>
        </div>
      </div>

      <div class="card">
        <h2>Özel fiyat</h2>
        <p class="hint">Mevcut abonelik fiyatını değiştirmez; yeni satın alımlarda geçerli olur.</p>
        <form method="post" action="/admin/musteri?id=<?= $uid ?>">
          <?= admin_csrf_field() ?>
          <div class="f"><label>Paket</label>
            <select name="plan_id"><?php foreach (sub_plans($db, true) as $p): ?><option value="<?= (int)$p['id'] ?>"><?= admin_e((string)$p['name']) ?></option><?php endforeach; ?></select>
          </div>
          <div class="f"><label>Aylık fiyat (₺)</label><input name="price" inputmode="decimal" placeholder="349,90"></div>
          <button class="btn sm" name="action" value="custom_price" type="submit">Kaydet</button>
        </form>
      </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2>Veri Sağlığı <span class="hint" style="font-weight:400">— müşteri desteği için: maliyet/kâr eksikleri</span></h2>
      <?php
        $ph = $db->prepare("SELECT COUNT(*) total, COALESCE(SUM(CASE WHEN cost IS NOT NULL AND cost > 0 THEN 1 ELSE 0 END),0) with_cost FROM products WHERE user_id = ?");
        $ph->execute([$uid]);
        $prod = $ph->fetch(PDO::FETCH_ASSOC);
        $oh = $db->prepare("SELECT COUNT(*) total, COALESCE(SUM(CASE WHEN profit IS NOT NULL AND profit <> 0 THEN 1 ELSE 0 END),0) with_profit, COALESCE(SUM(CASE WHEN cost_missing = 1 THEN 1 ELSE 0 END),0) cost_missing FROM orders WHERE user_id = ?");
        $oh->execute([$uid]);
        $ord = $oh->fetch(PDO::FETCH_ASSOC);
        $pTotal = (int)$prod['total']; $pCost = (int)$prod['with_cost']; $pMissing = $pTotal - $pCost;
        $oTotal = (int)$ord['total']; $oProfit = (int)$ord['with_profit']; $oMissing = (int)$ord['cost_missing'];
        $pPct = $pTotal > 0 ? round($pCost / $pTotal * 100) : 100;
        $oPct = $oTotal > 0 ? round($oProfit / $oTotal * 100) : 100;
      ?>
      <div class="grid g2">
        <div>
          <p><strong>Ürünler</strong> — toplam <?= number_format($pTotal, 0, ',', '.') ?></p>
          <p class="small">Maliyet girilmiş: <span class="adm-badge <?= $pPct >= 90 ? 'ok' : ($pPct > 0 ? 'warn' : 'bad') ?>"><?= number_format($pCost, 0, ',', '.') ?> (<?= $pPct ?>%)</span></p>
          <p class="small">Maliyet girilmemiş: <span class="adm-badge <?= $pMissing > 0 ? 'warn' : 'ok' ?>"><?= number_format($pMissing, 0, ',', '.') ?></span></p>
          <p class="small muted">Destek notu: maliyetsiz ürünler Ürünler ekranından CSV ile toplu yüklenebilir.</p>
        </div>
        <div>
          <p><strong>Siparişler</strong> — toplam <?= number_format($oTotal, 0, ',', '.') ?></p>
          <p class="small">Kârı hesaplanan: <span class="adm-badge <?= $oPct >= 90 ? 'ok' : ($oPct > 0 ? 'warn' : 'bad') ?>"><?= number_format($oProfit, 0, ',', '.') ?> (<?= $oPct ?>%)</span></p>
          <p class="small">Maliyet bekleyen: <span class="adm-badge <?= $oMissing > 0 ? 'warn' : 'ok' ?>"><?= number_format($oMissing, 0, ',', '.') ?></span></p>
          <p class="small muted">Maliyet girildikten sonra senkron koşunca kârlar otomatik dolar.</p>
        </div>
      </div>
    </div>

    <div class="card">
      <h2>Mağazalar</h2>
      <table><thead><tr><th>#</th><th>Pazaryeri</th><th>Satıcı</th><th>Ad</th><th>Durum</th><th>Son senkron</th><th>Hata</th></tr></thead><tbody>
      <?php foreach ($stores as $s): ?>
        <tr><td><?= (int)$s['id'] ?></td><td><?= admin_e((string)$s['marketplace']) ?></td>
        <td class="mono"><?= admin_e(substr((string)$s['seller_id'], 0, 3) . '***') ?></td>
        <td class="small"><?= admin_e((string)($s['store_name'] ?? '')) ?></td>
        <td><?= admin_badge((string)$s['status']) ?></td><td class="small"><?= admin_dt((string)($s['last_sync_at'] ?? '')) ?></td>
        <td class="small muted"><?= admin_e(mb_substr((string)($s['last_error'] ?? ''), 0, 60)) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    </div>

    <div class="card">
      <h2>Ödemeler</h2>
      <table><thead><tr><th>#</th><th>Tarih</th><th>Tutar</th><th>Durum</th><th>İşlem</th></tr></thead><tbody>
      <?php foreach ($payments as $p): ?>
        <tr><td><?= (int)$p['id'] ?></td><td class="small"><?= admin_dt((string)($p['paid_at'] ?? $p['created_at'])) ?></td>
        <td class="num"><?= admin_money((float)$p['amount']) ?></td><td><?= admin_badge((string)$p['status']) ?></td>
        <td class="mono small"><?= admin_e((string)$p['provider_payment_id']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$payments): ?><tr><td colspan="5" class="muted">Ödeme yok.</td></tr><?php endif; ?>
      </tbody></table>
    </div>

    <div class="grid g3">
      <div class="card">
        <h2>Destek</h2>
        <?php foreach ($tickets as $t): ?>
          <p class="small"><a href="/admin/destek?ticket=<?= (int)$t['id'] ?>">#<?= (int)$t['id'] ?> <?= admin_e((string)$t['subject']) ?></a> <?= admin_badge((string)$t['status']) ?></p>
        <?php endforeach; ?>
        <?php if (!$tickets): ?><p class="muted small">Talep yok.</p><?php endif; ?>
      </div>
      <div class="card">
        <h2>KVKK / hesap silme</h2>
        <p class="hint">Silme 30 gün sonra uygulanır; finansal kayıtlar yasal saklama için kalır.</p>
        <form method="post" action="/admin/musteri?id=<?= $uid ?>">
          <?= admin_csrf_field() ?>
          <div class="f"><label>Gerekçe</label><input name="reason" placeholder="talebi"></div>
          <button class="btn danger sm" name="action" value="delete_account" type="submit">Silme planla</button>
        </form>
      </div>
      <div class="card">
        <h2>Son işlemler</h2>
        <?php
        $st = $db->prepare("SELECT * FROM admin_audit WHERE (entity = 'user' AND entity_id = ?) OR (entity = 'subscription' AND entity_id IN (SELECT id FROM subscriptions WHERE user_id = ?)) ORDER BY id DESC LIMIT 8");
        $st->execute([$uid, $uid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a):
        ?>
          <p class="small"><?= admin_dt((string)$a['created_at']) ?> · <span class="mono"><?= admin_e((string)$a['action']) ?></span></p>
        <?php endforeach; ?>
      </div>
    </div>
    <?php
    admin_layout_end();
}

/* ---------------- Paketler ---------------- */

function admin_plans_page(PDO $db): void {
    $admin = admin_require($db, 'plans.view');
    $msg = '';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!admin_can($db, $admin, 'plans.manage')) { http_response_code(403); exit; }
        if (!admin_csrf_valid($_POST['_csrf'] ?? null)) { $msg = 'CSRF hatası.'; }
        else {
            admin_reauth_require($db);
            $action = (string)($_POST['action'] ?? '');
            if ($action === 'price') {
                admin_reauth_require($db);
                $r = admin_plan_price_update($db, (int)$_POST['plan_id'], (float)str_replace(',', '.', (string)$_POST['monthly']), (float)str_replace(',', '.', (string)$_POST['yearly']), (string)$admin['email']);
                $msg = !empty($r['ok']) ? 'Fiyat güncellendi (mevcut aboneler etkilenmez).' : (string)($r['error'] ?? '');
                if (!empty($r['ok'])) admin_notify_security($db, (int)$admin['id'], 'plan_price_changed', 'Paket fiyatı değişti', 'Plan #' . (int)$_POST['plan_id'] . ' • Aylık: ' . (string)($_POST['monthly'] ?? '') . ' • Yıllık: ' . (string)($_POST['yearly'] ?? ''));
            } elseif ($action === 'feature') {
                $r = admin_plan_feature_set($db, (int)$_POST['plan_id'], (string)$_POST['feature'], !empty($_POST['enabled']), (string)$admin['email']);
                $msg = !empty($r['ok']) ? 'Özellik güncellendi.' : (string)($r['error'] ?? '');
            } elseif ($action === 'limit') {
                $r = admin_plan_limit_set($db, (int)$_POST['plan_id'], (string)$_POST['key'], (int)$_POST['value'], (string)$admin['email']);
                $msg = !empty($r['ok']) ? 'Limit güncellendi.' : (string)($r['error'] ?? '');
            } elseif ($action === 'provider_ref') {
                admin_plan_provider_ref($db, (int)$_POST['plan_id'], (string)$_POST['ref'], (string)$admin['email']);
                $msg = 'Sağlayıcı plan referansı kaydedildi.';
            } elseif ($action === 'create') {
                $code = strtolower(preg_replace('/[^a-z0-9_]/i', '', (string)$_POST['code']) ?? '');
                if ($code === '' || sub_plan($db, $code) !== null) { $msg = 'Kod boş veya zaten var.'; }
                else {
                    $db->prepare('INSERT INTO plans (code, name, price_monthly, price_yearly, trial_days, grace_days, is_public, sort_order, created_at, updated_at)
                                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
                        $code, mb_substr(trim((string)$_POST['name']), 0, 60),
                        (float)str_replace(',', '.', (string)$_POST['monthly']), (float)str_replace(',', '.', (string)$_POST['yearly']),
                        max(0, (int)$_POST['trial_days']), max(0, (int)$_POST['grace_days']),
                        !empty($_POST['is_public']) ? 1 : 0, (int)$_POST['sort_order'], billing_now(), billing_now(),
                    ]);
                    admin_audit($db, 'plan.create', 'plan', (int)$db->lastInsertId(), [], ['code' => $code]);
                    $msg = 'Paket oluşturuldu.';
                }
            } elseif ($action === 'toggle') {
                $pid = (int)$_POST['plan_id'];
                $db->prepare('UPDATE plans SET is_active = 1 - is_active, updated_at = ? WHERE id = ?')->execute([billing_now(), $pid]);
                admin_audit($db, 'plan.toggle', 'plan', $pid);
                $msg = 'Paket durumu değiştirildi.';
            }
        }
    }

    $plans = sub_plans($db, false);
    admin_layout_start($db, $admin, 'Paketler', '/admin/paketler');
    if ($msg !== '') echo '<div class="alert ok">' . admin_e($msg) . '</div>';
    ?>
    <div class="card">
      <h2>Yeni paket</h2>
      <form method="post" action="/admin/paketler" class="row">
        <?= admin_csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <div><label>Kod</label><input name="code" required placeholder="growth"></div>
        <div><label>Ad</label><input name="name" required></div>
        <div><label>Aylık ₺</label><input name="monthly" inputmode="decimal" required></div>
        <div><label>Yıllık ₺</label><input name="yearly" inputmode="decimal" required></div>
        <div><label>Deneme gün</label><input name="trial_days" value="7" inputmode="numeric"></div>
        <div><label>Grace gün</label><input name="grace_days" value="3" inputmode="numeric"></div>
        <div><label>Sıra</label><input name="sort_order" value="50" inputmode="numeric"></div>
        <div><label>Herkese açık</label><input type="checkbox" name="is_public" value="1" checked style="width:auto"></div>
        <div style="display:flex;align-items:flex-end"><button class="btn" type="submit">Oluştur</button></div>
      </form>
    </div>

    <?php foreach ($plans as $p): $pid = (int)$p['id'];
        $feats = sub_plan_features($db, $pid); $lims = sub_plan_limits($db, $pid); ?>
      <div class="card">
        <h2><?= admin_e((string)$p['name']) ?> <span class="muted small">(<?= admin_e((string)$p['code']) ?>)</span>
          <?= (int)$p['is_public'] === 1 ? '<span class="adm-badge info">public</span>' : '<span class="adm-badge muted">gizli</span>' ?>
          <?= (int)$p['is_active'] === 1 ? '<span class="adm-badge ok">aktif</span>' : '<span class="adm-badge bad">kapalı</span>' ?></h2>
        <div class="grid g3">
          <form method="post" action="/admin/paketler">
            <?= admin_csrf_field() ?><input type="hidden" name="action" value="price"><input type="hidden" name="plan_id" value="<?= $pid ?>">
            <div class="row">
              <div><label>Aylık</label><input name="monthly" value="<?= number_format((float)$p['price_monthly'], 2, '.', '') ?>"></div>
              <div><label>Yıllık</label><input name="yearly" value="<?= number_format((float)$p['price_yearly'], 2, '.', '') ?>"></div>
            </div>
            <button class="btn sm" type="submit" style="margin-top:8px">Fiyatı güncelle</button>
            <p class="hint" style="margin-top:6px">Mevcut aboneliklerin fiyatı değişmez (snapshot).</p>
          </form>
          <div>
            <label>Özellikler</label>
            <?php foreach (SUB_FEATURES as $fk => $label): $on = !empty($feats[$fk]); ?>
              <form method="post" action="/admin/paketler" style="display:flex;align-items:center;gap:6px;margin-bottom:4px">
                <?= admin_csrf_field() ?><input type="hidden" name="action" value="feature"><input type="hidden" name="plan_id" value="<?= $pid ?>">
                <input type="hidden" name="feature" value="<?= admin_e($fk) ?>">
                <input type="checkbox" name="enabled" value="1" <?= $on ? 'checked' : '' ?> style="width:auto" onchange="this.form.submit()">
                <span class="small"><?= admin_e($label) ?></span>
              </form>
            <?php endforeach; ?>
          </div>
          <div>
            <label>Limitler</label>
            <?php foreach (['report_days','max_products','max_stores'] as $k): ?>
              <form method="post" action="/admin/paketler" style="display:flex;gap:6px;margin-bottom:5px">
                <?= admin_csrf_field() ?><input type="hidden" name="action" value="limit"><input type="hidden" name="plan_id" value="<?= $pid ?>">
                <input type="hidden" name="key" value="<?= $k ?>">
                <span class="small" style="flex:1"><?= admin_e($k) ?></span>
                <input name="value" value="<?= (int)($lims[$k] ?? 0) ?>" style="width:90px">
                <button class="btn ghost sm" type="submit">kaydet</button>
              </form>
            <?php endforeach; ?>
            <form method="post" action="/admin/paketler" style="margin-top:8px">
              <?= admin_csrf_field() ?><input type="hidden" name="action" value="provider_ref"><input type="hidden" name="plan_id" value="<?= $pid ?>">
              <label>iyzico plan referansı</label>
              <div style="display:flex;gap:6px"><input name="ref" value="<?= admin_e((string)($p['provider_plan_ref'] ?? '')) ?>"><button class="btn ghost sm" type="submit">kaydet</button></div>
            </form>
            <form method="post" action="/admin/paketler" style="margin-top:8px">
              <?= admin_csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="plan_id" value="<?= $pid ?>">
              <button class="btn ghost sm" type="submit"><?= (int)$p['is_active'] === 1 ? 'Paketi kapat' : 'Paketi aç' ?></button>
            </form>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
    <?php
    admin_layout_end();
}

/* ---------------- Kampanyalar ---------------- */

function admin_coupons_page(PDO $db): void {
    $admin = admin_require($db, 'coupons.view');
    $msg = '';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!admin_can($db, $admin, 'coupons.manage')) { http_response_code(403); exit; }
        if (!admin_csrf_valid($_POST['_csrf'] ?? null)) { $msg = 'CSRF hatası.'; }
        else {
            admin_reauth_require($db);
            $action = (string)($_POST['action'] ?? '');
            if ($action === 'save') {
                $r = admin_coupon_save($db, $_POST, (string)$admin['email']);
                $msg = !empty($r['ok']) ? 'Kupon kaydedildi.' : (string)($r['error'] ?? '');
            } elseif ($action === 'toggle') {
                $db->prepare('UPDATE coupons SET is_active = 1 - is_active WHERE id = ?')->execute([(int)$_POST['id']]);
                admin_audit($db, 'coupon.toggle', 'coupon', (int)$_POST['id']);
                $msg = 'Kupon durumu değişti.';
            } elseif ($action === 'referral') {
                $uid = (int)$_POST['user_id'];
                $code = strtoupper(substr(hash('sha256', $uid . ':' . bin2hex(random_bytes(8))), 0, 8));
                $db->prepare('INSERT INTO referrals (referrer_user_id, code, reward_amount, status, created_at) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$uid, $code, (float)$_POST['reward'], 'pending', billing_now()]);
                admin_audit($db, 'referral.create', 'user', $uid, [], ['code' => $code]);
                $msg = 'Referans kodu: ' . $code;
            }
        }
    }

    $coupons = $db->query('SELECT * FROM coupons ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
    $refs = $db->query('SELECT r.*, u.email FROM referrals r LEFT JOIN users u ON u.id = r.referrer_user_id ORDER BY r.id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    admin_layout_start($db, $admin, 'Kampanyalar', '/admin/kampanyalar');
    if ($msg !== '') echo '<div class="alert ok">' . admin_e($msg) . '</div>';
    ?>
    <div class="card">
      <h2>Kupon oluştur / güncelle</h2>
      <form method="post" action="/admin/kampanyalar" class="row">
        <?= admin_csrf_field() ?><input type="hidden" name="action" value="save">
        <div><label>Kod</label><input name="code" required placeholder="YENI25"></div>
        <div><label>Tür</label><select name="type"><option value="percent">Yüzde</option><option value="fixed">Sabit ₺</option></select></div>
        <div><label>Değer</label><input name="value" inputmode="decimal" required></div>
        <div><label>Paket (boş = tümü)</label>
          <select name="plan_code"><option value="">tümü</option><?php foreach (sub_plans($db, true) as $p): ?><option value="<?= admin_e((string)$p['code']) ?>"><?= admin_e((string)$p['name']) ?></option><?php endforeach; ?></select>
        </div>
        <div><label>Maks kullanım</label><input name="max_uses" value="0" inputmode="numeric"></div>
        <div><label>Başlangıç</label><input name="starts_at" type="datetime-local"></div>
        <div><label>Bitiş</label><input name="ends_at" type="datetime-local"></div>
        <div><label>Aktif</label><input type="checkbox" name="is_active" value="1" checked style="width:auto"></div>
        <div style="display:flex;align-items:flex-end"><button class="btn" type="submit">Kaydet</button></div>
      </form>
    </div>

    <div class="card">
      <h2>Kuponlar</h2>
      <table><thead><tr><th>Kod</th><th>Tür</th><th class="num">Değer</th><th>Paket</th><th class="num">Kullanım</th><th>Durum</th><th></th></tr></thead><tbody>
      <?php foreach ($coupons as $c): ?>
        <tr><td class="mono"><?= admin_e((string)$c['code']) ?></td><td><?= admin_e((string)$c['type']) ?></td>
        <td class="num"><?= (string)$c['type'] === 'percent' ? '%' . (float)$c['value'] : admin_money((float)$c['value']) ?></td>
        <td><?= admin_e((string)($c['plan_code'] ?? '—')) ?></td>
        <td class="num"><?= (int)$c['used_count'] ?> / <?= (int)$c['max_uses'] === 0 ? '∞' : (int)$c['max_uses'] ?></td>
        <td><?= (int)$c['is_active'] === 1 ? '<span class="adm-badge ok">aktif</span>' : '<span class="adm-badge muted">kapalı</span>' ?></td>
        <td><form method="post" action="/admin/kampanyalar"><?= admin_csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="btn ghost sm" type="submit">Aç/Kapat</button></form></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    </div>

    <div class="card">
      <h2>Referans kampanyası</h2>
      <form method="post" action="/admin/kampanyalar" class="row">
        <?= admin_csrf_field() ?><input type="hidden" name="action" value="referral">
        <div><label>Kullanıcı ID</label><input name="user_id" inputmode="numeric" required></div>
        <div><label>Ödül ₺</label><input name="reward" value="100" inputmode="decimal"></div>
        <div style="display:flex;align-items:flex-end"><button class="btn" type="submit">Kod üret</button></div>
      </form>
      <table><thead><tr><th>Kod</th><th>Davet eden</th><th class="num">Ödül</th><th>Durum</th><th>Tarih</th></tr></thead><tbody>
      <?php foreach ($refs as $r): ?>
        <tr><td class="mono"><?= admin_e((string)$r['code']) ?></td><td class="small"><?= admin_e((string)($r['email'] ?? $r['referrer_user_id'])) ?></td>
        <td class="num"><?= admin_money((float)$r['reward_amount']) ?></td><td><?= admin_badge((string)$r['status']) ?></td>
        <td class="small"><?= admin_dt((string)$r['created_at'], false) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    </div>
    <?php
    admin_layout_end();
}

/* ---------------- CRM ---------------- */

function admin_crm_page(PDO $db): void {
    $admin = admin_require($db, 'crm.view');
    $seg = admin_crm_segments($db);
    $tab = (string)($_GET['tab'] ?? 'no_store');
    $tabs = [
        'no_store' => 'Kayıt olup mağaza bağlamayan (' . count($seg['no_store']) . ')',
        'trial_ending' => 'Denemesi yaklaşan (' . count($seg['trial_ending']) . ')',
        'abandoned' => 'Ödemede kalan (' . count($seg['abandoned']) . ')',
        'inactive' => 'Uzun süredir girmeyen (' . count($seg['inactive']) . ')',
        'churn' => 'İptal / süre bitişi (' . count($seg['churn']) . ')',
    ];
    if (!isset($tabs[$tab])) $tab = 'no_store';

    admin_layout_start($db, $admin, 'CRM', '/admin/crm');
    echo '<div class="tabs">';
    foreach ($tabs as $k => $label) echo '<a class="' . ($tab === $k ? 'on' : '') . '" href="/admin/crm?tab=' . $k . '">' . admin_e($label) . '</a>';
    echo '</div>';

    echo '<div class="card"><table><thead><tr>';
    if ($tab === 'no_store') echo '<th>#</th><th>E-posta</th><th>Kayıt</th><th></th>';
    elseif ($tab === 'trial_ending') echo '<th>Mağaza</th><th>Müşteri</th><th>Deneme bitiş</th><th></th>';
    elseif ($tab === 'abandoned') echo '<th>#</th><th>Müşteri</th><th class="num">Tutar</th><th>Tarih</th><th></th>';
    elseif ($tab === 'inactive') echo '<th>#</th><th>E-posta</th><th>Son giriş</th><th></th>';
    else echo '<th>Mağaza</th><th>Müşteri</th><th>Durum</th><th>Neden</th><th>Tarih</th>';
    echo '</tr></thead><tbody>';

    foreach ($seg[$tab] as $r) {
        echo '<tr>';
        if ($tab === 'no_store') {
            echo '<td>' . (int)$r['id'] . '</td><td>' . admin_e((string)$r['email']) . '</td><td class="small">' . admin_dt((string)$r['created_at'], false) . '</td>';
            echo '<td><a class="btn ghost sm" href="/admin/musteri?id=' . (int)$r['id'] . '">Detay</a></td>';
        } elseif ($tab === 'trial_ending') {
            echo '<td class="small">' . admin_e((string)($r['store_name'] ?: ('Mağaza #' . $r['seller_id']))) . '</td><td class="small">' . admin_e((string)$r['email']) . '</td>';
            echo '<td class="small">' . admin_dt((string)$r['trial_ends_at']) . '</td><td><a class="btn ghost sm" href="/admin/musteri?id=' . (int)$r['user_id'] . '">Detay</a></td>';
        } elseif ($tab === 'abandoned') {
            echo '<td>' . (int)$r['id'] . '</td><td class="small">' . admin_e((string)$r['email']) . '</td><td class="num">' . admin_money((float)$r['amount']) . '</td>';
            echo '<td class="small">' . admin_dt((string)$r['created_at']) . '</td><td><a class="btn ghost sm" href="/admin/musteri?id=' . (int)$r['user_id'] . '">Detay</a></td>';
        } elseif ($tab === 'inactive') {
            echo '<td>' . (int)$r['id'] . '</td><td class="small">' . admin_e((string)$r['email']) . '</td><td class="small">' . admin_dt((string)($r['last_login_at'] ?? '')) . '</td>';
            echo '<td><a class="btn ghost sm" href="/admin/musteri?id=' . (int)$r['id'] . '">Detay</a></td>';
        } else {
            echo '<td class="small">' . admin_e((string)($r['store_name'] ?: '')) . '</td><td class="small">' . admin_e((string)$r['email']) . '</td>';
            echo '<td>' . admin_badge((string)$r['status']) . '</td><td class="small">' . admin_e((string)($r['cancel_reason'] ?? '—')) . '</td>';
            echo '<td class="small">' . admin_dt((string)$r['updated_at'], false) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
    admin_layout_end();
}

/* ---------------- Kurucu merkezi (Aşama 5) ---------------- */

function admin_founder_page(PDO $db): void {
    require_once __DIR__ . '/../../lib/founder.php';
    founder_migrate($db);
    $admin = admin_require($db, 'system.view');
    $msg = '';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!admin_can($db, $admin, 'system.manage')) { http_response_code(403); exit; }
        if (!admin_csrf_valid($_POST['_csrf'] ?? null)) { $msg = 'CSRF hatası.'; }
        else {
            admin_reauth_require($db);
            $action = (string)($_POST['action'] ?? '');
            if ($action === 'flag') {
                $key = (string)($_POST['key'] ?? '');
                if ($key === '') { $msg = 'Anahtar zorunlu.'; }
                else {
                    if ((string)($_POST['op'] ?? 'set') === 'delete') {
                        feature_flag_delete($db, $key);
                        admin_audit($db, 'founder.flag_delete', 'flag', 0, [], ['key' => $key]);
                        $msg = 'Flag silindi.';
                    } else {
                        $audience = (string)($_POST['audience'] ?? '');
                        feature_flag_set($db, $key, !empty($_POST['enabled']), $audience, (string)($_POST['note'] ?? ''));
                        admin_audit($db, 'founder.flag_set', 'flag', 0, [], ['key' => $key, 'enabled' => !empty($_POST['enabled']), 'audience' => $audience]);
                        $msg = 'Flag kaydedildi: ' . admin_e($key);
                    }
                }
            } elseif ($action === 'customer_flag') {
                $ok = customer_flag_set($db, (int)$_POST['user_id'], (string)$_POST['key'], (string)($_POST['mode'] ?? 'deny'));
                admin_audit($db, 'founder.customer_flag', 'user', (int)$_POST['user_id'], [], ['key' => (string)$_POST['key'], 'mode' => (string)($_POST['mode'] ?? 'deny')]);
                $msg = $ok ? 'Müşteri bayrağı kaydedildi.' : 'Geçersiz mod.';
            } elseif ($action === 'beta') {
                beta_member_set($db, (int)$_POST['user_id'], (string)($_POST['op'] ?? 'add') === 'add');
                admin_audit($db, 'founder.beta_member', 'user', (int)$_POST['user_id'], [], ['op' => (string)($_POST['op'] ?? 'add')]);
                $msg = 'Beta üyelik güncellendi.';
            } elseif ($action === 'feedback_handle') {
                $r = feedback_handle($db, (int)$_POST['id'], (int)$admin['id'], (string)($_POST['op'] ?? 'handle') === 'handle');
                admin_audit($db, 'founder.feedback_handle', 'feedback', (int)$_POST['id'], [], ['op' => (string)($_POST['op'] ?? 'handle')]);
                $msg = !empty($r['ok']) ? 'Geri bildirim güncellendi.' : (string)$r['error'];
            } elseif ($action === 'manual_demo') {
                $r = admin_manual_trial($db, (int)$_POST['user_id'], (int)$_POST['integration_id'], (int)$_POST['days'], (string)$admin['email']);
                admin_audit($db, 'founder.manual_demo', 'subscription', (int)($r['subscription_id'] ?? 0), [],
                    ['user_id' => (int)$_POST['user_id'], 'integration_id' => (int)$_POST['integration_id'], 'days' => (int)$_POST['days'], 'ok' => !empty($r['ok'])]);
                $msg = !empty($r['ok']) ? 'Manuel demo oluşturuldu (bitiş: ' . admin_e((string)$r['trial_ends_at']) . ' UTC).' : (string)($r['error'] ?? '');
            } elseif ($action === 'launch_mode') {
                $mode = (string)($_POST['mode'] ?? '');
                if ($mode === 'PRODUCTION' && (string)($_POST['confirm'] ?? '') !== 'PRODUCTION') {
                    $msg = 'PRODUCTION modu için onay kutusuna PRODUCTION yazılmalı.';
                } else {
                    $before = launch_mode($db);
                    $r = launch_mode_set($db, $mode);
                    admin_audit($db, 'founder.launch_mode', 'setting', 0,
                        ['mode' => $before], ['mode' => $mode, 'confirm_typed' => (string)($_POST['confirm'] ?? '') !== '']);
                    $msg = !empty($r['ok']) ? 'Yayın modu güncellendi: ' . admin_e($mode) : (string)($r['error'] ?? '');
                }
            } elseif ($action === 'sandbox_verify') {
                $note = trim((string)($_POST['note'] ?? ''));
                if ($note === '') { $msg = 'Doğrulama notu (iyzico panel tarihi/prova detayı) zorunlu.'; }
                else {
                    sys_setting_set($db, 'iyzico_sandbox_verified', '1');
                    sys_setting_set($db, 'iyzico_sandbox_verified_note', $note);
                    sys_setting_set($db, 'iyzico_sandbox_verified_at', gmdate('Y-m-d H:i:s'));
                    admin_audit($db, 'founder.sandbox_verify', 'setting', 0, [], ['note' => $note]);
                    $msg = 'Sandbox iptal→tahsilat durdurma provası doğrulandı olarak işaretlendi. Otomatik yenileme artık açılabilir.';
                }
            } elseif ($action === 'auto_renewal') {
                $on = !empty($_POST['enabled']) ? '1' : '0';
                if ($on === '1' && (string)sys_setting($db, 'iyzico_sandbox_verified') !== '1') {
                    $msg = 'Otomatik yenileme açılamaz: önce sandbox iptal→tahsilat durdurma provası doğrulanmalı.';
                } else {
                    sys_setting_set($db, 'auto_renewal', $on);
                    admin_audit($db, 'founder.auto_renewal', 'setting', 0, [], ['enabled' => $on]);
                    $msg = $on ? 'Otomatik yenileme açıldı (PRODUCTION + doğrulama koşulları sağlandı).' : 'Otomatik yenileme kapatıldı.';
                }
            } elseif ($action === 'payment_logos') {
                $on = !empty($_POST['enabled']) ? '1' : '0';
                sys_setting_set($db, 'show_payment_logos', $on);
                admin_audit($db, 'founder.payment_logos', 'setting', 0, [], ['enabled' => $on]);
                $msg = $on ? 'Ödeme marka şeridi görünür yapıldı (iyzico incelemesi için).' : 'Ödeme marka şeridi gizlendi.';
            } elseif ($action === 'company_info') {
                company_info_set($db, $_POST);
                admin_audit($db, 'founder.company_info', 'setting', 0, [], ['keys' => implode(',', array_keys($_POST))]);
                $msg = 'Şirket bilgileri kaydedildi.';
            } elseif ($action === 'beta_invite') {
                $r = beta_invite_add($db, (string)($_POST['email'] ?? ''), (string)$admin['email']);
                admin_audit($db, 'founder.beta_invite', 'invite', 0, [], ['email' => (string)($_POST['email'] ?? ''), 'ok' => !empty($r['ok'])]);
                $msg = !empty($r['ok']) ? 'Davet eklendi.' : (string)($r['error'] ?? '');
            } elseif ($action === 'beta_invite_remove') {
                beta_invite_remove($db, (string)($_POST['email'] ?? ''));
                admin_audit($db, 'founder.beta_invite_remove', 'invite', 0, [], ['email' => (string)($_POST['email'] ?? '')]);
                $msg = 'Davet kaldırıldı.';
            } elseif ($action === 'reviewer') {
                if ((string)($_POST['op'] ?? 'provision') === 'revoke') {
                    $r = reviewer_revoke($db, (string)$admin['email']);
                    admin_audit($db, 'founder.reviewer_revoke', 'user', 0, [], ['ok' => !empty($r['ok'])]);
                    $msg = !empty($r['ok']) ? 'İnceleme hesabı iptal edildi (demo verisiyle birlikte silindi).' : (string)($r['error'] ?? '');
                } else {
                    $r = reviewer_provision($db, (string)$admin['email']);
                    admin_audit($db, 'founder.reviewer_provision', 'user', 0, [], ['ok' => !empty($r['ok'])]);
                    if (!empty($r['ok'])) {
                        $msg = 'İnceleme hesabı oluşturuldu — ŞİFRE (bu ekran dışında gösterilmez): '
                            . admin_e((string)$r['password']) . ' · E-posta: iyzico-review@covisca.com';
                    } else { $msg = (string)($r['error'] ?? ''); }
                }
            } elseif ($action === 'announce_email') {
                $r = announcement_email_send($db, (int)$_POST['id'], (string)$admin['email']);
                admin_audit($db, 'founder.announce_email', 'announcement', (int)$_POST['id'], [], [
                    'ok' => !empty($r['ok']), 'sent' => (int)($r['sent'] ?? 0), 'failed' => (int)($r['failed'] ?? 0)]);
                $msg = !empty($r['ok']) ? 'Duyuru e-postası: gönderilen ' . (int)($r['sent'] ?? 0) . ', hatalı ' . (int)($r['failed'] ?? 0) . ' (hedef: pazarlama izni verenler).'
                    : (string)($r['error'] ?? 'Gönderilemedi.');
            }
        }
    }

    $flags = feature_flags_list($db);
    $feedback = feedback_list($db, 50);
    $betas = $db->query('SELECT b.*, u.email FROM beta_members b JOIN users u ON u.id = b.user_id ORDER BY b.user_id LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
    $anns = $db->query('SELECT * FROM announcements ORDER BY id DESC LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
    $today = founder_today_metrics($db);
    $behavior = founder_behavior_summary($db);
    $actions = founder_action_center($db);

    $launch = founder_launch_status($db);
    $invites = beta_invites_list($db, 30);
    $reviewerAt = (string)sys_setting($db, 'reviewer_provisioned_at', '');
    admin_layout_start($db, $admin, 'Kurucu merkezi', '/admin/kurucu');
    if ($msg !== '') echo '<div class="alert ok">' . $msg . '</div>';
    ?>
    <div class="card">
      <h2>Lansman ve Ödeme Durumu</h2>
      <div class="grid g4">
        <div class="kpi"><div class="l">Yayın modu</div><div class="v"><?= admin_e((string)$launch['mode']) ?></div><div class="f"><?= $launch['mode'] === 'PRODUCTION' ? 'herkese açık + gerçek ödeme' : 'kontrollü kabul' ?></div></div>
        <div class="kpi"><div class="l">Üyelik</div><div class="v"><?= $launch['registration'] === 'open' ? 'açık' : 'davetli' ?></div><div class="f">beta davet: <?= (int)$launch['beta_invites'] ?></div></div>
        <div class="kpi"><div class="l">Gerçek ödeme</div><div class="v"><?= $launch['real_payment'] === 'enabled' ? 'AÇIK' : 'KAPALI' ?></div><div class="f">sağlayıcı: <?= admin_e((string)$launch['provider']) ?><?= $launch['iyzico_sandbox_url'] ? ' (sandbox URL)' : '' ?></div></div>
        <div class="kpi"><div class="l">Otomatik yenileme</div><div class="v"><?= $launch['auto_renewal'] === 'enabled' ? 'açık' : 'kapalı' ?></div><div class="f">kapalı: sandbox iptal→tahsilat provası doğrulanmadı</div></div>
        <div class="kpi"><div class="l">Sandbox doğrulama</div><div class="v"><?= sys_setting($db, 'iyzico_sandbox_verified') === '1' ? 'yapıldı' : 'bekliyor' ?></div><div class="f"><?= admin_e((string)sys_setting($db, 'iyzico_sandbox_verified_note')) ?></div></div>
        <div class="kpi"><div class="l">Webhook (24s)</div><div class="v"><?= (int)$launch['webhook_events_24h'] ?></div><div class="f">son: <?= admin_e($launch['webhook_last_received'] !== '' ? $launch['webhook_last_received'] : '—') ?></div></div>
        <div class="kpi"><div class="l">Son başarılı ödeme</div><div class="v"><?= $launch['last_paid_payment'] ? admin_money((float)$launch['last_paid_payment']['amount']) : '—' ?></div><div class="f"><?= $launch['last_paid_payment'] ? admin_e((string)$launch['last_paid_payment']['email']) . ' · ' . admin_e((string)$launch['last_paid_payment']['paid_at']) : 'kayıt yok' ?></div></div>
        <div class="kpi"><div class="l">Son başarısız ödeme</div><div class="v"><?= $launch['last_failed_payment'] ? admin_e((string)$launch['last_failed_payment']['paid_at'] ?? (string)$launch['last_failed_payment']['created_at']) : '—' ?></div><div class="f"><?= $launch['last_failed_payment'] ? admin_e((string)$launch['last_failed_payment']['email']) : 'kayıt yok' ?></div></div>
        <div class="kpi"><div class="l">SMTP</div><div class="v"><?= $launch['smtp'] === 'configured' ? 'bağlı' : 'eksik' ?></div><div class="f">teslim kanıtı ayrıdır (harici)</div></div>
      </div>
      <h3 style="margin-top:12px">Yayın modu değiştir</h3>
      <form method="post" action="/admin/kurucu" class="row">
        <?= admin_csrf_field() ?><input type="hidden" name="action" value="launch_mode">
        <div><label>Mod</label><select name="mode">
          <?php foreach (['PRE_LAUNCH', 'BETA', 'PRODUCTION'] as $m): ?><option value="<?= $m ?>" <?= $launch['mode'] === $m ? 'selected' : '' ?>><?= $m ?></option><?php endforeach; ?>
        </select></div>
        <div><label>PRODUCTION için onay (yazın)</label><input name="confirm" placeholder="PRODUCTION"></div>
        <div><button class="btn" type="submit">Uygula</button></div>
      </form>
      <p class="hint">Mod değişimi reauth + audit ile korunur. PRODUCTION'a geçişte onay kutusuna PRODUCTION yazılmalı; gerçek ödeme yalnız bu modda açılır.</p>
      <h3 style="margin-top:10px">Hukuki metin durumu</h3>
      <p class="small">
        <?php foreach ($launch['legal'] as $k => $v): ?>
          <span class="adm-badge <?= $v === 'reviewed' ? 'ok' : ($v === 'draft' ? 'muted' : 'bad') ?>"><?= admin_e((string)$k) ?>: <?= $v === 'reviewed' ? 'onaylı' : ($v === 'draft' ? 'TASLAK' : 'yok') ?></span>
        <?php endforeach; ?>
      </p>
      <h3 style="margin-top:10px">Sandbox doğrulama + otomatik yenileme</h3>
      <p class="hint">İptal (Abonelik ekranı/panel) → iyzico'daki SONRAKİ tahsilatın durduğunu sandbox'ta
        doğrulayın (IYZICO_SANDBOX_GUIDE.md senaryo 8/iptal). Doğrulama notunu girin; ancak bundan sonra
        otomatik yenileme açılabilir.</p>
      <form method="post" action="/admin/kurucu" class="row">
        <?= admin_csrf_field() ?><input type="hidden" name="action" value="sandbox_verify">
        <div style="grid-column:1/-1"><label>Doğrulama notu (tarih + prova detayı)</label><input name="note" required></div>
        <div><button class="btn sm" type="submit">Doğrulandı olarak işaretle</button></div>
      </form>
      <form method="post" action="/admin/kurucu" class="row" style="margin-top:8px">
        <?= admin_csrf_field() ?><input type="hidden" name="action" value="auto_renewal">
        <label style="font-weight:400"><input type="checkbox" name="enabled" value="1" style="width:auto" <?= sys_setting($db, 'auto_renewal') === '1' ? 'checked' : '' ?>> otomatik yenileme açık</label>
        <div><button class="btn sm" type="submit">Uygula</button></div>
      </form>
      <h3 style="margin-top:10px">Ödeme marka şeridi (iyzico incelemesi)</h3>
      <form method="post" action="/admin/kurucu" style="display:flex;gap:10px;align-items:center">
        <?= admin_csrf_field() ?><input type="hidden" name="action" value="payment_logos">
        <input type="hidden" name="enabled" value="<?= sys_setting($db, 'show_payment_logos') === '1' ? '0' : '1' ?>">
        <button class="btn <?= sys_setting($db, 'show_payment_logos') === '1' ? 'ghost' : '' ?>" type="submit">
          <?= sys_setting($db, 'show_payment_logos') === '1' ? 'Gizle' : 'Göster' ?>
        </button>
        <span class="small muted">Durum: <?= sys_setting($db, 'show_payment_logos') === '1' ? 'görünür (public footer + checkout)' : 'gizli' ?></span>
      </form>
      <p class="hint">Resmî iyzico bandı (iyzico ile öde + Visa/Mastercard/Troy) footer ve ödeme akışında gösterilir;
        gerçek ödeme açılana kadar yanında "başvuru incelemesi sürüyor" açıklaması yer alır.</p>
      <h3 style="margin-top:10px">Açık lansman engelleri</h3>
      <ul class="small">
        <?php foreach ($launch['open_blockers'] as $bk): if ($bk === null) continue; ?><li><?= admin_e((string)$bk) ?></li><?php endforeach; ?>
        <?php if ($launch['company_missing']): ?><li>Şirket bilgileri eksik: <?= admin_e(implode(', ', array_values($launch['company_missing']))) ?></li><?php endif; ?>
      </ul>
    </div>

    <div class="grid g2" style="margin-top:14px">
      <div class="card">
        <h2>Şirket bilgileri (iyzico İletişim gereksinimi)</h2>
        <form method="post" action="/admin/kurucu">
          <?= admin_csrf_field() ?><input type="hidden" name="action" value="company_info">
          <?php foreach (COVISCA_COMPANY_KEYS as $k => $label): ?>
            <div class="f"><label><?= admin_e($label) ?></label>
              <input name="<?= admin_e((string)$k) ?>" value="<?= admin_e((string)sys_setting($db, (string)$k)) ?>"></div>
          <?php endforeach; ?>
          <button class="btn sm" type="submit">Kaydet</button>
        </form>
        <?php if ($launch['company_missing']): ?><p class="hint">Eksik: <?= admin_e(implode(', ', array_values($launch['company_missing']))) ?></p><?php endif; ?>
      </div>

      <div class="card">
        <h2>Beta davetleri (BETA mod kayıt listesi)</h2>
        <form method="post" action="/admin/kurucu" class="row">
          <?= admin_csrf_field() ?><input type="hidden" name="action" value="beta_invite">
          <div><label>E-posta</label><input name="email" type="email" required></div>
          <div><button class="btn sm" type="submit">Davet ekle</button></div>
        </form>
        <table style="margin-top:10px"><thead><tr><th>E-posta</th><th>Tarih</th><th></th></tr></thead><tbody>
        <?php foreach ($invites as $iv): ?>
          <tr><td class="small"><?= admin_e((string)$iv['email']) ?></td><td class="small muted"><?= admin_e((string)$iv['created_at']) ?></td>
              <td><form method="post" action="/admin/kurucu"><?= admin_csrf_field() ?><input type="hidden" name="action" value="beta_invite_remove"><input type="hidden" name="email" value="<?= admin_e((string)$iv['email']) ?>"><button class="btn ghost sm" type="submit">kaldır</button></form></td></tr>
        <?php endforeach; ?>
        </tbody></table>
      </div>
    </div>

    <div class="card" style="margin-top:14px">
      <h2>iyzico inceleme hesabı</h2>
      <p class="small">Sınırlı yetkili inceleme hesabı: sentetik demo mağazası + gerçek motorla hesaplanmış demo raporlar.
        Gerçek müşteri verisine erişemez (veri kullanıcı bazlıdır), admin paneline giremez (/admin → 302),
        gerçek ödeme yapamaz (PRE_LAUNCH/BETA ödeme kapıları). İptal edildiğinde demo verisiyle birlikte silinir.</p>
      <form method="post" action="/admin/kurucu" style="display:flex;gap:10px;align-items:center">
        <?= admin_csrf_field() ?><input type="hidden" name="action" value="reviewer">
        <input type="hidden" name="op" value="<?= $reviewerAt !== '' ? 'revoke' : 'provision' ?>">
        <button class="btn <?= $reviewerAt !== '' ? 'ghost' : '' ?>" type="submit"><?= $reviewerAt !== '' ? 'İnceleme hesabını iptal et' : 'İnceleme hesabı oluştur' ?></button>
        <span class="small muted"><?= $reviewerAt !== '' ? 'oluşturuldu: ' . admin_e($reviewerAt) . ' UTC' : 'henüz oluşturulmadı' ?></span>
      </form>
    </div>

    <div class="grid g4">
      <div class="kpi"><div class="l">Bugün gelir</div><div class="v"><?= admin_money($today['revenue']) ?></div><div class="f">ödenmiş</div></div>
      <div class="kpi"><div class="l">Bugün yeni üye</div><div class="v"><?= (int)$today['new_members'] ?></div><div class="f">kayıt</div></div>
      <div class="kpi"><div class="l">Bugün yeni abonelik</div><div class="v"><?= (int)$today['new_subscriptions'] ?></div><div class="f">ilk ödeme</div></div>
      <div class="kpi"><div class="l">Bugün kayıp</div><div class="v"><?= (int)$today['lost'] ?></div><div class="f">expired/canceled</div></div>
    </div>

    <div class="card" style="margin-top:14px">
      <h2>Aksiyon merkezi</h2>
      <table>
        <tr><td>Başarısız ödeme (7 gün)</td><td class="num"><?= count($actions['failed_payments']) ?></td><td><a href="/admin/finans">finans</a></td></tr>
        <tr><td>Yaklaşan yenileme (7 gün)</td><td class="num"><?= count($actions['upcoming_renewals']) ?></td><td><a href="/admin/musteriler?durum=active">müşteriler</a></td></tr>
        <tr><td>Deneme biten (≤48 saat)</td><td class="num"><?= count($actions['trials_ending']) ?></td><td><a href="/admin/musteriler?durum=trialing">müşteriler</a></td></tr>
        <tr><td>Bağlantı sorunu olan mağaza</td><td class="num"><?= count($actions['connection_issues']) ?></td><td><a href="/admin/entegrasyon">entegrasyon</a></td></tr>
      </table>
      <?php if ($actions['failed_payments']): ?>
        <p class="small" style="margin-top:8px">Son başarısız ödemeler:
          <?php foreach (array_slice($actions['failed_payments'], 0, 5) as $f): ?>
            <a href="/admin/musteri?id=<?= (int)$f['user_id'] ?>">#<?= (int)$f['id'] ?> <?= admin_e((string)$f['email']) ?></a>
          <?php endforeach; ?>
        </p>
      <?php endif; ?>
    </div>

    <div class="grid g2" style="margin-top:14px">
      <div class="card">
        <h2>Feature flags</h2>
        <form method="post" action="/admin/kurucu" class="row">
          <?= admin_csrf_field() ?><input type="hidden" name="action" value="flag">
          <div><label>Anahtar (ör. feature.buybox)</label><input name="key" required></div>
          <div><label>Kitle</label><select name="audience"><option value="">herkes</option><option value="beta">yalnız beta</option></select></div>
          <div><label>Not</label><input name="note"></div>
          <label style="font-weight:400"><input type="checkbox" name="enabled" value="1" style="width:auto" checked> açık</label>
          <div><button class="btn sm" type="submit">Kaydet</button></div>
        </form>
        <table style="margin-top:10px"><thead><tr><th>Anahtar</th><th>Durum</th><th>Kitle</th><th>Not</th><th></th></tr></thead><tbody>
        <?php foreach ($flags as $f): ?>
          <tr><td class="small"><?= admin_e((string)$f['key']) ?></td>
              <td><?= (int)$f['enabled'] === 1 ? '<span class="adm-badge ok">açık</span>' : '<span class="adm-badge muted">kapalı</span>' ?></td>
              <td class="small"><?= admin_e((string)$f['audience'] ?: 'herkes') ?></td>
              <td class="small muted"><?= admin_e((string)$f['note']) ?></td>
              <td><form method="post" action="/admin/kurucu"><?= admin_csrf_field() ?><input type="hidden" name="action" value="flag"><input type="hidden" name="op" value="delete"><input type="hidden" name="key" value="<?= admin_e((string)$f['key']) ?>"><button class="btn ghost sm" type="submit">sil</button></form></td></tr>
        <?php endforeach; ?>
        </tbody></table>
        <p class="hint">Müşteri bazlı bayrak: kullanıcı + anahtar + allow/deny (aşağıda). Plan bazlı kontrol: /admin/paketler.</p>
      </div>

      <div class="card">
        <h2>Beta kullanıcılar</h2>
        <form method="post" action="/admin/kurucu" class="row">
          <?= admin_csrf_field() ?><input type="hidden" name="action" value="beta">
          <div><label>Kullanıcı ID</label><input name="user_id" inputmode="numeric" required></div>
          <div><label>İşlem</label><select name="op"><option value="add">Ekle</option><option value="remove">Çıkar</option></select></div>
          <div><button class="btn sm" type="submit">Uygula</button></div>
        </form>
        <table style="margin-top:10px"><thead><tr><th>ID</th><th>E-posta</th></tr></thead><tbody>
        <?php foreach ($betas as $b): ?><tr><td class="small"><?= (int)$b['user_id'] ?></td><td class="small"><?= admin_e((string)$b['email']) ?></td></tr><?php endforeach; ?>
        </tbody></table>
      </div>
    </div>

    <div class="grid g2" style="margin-top:14px">
      <div class="card">
        <h2>Geri bildirim merkezi</h2>
        <?php if (!$feedback): ?><p class="small muted">Kayıt yok.</p><?php endif; ?>
        <table><thead><tr><th>#</th><th>Kullanıcı</th><th>Mesaj</th><th>Durum</th><th></th></tr></thead><tbody>
        <?php foreach ($feedback as $fb): ?>
          <tr><td class="small"><?= (int)$fb['id'] ?></td><td class="small"><?= admin_e((string)$fb['email']) ?></td>
              <td class="small"><?= admin_e(mb_substr((string)$fb['message'], 0, 120)) ?></td>
              <td><?= $fb['handled_at'] ? '<span class="adm-badge ok">işlendi</span>' : '<span class="adm-badge muted">açık</span>' ?></td>
              <td><form method="post" action="/admin/kurucu"><?= admin_csrf_field() ?><input type="hidden" name="action" value="feedback_handle"><input type="hidden" name="id" value="<?= (int)$fb['id'] ?>"><input type="hidden" name="op" value="<?= $fb['handled_at'] ? 'reopen' : 'handle' ?>"><button class="btn ghost sm" type="submit"><?= $fb['handled_at'] ? 'yeniden aç' : 'işaretle' ?></button></form></td></tr>
        <?php endforeach; ?>
        </tbody></table>
      </div>

      <div class="card">
        <h2>Manuel demo / duyuru e-postası</h2>
        <form method="post" action="/admin/kurucu" class="row">
          <?= admin_csrf_field() ?><input type="hidden" name="action" value="manual_demo">
          <div><label>Kullanıcı ID</label><input name="user_id" inputmode="numeric" required></div>
          <div><label>Mağaza ID</label><input name="integration_id" inputmode="numeric" required></div>
          <div><label>Gün</label><input name="days" inputmode="numeric" value="14" required></div>
          <div><button class="btn sm" type="submit">Demo oluştur</button></div>
        </form>
        <form method="post" action="/admin/kurucu" style="margin-top:10px" class="row">
          <?= admin_csrf_field() ?><input type="hidden" name="action" value="announce_email">
          <div><label>Duyuru</label><select name="id"><?php foreach ($anns as $a): if ((int)$a['is_published'] !== 1) continue; ?><option value="<?= (int)$a['id'] ?>"><?= admin_e((string)$a['title']) ?><?= $a['emailed_at'] ? ' (gönderildi)' : '' ?></option><?php endforeach; ?></select></div>
          <div><button class="btn sm" type="submit">İzinli kullanıcılara gönder</button></div>
        </form>
        <p class="hint">E-posta yalnızca pazarlama izni vermiş ve doğrulanmış kullanıcılara gider; SMTP yoksa hata döner (başarılı sayılmaz).</p>
      </div>
    </div>

    <div class="card" style="margin-top:14px">
      <h2>Müşteri davranışı (yalnız ölçülebilir)</h2>
      <p class="hint"><?= admin_e((string)$behavior['note']) ?></p>
      <p class="small">Bugün giriş yapan: <strong><?= (int)$behavior['logins_today'] ?></strong></p>
      <table><thead><tr><th>Müşteri</th><th class="num">Sipariş</th></tr></thead><tbody>
      <?php foreach ($behavior['top_customers_by_orders'] as $tc): ?>
        <tr><td class="small"><a href="/admin/musteri?id=<?= (int)$tc['id'] ?>"><?= admin_e((string)$tc['email']) ?></a></td><td class="num"><?= (int)$tc['orders'] ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    </div>
    <?php
    admin_layout_end();
}
