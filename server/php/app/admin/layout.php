<?php
declare(strict_types=1);

/*
 * covisca — Super Admin görünüm kabuğu (müşteri panelinden bağımsız).
 */

require_once __DIR__ . '/../../lib/admin.php';
require_once __DIR__ . '/../brand.php';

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
        ['/admin', 'Genel Bakış', 'dashboard.view'],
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

function admin_brand_links(): void {
    app_brand_link();
    ?>
<link rel="stylesheet" href="/assets/admin.css?v=<?= (int)filemtime(__DIR__ . '/../../public/assets/admin.css') ?>">
    <?php
}

function admin_layout_start(PDO $db, array $admin, string $title, string $active = ''): void {
    if (!headers_sent()) header('Content-Type: text/html; charset=utf-8');
    $nav = admin_nav($db, $admin);
    ?><!doctype html>
<html lang="tr"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= admin_e($title) ?> · covisca admin</title>
<link rel="icon" href="/assets/brand/favicon.svg" type="image/svg+xml">
<?php admin_brand_links(); ?>
</head><body class="adm-console">
<div class="adm">
  <header class="adm-masthead">
    <div class="adm-masthead-inner">
      <a class="adm-brand" href="/admin">
        <img src="/assets/brand/covisca-logo-koyu-zemin.svg" alt="Covisca">
        <span>Yönetim</span>
      </a>
      <div class="adm-account">
        <div class="adm-account-details">
          <strong><?= admin_e(ADMIN_ROLES[(string)$admin['role']] ?? $admin['role']) ?></strong>
          <span><?= admin_e($admin['email']) ?></span>
        </div>
        <a href="/admin/guvenlik">Güvenlik</a>
        <a href="/admin/cikis">Çıkış</a>
      </div>
    </div>
    <nav class="adm-navigation" aria-label="Yönetim menüsü">
      <?php foreach ($nav as [$href, $label]): ?>
        <a href="<?= admin_e($href) ?>"<?= $active === $href ? ' aria-current="page"' : '' ?>><?= admin_e($label) ?></a>
      <?php endforeach; ?>
    </nav>
  </header>
  <div class="main">
    <header class="top">
      <h1><?= admin_e($title) ?></h1>
      <div class="adm-status">
      <?php if (!admin_reauth_ok()): ?><span class="adm-reauth">Kritik işlemler doğrulama gerektirir</span><?php endif; ?>
      <?php if (sys_setting($db, 'maintenance_mode') === '1'): ?><span class="pill" style="background:#fff1e6;color:#a45a00">bakım modu açık</span><?php endif; ?>
      <span class="pill">v<?= admin_e(sys_setting($db, 'app_version', '1.0.0')) ?></span>
      </div>
    </header>
    <main class="content">
<?php
}

function admin_layout_end(): void { ?>
    </main>
  </div>
</div>
<script src="/assets/admin.js?v=<?= (int)filemtime(__DIR__ . '/../../public/assets/admin.js') ?>" defer></script>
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
<link rel="icon" href="/assets/brand/favicon.svg" type="image/svg+xml">
<?php admin_brand_links(); ?>
</head><body class="adm-auth">
<div class="card">
  <img class="adm-auth-logo" src="/assets/brand/covisca-logo.svg" alt="Covisca">
  <h1>Yönetim girişi</h1>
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
<link rel="icon" href="/assets/brand/favicon.svg" type="image/svg+xml">
<?php admin_brand_links(); ?>
</head><body class="adm-auth">
<div class="card">
  <img class="adm-auth-logo" src="/assets/brand/covisca-logo.svg" alt="Covisca">
  <h1><?= $setup || (int)$admin['twofa_enabled'] !== 1 ? 'İki adımlı doğrulamayı kur' : 'İki adımlı doğrulama' ?></h1>
  <p class="muted"><?= $secret !== '' ? 'Aşağıdaki anahtarı doğrulama uygulamanıza ekleyin.' : 'Doğrulama uygulamanızdaki 6 haneli kodu girin.' ?></p>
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
<link rel="icon" href="/assets/brand/favicon.svg" type="image/svg+xml">
<?php admin_brand_links(); ?>
</head><body class="adm-auth">
<div class="card adm-recovery">
  <img class="adm-auth-logo" src="/assets/brand/covisca-logo.svg" alt="Covisca">
  <h1>Kurtarma kodları</h1>
  <p class="muted">Bu kodlar <strong>yalnızca bir kez</strong> gösterilir. Güvenli bir parola yöneticisine kaydedin. Her kod tek kullanımlıktır; kullanıldığında geçersiz olur.</p>
  <div class="alert warn">2FA cihazınızı kaybederseniz giriş için bu kodlardan birini kullanabilirsiniz. Kodları paylaşmayın.</div>
  <div class="codes"><?php foreach ($codes as $c): ?><code><?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?></code><?php endforeach; ?></div>
  <p class="muted">Hesap: <?= htmlspecialchars((string)($admin['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?> • Üretilme: <?= gmdate('Y-m-d H:i:s') ?> UTC</p>
  <a class="btn" href="/admin">Kodları kaydettim, panele devam et</a>
</div>
</body></html><?php
}


