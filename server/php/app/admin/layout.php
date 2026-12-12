<?php
declare(strict_types=1);

/*
 * covisca — Super Admin görünüm kabuğu (müşteri panelinden bağımsız).
 */

require_once __DIR__ . '/../../lib/admin.php';

function admin_e(mixed $v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }

function admin_money(?float $v, string $cur = 'TRY'): string {
    if ($v === null) return '—';
    return number_format($v, 2, ',', '.') . ' ' . ($cur === 'TRY' ? '₺' : $cur);
}

function admin_pct(?float $v): string { return $v === null ? 'veri yok' : '%' . number_format($v, 2, ',', '.'); }

function admin_dt(?string $utc, bool $time = true): string {
    if ($utc === null || $utc === '') return '—';
    $ts = strtotime($utc . ' UTC');
    if ($ts === false) return admin_e($utc);
    return date('d.m.Y', $ts) . ($time ? ' ' . date('H:i', $ts) : '');
}

function admin_badge(string $status): string {
    $map = [
        'active' => ['Aktif', 'ok'], 'trialing' => ['Deneme', 'info'], 'past_due' => ['Ödeme bekliyor', 'warn'],
        'canceled' => ['İptal', 'warn'], 'expired' => ['Süresi doldu', 'bad'], 'suspended' => ['Askıda', 'bad'],
        'paid' => ['Ödendi', 'ok'], 'failed' => ['Başarısız', 'bad'], 'refunded' => ['İade', 'warn'],
        'partially_refunded' => ['Kısmi iade', 'warn'], 'disputed' => ['İtiraz', 'bad'],
        'open' => ['Açık', 'info'], 'answered' => ['Yanıtlandı', 'ok'], 'closed' => ['Kapalı', 'muted'],
        'pending' => ['Bekliyor', 'warn'], 'ok' => ['Sağlıklı', 'ok'], 'error' => ['Hata', 'bad'],
    ];
    [$label, $tone] = $map[$status] ?? [$status, 'muted'];
    return '<span class="adm-badge ' . $tone . '">' . admin_e($label) . '</span>';
}

function admin_nav(PDO $db, array $admin): array {
    $items = [
        ['/admin', 'Dashboard', 'dashboard.view'],
        ['/admin/musteriler', 'Müşteriler', 'customers.view'],
        ['/admin/paketler', 'Paketler', 'plans.view'],
        ['/admin/kampanyalar', 'Kampanyalar', 'coupons.view'],
        ['/admin/finans', 'Finans', 'finance.view'],
        ['/admin/eposta', 'E-posta', 'email.view'],
        ['/admin/entegrasyon', 'Entegrasyon', 'integrations.view'],
        ['/admin/sistem', 'Sistem', 'system.view'],
        ['/admin/crm', 'CRM', 'crm.view'],
        ['/admin/destek', 'Destek', 'support.view'],
        ['/admin/personel', 'Personel', 'staff.manage'],
        ['/admin/site', 'Site', 'site.manage'],
    ];
    $out = [];
    foreach ($items as [$href, $label, $perm]) {
        if (admin_can($db, $admin, $perm)) $out[] = [$href, $label];
    }
    return $out;
}

function admin_layout_start(PDO $db, array $admin, string $title, string $active = ''): void {
    if (!headers_sent()) header('Content-Type: text/html; charset=utf-8');
    $nav = admin_nav($db, $admin);
    ?><!doctype html>
<html lang="tr"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= admin_e($title) ?> · covisca admin</title>
<link rel="icon" href="/assets/brand/favicon.svg" type="image/svg+xml">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{--navy:#0B1220;--navy2:#1d2a52;--blue:#3B82F6;--cyan:#38bdf8;--bg:#f4f7fd;--line:#e3e9f4;--text:#0f1a2e;--muted:#7181a0;--ok:#0b7a43;--bad:#c0263d;--warn:#b45309}
*{box-sizing:border-box}body{margin:0;font-family:'Inter',-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif;background:var(--bg);color:var(--text);font-size:14px}
a{color:var(--blue);text-decoration:none}.adm{display:flex;min-height:100vh}
.side{width:236px;background:linear-gradient(180deg,var(--navy),var(--navy2));color:#fff;padding:18px 14px;position:fixed;inset:0 auto 0 0;overflow:auto;z-index:20}
.side .brand{display:flex;align-items:center;gap:9px;font-weight:800;font-size:19px;letter-spacing:.5px;margin-bottom:4px}
.side .brand i{width:28px;height:28px;border-radius:8px;background:var(--blue);display:inline-flex;align-items:center;justify-content:center;font-style:normal;font-weight:800;color:#04122a}
.side .sub{font-size:10px;letter-spacing:2px;color:#7ecbff;margin-bottom:18px}
.side a.n{display:block;color:#c7d6ea;padding:9px 11px;border-radius:9px;margin-bottom:2px;font-size:13.5px}
.side a.n:hover{background:rgba(255,255,255,.06);color:#fff}.side a.n.on{background:var(--blue);color:#fff;font-weight:600}
.side .who{position:absolute;left:14px;right:14px;bottom:14px;font-size:11.5px;color:#9fb4d0;border-top:1px solid rgba(255,255,255,.12);padding-top:12px}
.main{margin-left:236px;flex:1;min-width:0}
.top{background:#fff;border-bottom:1px solid var(--line);padding:12px 22px;display:flex;align-items:center;gap:14px;position:sticky;top:0;z-index:10}
.top h1{font-size:16px;margin:0;font-weight:700}.top .sp{flex:1}.top .pill{font-size:11px;background:#eef5ff;color:#175ea8;padding:4px 9px;border-radius:999px}
.content{padding:20px 22px 40px}
.card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:16px 18px;margin-bottom:16px}
.card h2{font-size:15px;margin:0 0 4px}.card .hint{color:var(--muted);font-size:12px;margin:0 0 12px}
.grid{display:grid;gap:14px}.g4{grid-template-columns:repeat(auto-fit,minmax(190px,1fr))}.g3{grid-template-columns:repeat(auto-fit,minmax(240px,1fr))}
.kpi{background:#fff;border:1px solid var(--line);border-radius:14px;padding:14px 16px}
.kpi .l{font-size:11px;color:var(--muted);letter-spacing:.4px;text-transform:uppercase}.kpi .v{font-size:23px;font-weight:800;margin-top:6px}
.kpi .f{font-size:11.5px;color:var(--muted);margin-top:4px}
table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:9px 10px;border-bottom:1px solid var(--line);vertical-align:top}
th{font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--muted)}tr:hover td{background:#fbfdff}
.num{text-align:right;font-variant-numeric:tabular-nums}
.btn{display:inline-flex;align-items:center;gap:6px;background:linear-gradient(110deg,var(--blue),#8B5CF6);color:#fff;border:0;border-radius:10px;padding:9px 14px;font-weight:600;cursor:pointer;font-size:13px}
.btn.ghost{background:#fff;color:#175ea8;border:1px solid #cfe1f8}.btn.danger{background:#c0392b}.btn.sm{padding:6px 10px;font-size:12px}
input,select,textarea{width:100%;padding:9px 11px;border:1px solid #d6e0ee;border-radius:10px;font:inherit;background:#fff;color:var(--text)}
label{display:block;font-size:12px;font-weight:600;margin:0 0 5px}
.f{margin-bottom:11px}.row{display:grid;gap:10px;grid-template-columns:repeat(auto-fit,minmax(180px,1fr))}
.alert{border-radius:12px;padding:12px 14px;margin-bottom:14px;font-size:13px;border:1px solid}
.alert.ok{background:#eefaf3;border-color:#bfe8d4;color:#0d6b4b}.alert.bad{background:#fdf0ef;border-color:#f3c3be;color:#97271b}
.alert.warn{background:#fff8ec;border-color:#f2ddb8;color:#8a5a12}
.adm-badge{display:inline-block;font-size:11px;padding:3px 8px;border-radius:999px;font-weight:600;background:#eef2f8;color:#44536b}
.adm-badge.ok{background:#e7f7ef;color:var(--ok)}.adm-badge.bad{background:#fdeceb;color:var(--bad)}.adm-badge.warn{background:#fff5e6;color:var(--warn)}.adm-badge.info{background:#e9f3ff;color:#175ea8}.adm-badge.muted{background:#eef2f8;color:#5b6b82}
.muted{color:var(--muted)}.small{font-size:12px}.mono{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px}
pre{background:#0B1220;color:#d7e6ff;padding:14px;border-radius:12px;overflow:auto;font-size:12px}
.tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px}.tabs a{padding:7px 12px;border-radius:999px;background:#fff;border:1px solid var(--line);font-size:12.5px;color:#3c4d66}
.tabs a.on{background:var(--navy);color:#fff;border-color:var(--navy)}
.bar{height:8px;border-radius:6px;background:#e9eff8;overflow:hidden}.bar i{display:block;height:100%;background:linear-gradient(90deg,var(--blue),var(--cyan))}
@media(max-width:900px){.side{position:static;width:100%;display:flex;flex-wrap:wrap;gap:6px;padding:12px}.side .sub,.side .who{display:none}.side a.n{margin:0}.main{margin-left:0}.content{padding:14px}.top{padding:10px 14px}}
</style>
</head><body>
<div class="adm">
  <aside class="side">
    <div class="brand"><img src="/assets/brand/covisca-icon-512.png" alt="Covisca" style="width:28px;height:28px;border-radius:8px;display:block"> covisca</div>
    <div class="sub">SUPER ADMIN</div>
    <?php foreach ($nav as [$href, $label]): ?>
      <a class="n<?= ($active === $href ? ' on' : '') ?>" href="<?= admin_e($href) ?>"><?= admin_e($label) ?></a>
    <?php endforeach; ?>
    <div class="who">
      <?= admin_e((string)$admin['email']) ?><br>
      <span style="color:#7ecbff"><?= admin_e(ADMIN_ROLES[(string)$admin['role']] ?? $admin['role']) ?></span>
      <?php if (!admin_reauth_ok()): ?><br><span style="color:#f0b45a">kritik işlem için yeniden doğrulama gerekli</span><?php endif; ?>
      <br><a href="/admin/guvenlik" style="color:#9fb4d0">Güvenlik</a> · <a href="/admin/cikis" style="color:#9fb4d0">Çıkış</a>
    </div>
  </aside>
  <div class="main">
    <header class="top">
      <h1><?= admin_e($title) ?></h1>
      <span class="sp"></span>
      <?php if (sys_setting($db, 'maintenance_mode') === '1'): ?><span class="pill" style="background:#fff1e6;color:#a45a00">bakım modu açık</span><?php endif; ?>
      <span class="pill">v<?= admin_e(sys_setting($db, 'app_version', '1.0.0')) ?></span>
    </header>
    <main class="content">
<?php
}

function admin_layout_end(): void { ?>
    </main>
  </div>
</div>
</body></html>
<?php
}

function admin_forbidden(array $admin, string $perm): void {
    admin_layout_start($GLOBALS['db'], $admin, 'Yetkisiz');
    echo '<div class="card"><h2>Yetkiniz yok</h2><p class="muted">Bu işlem için <code>' . admin_e($perm)
        . '</code> izni gerekir. Rol: ' . admin_e(ADMIN_ROLES[(string)$admin['role']] ?? $admin['role']) . '</p></div>';
    admin_layout_end();
}

/* ---- Giriş / 2FA ekranları ---- */

function admin_login_page(PDO $db, string $error = '', string $notice = ''): void {
    if (!headers_sent()) header('Content-Type: text/html; charset=utf-8');
    ?><!doctype html><html lang="tr"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Yönetim girişi · covisca</title>
<style>
body{margin:0;font-family:'Inter',-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif;background:radial-gradient(1200px 600px at 20% 0%,#1d2a52,#0B1220);color:#fff;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:18px}
.card{width:100%;max-width:420px;background:#fff;color:#12213c;border-radius:18px;padding:26px}
.brand{font-weight:800;font-size:22px;letter-spacing:.5px;color:#081426}.brand span{color:#229bff}
.sub{font-size:11px;letter-spacing:2px;color:#7b8aa3;margin:4px 0 18px}
label{display:block;font-size:12px;font-weight:700;margin:0 0 6px}
input{width:100%;padding:11px 12px;border:1px solid #d6e0ee;border-radius:11px;font:inherit;margin-bottom:12px}
button{width:100%;padding:12px;border:0;border-radius:11px;background:#229bff;color:#fff;font-weight:700;font-size:14px;cursor:pointer}
.alert{border-radius:11px;padding:10px 12px;font-size:13px;margin-bottom:12px;background:#fdf0ef;color:#97271b;border:1px solid #f3c3be}
.alert.ok{background:#eefaf3;color:#0d6b4b;border-color:#bfe8d4}
.hint{font-size:11.5px;color:#7b8aa3;margin-top:10px}
</style></head><body>
<div class="card">
  <div class="brand">covisca<span>.</span></div>
  <div class="sub">SUPER ADMIN</div>
  <?php if ($error !== ''): ?><div class="alert"><?= admin_e($error) ?></div><?php endif; ?>
  <?php if ($notice !== ''): ?><div class="alert ok"><?= admin_e($notice) ?></div><?php endif; ?>
  <form method="post" action="/admin/giris">
    <?= admin_csrf_field() ?>
    <label for="email">E-posta</label>
    <input id="email" name="email" type="email" autocomplete="username" required>
    <label for="password">Parola</label>
    <input id="password" name="password" type="password" autocomplete="current-password" required>
    <button type="submit">Giriş</button>
  </form>
  <div class="hint">Bu panel yalnız yetkili personel içindir. Tüm girişler kaydedilir.</div>
</div>
</body></html>
<?php
}

function admin_2fa_page(PDO $db, string $error = '', bool $setup = false): void {
    admin_session_start();
    $pendingId = (int)($_SESSION['admin_pending_id'] ?? 0);
    $adminId = (int)($_SESSION['admin_id'] ?? 0);
    $id = $pendingId > 0 ? $pendingId : $adminId;
    $admin = $id > 0 ? admin_by_id($db, $id) : null;
    if ($admin === null) { header('Location: /admin/giris'); exit; }

    $secret = '';
    if ($setup || (int)$admin['twofa_enabled'] !== 1) {
        $secret = admin_twofa_secret($db, $id);
        if ($secret === '') {
            $secret = admin_base32_encode(random_bytes(20));
            $db->prepare('UPDATE admin_users SET twofa_secret_enc = ?, twofa_enabled = 0, updated_at = ? WHERE id = ?')
                ->execute([covisca_encrypt($secret), gmdate('Y-m-d H:i:s'), $id]);
        }
    }
    $otpauth = 'otpauth://totp/covisca:' . rawurlencode((string)$admin['email']) . '?secret=' . $secret . '&issuer=covisca&digits=6&period=30';

    if (!headers_sent()) header('Content-Type: text/html; charset=utf-8');
    ?><!doctype html><html lang="tr"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>2FA · covisca admin</title>
<style>
body{margin:0;font-family:'Inter',-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif;background:radial-gradient(1200px 600px at 20% 0%,#1d2a52,#0B1220);color:#12213c;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:18px}
.card{width:100%;max-width:460px;background:#fff;border-radius:18px;padding:26px}
h2{margin:0 0 6px;font-size:20px}.muted{color:#6b7c95;font-size:13px}
label{display:block;font-size:12px;font-weight:700;margin:14px 0 6px}
input{width:100%;padding:11px 12px;border:1px solid #d6e0ee;border-radius:11px;font:inherit;letter-spacing:6px;text-align:center;font-size:20px}
button{width:100%;padding:12px;border:0;border-radius:11px;background:#229bff;color:#fff;font-weight:700;margin-top:12px;cursor:pointer}
.alert{background:#fdf0ef;color:#97271b;border:1px solid #f3c3be;border-radius:11px;padding:10px;margin-bottom:10px;font-size:13px}
.secret{background:#081426;color:#7ecbff;padding:12px;border-radius:10px;font-family:ui-monospace,monospace;letter-spacing:2px;word-break:break-all;margin:10px 0}
a{color:#175ea8}
</style></head><body>
<div class="card">
  <h2><?= $setup || (int)$admin['twofa_enabled'] !== 1 ? 'İki adımlı doğrulamayı kur' : 'İki adımlı doğrulama' ?></h2>
  <p class="muted">Yönetici hesaplarında 2FA zorunludur. Authenticator uygulamasına aşağıdaki anahtarı ekleyin.</p>
  <?php if ($error !== ''): ?><div class="alert"><?= admin_e($error) ?></div><?php endif; ?>
  <?php if ($secret !== ''): ?>
    <div class="secret"><?= admin_e($secret) ?></div>
    <p class="muted" style="font-size:12px">Hesap: <?= admin_e((string)$admin['email']) ?> · <a href="<?= admin_e($otpauth) ?>">Authenticator bağlantısı</a></p>
  <?php endif; ?>
  <form method="post" action="<?= $setup || (int)$admin['twofa_enabled'] !== 1 ? '/admin/guvenlik' : '/admin/giris' ?>">
    <?= admin_csrf_field() ?>
    <input type="hidden" name="action" value="<?= $setup || (int)$admin['twofa_enabled'] !== 1 ? 'setup_2fa' : '2fa' ?>">
    <label for="code">6 haneli kod veya kurtarma kodu</label>
    <input id="code" name="code" autocomplete="one-time-code" maxlength="32" required autofocus placeholder="000000 veya XXXX-XXXX-XXXX">
    <button type="submit">Doğrula ve giriş yap</button>
  </form>
  <p class="muted" style="margin-top:10px;font-size:12px">Authenticator kodunuzu kaybettiyseniz tek kullanımlık kurtarma kodlarından birini girebilirsiniz.</p>
</div>
</body></html>
<?php
}

function admin_reauth_page(PDO $db, string $error = ''): void {
    $admin = admin_require($db, 'dashboard.view');
    admin_layout_start($db, $admin, 'Güvenlik');
    $back = (string)($_GET['back'] ?? '/admin');
    ?>
    <div class="card" style="max-width:520px">
      <h2>Yeniden kimlik doğrulama</h2>
      <p class="hint">Kritik işlemler (iade, fiyat, abonelik uzatma, silme, bakım modu) için parolanızı doğrulayın. 10 dakika geçerlidir.</p>
      <?php if ($error !== ''): ?><div class="alert bad"><?= admin_e($error) ?></div><?php endif; ?>
      <form method="post" action="/admin/guvenlik">
        <?= admin_csrf_field() ?>
        <input type="hidden" name="action" value="reauth">
        <input type="hidden" name="back" value="<?= admin_e($back) ?>">
        <div class="f"><label for="password">Parola</label><input id="password" name="password" type="password" required></div>
        <button class="btn" type="submit">Doğrula</button>
      </form>
    </div>
    <?php
    admin_layout_end();
}

function admin_security_page(PDO $db): void {
    admin_session_start();
    $admin = admin_current($db);

    // 2FA setup doğrulama
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'setup_2fa') {
        if (!admin_csrf_valid($_POST['_csrf'] ?? null)) { admin_2fa_page($db, 'Oturum doğrulaması başarısız.', true); return; }
        $id = (int)($_SESSION['admin_pending_id'] ?? ($admin['id'] ?? 0));
        $secret = admin_twofa_secret($db, $id);
        $step = null;
        if ($secret === '' || !admin_totp_verify($secret, (string)($_POST['code'] ?? ''), $step)) {
            admin_2fa_page($db, 'Kod hatalı. Authenticator saatini kontrol edin.', true);
            return;
        }
        if ($step === null || !admin_totp_claim($db, $id, (int)$step)) {
            admin_2fa_page($db, 'Bu kod zaten kullanıldı. Yeni kodu bekleyin.', true);
            return;
        }
        $db->prepare('UPDATE admin_users SET twofa_enabled = 1, twofa_confirmed_at = ?, updated_at = ? WHERE id = ?')
            ->execute([gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s'), $id]);
        $recovery = admin_recovery_generate($db, $id, 10);
        if ($admin === null) {
            $row = admin_by_id($db, $id);
            session_regenerate_id(true);
            $_SESSION['admin_id'] = $id;
            $_SESSION['admin_epoch'] = (int)$row['id'] . ':' . (string)$row['twofa_confirmed_at'];
            unset($_SESSION['admin_pending_id']);
            admin_session_issue($db, $id);
        }
        admin_audit($db, 'admin.twofa_enabled', 'admin', $id);
        admin_recovery_show_page($db, admin_by_id($db, $id) ?? [], $recovery);
        return;
    }

    // reauth
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'reauth') {
        if (!admin_csrf_valid($_POST['_csrf'] ?? null)) { admin_reauth_page($db, 'Oturum doğrulaması başarısız.'); return; }
        $r = admin_reauth_confirm($db, (string)($_POST['password'] ?? ''));
        if (empty($r['ok'])) { admin_reauth_page($db, (string)($r['error'] ?? 'Hata.')); return; }
        $back = (string)($_POST['back'] ?? '/admin');
        if (!str_starts_with($back, '/admin')) $back = '/admin';
        header('Location: ' . $back);
        exit;
    }

    // oturum sonlandırma
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'revoke_session') {
        $admin = admin_require($db, 'dashboard.view');
        if (!admin_csrf_valid($_POST['_csrf'] ?? null)) { admin_reauth_page($db, 'CSRF hatası.'); return; }
        $sid = (string)($_POST['sid'] ?? '');
        if ($sid !== '') {
            admin_session_revoke($db, $sid, 'manual_revoke');
            admin_audit($db, 'admin.session_revoke', 'admin_session', 0, [], ['sid' => substr($sid, 0, 12) . '…']);
        }
        header('Location: /admin/guvenlik'); exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'revoke_all_sessions') {
        $admin = admin_require($db, 'dashboard.view');
        if (!admin_csrf_valid($_POST['_csrf'] ?? null)) { admin_reauth_page($db, 'CSRF hatası.'); return; }
        $except = (string)($_SESSION['admin_sid'] ?? '');
        $n = admin_session_revoke_all($db, (int)$admin['id'], 'manual_revoke_all', $except);
        admin_audit($db, 'admin.session_revoke_all', 'admin', (int)$admin['id'], [], ['revoked' => $n]);
        header('Location: /admin/guvenlik'); exit;
    }

    if (isset($_GET['reauth'])) { admin_reauth_page($db); return; }
    if (isset($_GET['setup']) || ($admin !== null && (int)$admin['twofa_enabled'] !== 1)) { admin_2fa_page($db, '', true); return; }

    $admin = admin_require($db, 'dashboard.view');
    $left = max(0, (int)($_SESSION['admin_reauth_until'] ?? 0) - time());
    $sid = (string)($_SESSION['admin_sid'] ?? '');
    $sessions = admin_sessions_list($db, (int)$admin['id']);
    $recoveryLeft = admin_recovery_remaining($db, (int)$admin['id']);
    $canAudit = admin_can($db, $admin, 'audit.view');
    $verify = $canAudit ? admin_audit_verify($db, 2000) : [];
    admin_layout_start($db, $admin, 'Güvenlik', '/admin/guvenlik');
    ?>
    <div class="grid g3">
      <div class="card">
        <h2>Oturum güvenliği</h2>
        <p class="hint">2FA aktif • kritik işlem penceresi: <?= $left > 0 ? (int)ceil($left / 60) . ' dk' : 'kapalı' ?></p>
        <p class="small muted">Boşta kalma: 15 dk • Mutlak oturum: 8 saat • Oturum ID: <span class="mono"><?= admin_e(substr($sid,0,12)) ?>…</span></p>
        <p class="small muted">Kalan kurtarma kodu: <strong><?= $recoveryLeft ?></strong></p>
        <form method="post" action="/admin/guvenlik" style="margin-top:10px">
          <?= admin_csrf_field() ?><input type="hidden" name="action" value="revoke_all_sessions">
          <button class="btn ghost" type="submit">Diğer tüm oturumları sonlandır</button>
        </form>
      </div>
      <?php if ($canAudit): ?>
      <div class="card">
        <h2>Denetim bütünlüğü</h2>
        <?php if (!empty($verify['ok'])): ?>
          <p><span class="adm-badge ok">Doğrulandı</span></p>
          <p class="small muted">Kontrol edilen kayıt: <?= (int)$verify['checked'] ?> • Dış kayıt satırı: <?= (int)$verify['external_lines'] ?></p>
        <?php else: ?>
          <p><span class="adm-badge bad">Bütünlük hatası</span></p>
          <p class="small muted"><?= admin_e((string)($verify['error'] ?? 'bilinmiyor')) ?> (kayıt #<?= (int)($verify['id'] ?? 0) ?>)</p>
        <?php endif; ?>
        <p class="small muted" style="margin-top:8px">Dış kayıt: <span class="mono"><?= admin_e((string)($verify['external_path'] ?? '')) ?></span></p>
      </div>
      <div class="card">
        <h2>Son güvenlik olayları</h2>
        <table><thead><tr><th>Zaman</th><th>Olay</th></tr></thead><tbody>
        <?php foreach ($db->query('SELECT created_at, kind, severity, ip FROM admin_security_events ORDER BY id DESC LIMIT 10') as $e): ?>
          <tr><td class="small"><?= admin_dt((string)$e['created_at']) ?></td><td class="small"><span class="adm-badge <?= $e['severity']==='warn'?'warn':'muted' ?>"><?= admin_e((string)$e['kind']) ?></span> <span class="muted"><?= admin_e((string)$e['ip']) ?></span></td></tr>
        <?php endforeach; ?>
        </tbody></table>
      <?php endif; ?>
      </div>
    </div>

    <div class="card">
      <h2>Aktif oturumlar</h2>
      <table><thead><tr><th>Oturum</th><th>IP</th><th>Cihaz</th><th>Son görülen</th><th>Mutlak bitiş</th><th>Durum</th><th></th></tr></thead><tbody>
      <?php foreach ($sessions as $sess): $revoked = !empty($sess['revoked_at']); $current = ((string)$sess['id'] === $sid); ?>
        <tr>
          <td class="mono small"><?= admin_e(substr((string)$sess['id'],0,12)) ?>… <?= $current ? '<span class="adm-badge ok">bu cihaz</span>' : '' ?></td>
          <td class="small"><?= admin_e((string)$sess['ip']) ?></td>
          <td class="small muted"><?= admin_e(mb_substr((string)$sess['user_agent'],0,60)) ?></td>
          <td class="small"><?= admin_dt((string)$sess['last_seen_at']) ?></td>
          <td class="small"><?= admin_dt((string)$sess['absolute_expires_at']) ?></td>
          <td><?= $revoked ? '<span class="adm-badge bad">sonlandırıldı</span>' : '<span class="adm-badge ok">aktif</span>' ?></td>
          <td><?php if (!$revoked): ?><form method="post" action="/admin/guvenlik" style="display:inline"><?= admin_csrf_field() ?><input type="hidden" name="action" value="revoke_session"><input type="hidden" name="sid" value="<?= admin_e((string)$sess['id']) ?>"><button class="btn ghost sm" type="submit">Sonlandır</button></form><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$sessions): ?><tr><td colspan="7" class="muted small">Oturum kaydı yok (eski oturum; yeniden girişte kayıt oluşur).</td></tr><?php endif; ?>
      </tbody></table>
    </div>

    <?php if ($canAudit): ?>
    <div class="card">
      <h2>Son yönetici işlemleri</h2>
      <table><thead><tr><th>Tarih</th><th>Yönetici</th><th>İşlem</th><th>Varlık</th></tr></thead><tbody>
      <?php foreach ($db->query('SELECT * FROM admin_audit ORDER BY id DESC LIMIT 20') as $a): ?>
        <tr><td class="small"><?= admin_dt((string)$a['created_at']) ?></td><td class="small"><?= admin_e((string)$a['admin_email']) ?></td>
        <td class="mono"><?= admin_e((string)$a['action']) ?></td><td class="small"><?= admin_e((string)$a['entity']) ?> #<?= (int)$a['entity_id'] ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    </div>
    <?php endif; ?>
    <?php
    admin_layout_end();
}

function admin_recovery_show_page(PDO $db, array $admin, array $codes): void {
    if (!headers_sent()) header('Content-Type: text/html; charset=utf-8');
    ?><!doctype html><html lang="tr"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Kurtarma kodları — covisca admin</title>
<style>
body{margin:0;font-family:'Inter',-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif;background:#f3f6fb;color:#12213c;padding:24px}
.card{max-width:720px;margin:0 auto;background:#fff;border:1px solid #e3e9f3;border-radius:16px;padding:24px}
h1{margin:0 0 8px;font-size:22px}.muted{color:#6b7c95;font-size:13px}
.codes{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;margin:16px 0}
.codes code{display:block;background:#081426;color:#7ecbff;padding:10px 12px;border-radius:10px;font-size:15px;letter-spacing:1px;text-align:center}
.warn{background:#fff8ec;border:1px solid #f2ddb8;color:#8a5a12;padding:12px 14px;border-radius:12px;font-size:13px}
.btn{display:inline-flex;background:#229bff;color:#fff;border:0;border-radius:10px;padding:10px 16px;font-weight:700;text-decoration:none;margin-top:14px}
</style></head><body>
<div class="card">
  <h1>Kurtarma kodları</h1>
  <p class="muted">Bu kodlar <strong>yalnızca bir kez</strong> gösterilir. Güvenli bir parola yöneticisine kaydedin. Her kod tek kullanımlıktır; kullanıldığında geçersiz olur.</p>
  <div class="warn">2FA cihazınızı kaybederseniz giriş için bu kodlardan birini kullanabilirsiniz. Kodları paylaşmayın.</div>
  <div class="codes"><?php foreach ($codes as $c): ?><code><?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?></code><?php endforeach; ?></div>
  <p class="muted">Hesap: <?= htmlspecialchars((string)($admin['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?> • Üretilme: <?= gmdate('Y-m-d H:i:s') ?> UTC</p>
  <a class="btn" href="/admin">Kodları kaydettim, panele devam et</a>
</div>
</body></html><?php
}


