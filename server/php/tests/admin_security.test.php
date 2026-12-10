<?php
declare(strict_types=1);

$coviscaTestData = sys_get_temp_dir() . '/covisca-test-' . bin2hex(random_bytes(6));
putenv('COVISCA_DATA_DIR=' . $coviscaTestData);

/*
 * covisca — Super Admin güvenlik denetimi (bağımsız test).
 *
 * Amaç: Aşama 1 kabul kriterlerini kaynak + şema düzeyinde doğrulamak.
 * Bu test canlı veri kullanmaz; SQLite in-memory DB ile çalışır.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/session.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/integration.php';
require __DIR__ . '/../lib/subscription.php';
require __DIR__ . '/../lib/billing.php';
require __DIR__ . '/../lib/admin.php';

$passed = 0; $failed = 0;
function check(string $l, string $a, string $e): void {
    global $passed, $failed;
    if ($a === $e) { $passed++; } else { $failed++; fwrite(STDERR, "  ✗ {$l}: beklenen \"{$e}\", alınan \"{$a}\"\n"); }
}
function ok(string $l, bool $c): void { check($l, $c ? '1' : '0', '1'); }

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON');
covisca_migrate($db);

$adminDir = __DIR__ . '/../app/admin';
$files = ['router.php', 'layout.php', 'pages_core.php', 'pages_ops.php'];
$source = [];
foreach ($files as $f) $source[$f] = (string)file_get_contents($adminDir . '/' . $f);

/* ---- 1) Router: her korumalı rota RBAC izniyle eşleşir ---- */
ok('router admin_require kullanır', str_contains($source['router.php'], 'admin_require($db, $perm)'));
foreach ([
    '/admin/musteriler' => 'customers.view',
    '/admin/paketler' => 'plans.view',
    '/admin/kampanyalar' => 'coupons.view',
    '/admin/finans' => 'finance.view',
    '/admin/eposta' => 'email.view',
    '/admin/entegrasyon' => 'integrations.view',
    '/admin/sistem' => 'system.view',
    '/admin/crm' => 'crm.view',
    '/admin/destek' => 'support.view',
    '/admin/personel' => 'staff.manage',
    '/admin/site' => 'site.manage',
] as $route => $perm) {
    ok("rota izni: {$route} -> {$perm}", str_contains($source['router.php'], "'{$route}' => [") && str_contains($source['router.php'], "'{$perm}'"));
}

/* ---- 2) Sayfa fonksiyonları: admin_require + POST CSRF + kritik reauth ---- */
function page_body(string $src, string $fn): string {
    $start = strpos($src, 'function ' . $fn . '(');
    if ($start === false) return '';
    $next = strpos($src, "\nfunction ", $start + 10);
    return $next === false ? substr($src, $start) : substr($src, $start, $next - $start);
}

$allPages = $source['pages_core.php'] . $source['pages_ops.php'] . $source['layout.php'];
preg_match_all('/function (admin_[a-z_]+_page)\(PDO \$db/', $allPages, $m);
ok('admin sayfa fonksiyonları bulundu', count($m[1]) >= 10);
foreach (array_unique($m[1]) as $fn) {
    $body = page_body($allPages, $fn);
    if ($body === '') continue;
    if (in_array($fn, ['admin_login_page', 'admin_recovery_show_page'], true)) continue; // herkese açık ekranlar
    ok("{$fn}: admin_require/admin_current", str_contains($body, 'admin_require(') || str_contains($body, 'admin_current('));
    if (str_contains($body, "REQUEST_METHOD") && str_contains($body, 'POST')) {
        ok("{$fn}: POST CSRF", str_contains($body, 'admin_csrf_valid'));
    }
}
foreach (['admin_customer_detail_page', 'admin_plans_page', 'admin_coupons_page', 'admin_finance_page',
          'admin_email_page', 'admin_integrations_page', 'admin_system_page', 'admin_staff_page', 'admin_site_page'] as $fn) {
    $body = page_body($allPages, $fn);
    ok("{$fn}: kritik işlem reauth", str_contains($body, 'admin_reauth_require') || str_contains($body, 'admin_reauth_ok'));
}

/* ---- 3) GET ile veri değiştiren SQL yok ---- */
$getMutation = false;
foreach ($source as $f => $src) {
    foreach (explode("\n", $src) as $line) {
        if (str_contains($line, '$_GET') && preg_match('/(INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM)/i', $line)) {
            $getMutation = true;
        }
    }
}
ok('GET ile INSERT/UPDATE/DELETE yok', !$getMutation);
ok('GET action parametresiyle mutation yok', !str_contains($allPages, '$_GET[\'action\']'));

/* ---- 4) Oturum çerezi sertleştirmesi ---- */
$adminLib = (string)file_get_contents(__DIR__ . '/../lib/admin.php');
ok('cookie HttpOnly', str_contains($adminLib, "'cookie_httponly' => true"));
ok('cookie SameSite', str_contains($adminLib, "'cookie_samesite' => 'Lax'"));
ok('cookie Secure koşullu', str_contains($adminLib, "'cookie_secure' => \$https"));
ok('session strict mode', str_contains($adminLib, "'use_strict_mode' => true"));
ok('session use_only_cookies', str_contains($adminLib, "'use_only_cookies' => true"));
ok('idle TTL 900', str_contains($adminLib, 'ADMIN_IDLE_TTL = 900'));
ok('absolute TTL 28800', str_contains($adminLib, 'ADMIN_ABSOLUTE_TTL = 28800'));
ok('max session sabiti', str_contains($adminLib, 'ADMIN_MAX_SESSIONS'));

/* ---- 5) CLI güvenliği ---- */
$cli = (string)file_get_contents(__DIR__ . '/../admin.php');
$auditCli = (string)file_get_contents(__DIR__ . '/../audit.php');
ok('admin.php CLI guard', str_contains($cli, "PHP_SAPI !== 'cli'"));
ok('audit.php CLI guard', str_contains($auditCli, "PHP_SAPI !== 'cli'"));
ok('admin.php parolayı argv’den almaz', !str_contains($cli, '$pass = (string)($argv[3]'));
ok('admin.php gizli okuma (stty/PowerShell)', str_contains($cli, 'stty -echo') && str_contains($cli, 'AsSecureString'));

/* ---- 6) Şema: audit append-only + oturum/kurtarma/TOTP tabloları ---- */
$triggers = array_column($db->query("SELECT name FROM sqlite_master WHERE type = 'trigger'")->fetchAll(PDO::FETCH_ASSOC), 'name');
ok('audit UPDATE trigger', in_array('trg_admin_audit_no_update', $triggers, true));
ok('audit DELETE trigger', in_array('trg_admin_audit_no_delete', $triggers, true));
foreach (['admin_sessions', 'admin_recovery_codes', 'admin_totp_used', 'admin_security_events'] as $t) {
    ok("tablo var: {$t}", (int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = '{$t}'")->fetchColumn() === 1);
}

/* ---- 7) Müşteri oturumu admin’e karışamaz ---- */
$_SESSION = [];
$_SESSION['user_id'] = 99;
$_SESSION['user_epoch'] = '99:x';
ok('müşteri oturumu admin_current null', admin_current($db) === null);

/* ---- 8) Dört rol için pozitif/negatif izin matrisi ---- */
$r = admin_user_create($db, 'sec-super@covisca.com', 'SecurityParola-123', 'S', 'super_admin');
$super = admin_by_id($db, (int)$r['id']);
$r = admin_user_create($db, 'sec-tech@covisca.com', 'SecurityParola-123', 'T', 'tech_support');
$tech = admin_by_id($db, (int)$r['id']);
$r = admin_user_create($db, 'sec-cs@covisca.com', 'SecurityParola-123', 'C', 'customer_support');
$cs = admin_by_id($db, (int)$r['id']);
$r = admin_user_create($db, 'sec-sales@covisca.com', 'SecurityParola-123', 'S', 'sales');
$sales = admin_by_id($db, (int)$r['id']);
ok('super_admin *', admin_can($db, $super, 'anything'));
ok('tech_support system.manage +', admin_can($db, $tech, 'system.manage'));
ok('tech_support staff.manage -', !admin_can($db, $tech, 'staff.manage'));
ok('customer_support customers.view +', admin_can($db, $cs, 'customers.view'));
ok('customer_support finance.manage -', !admin_can($db, $cs, 'finance.manage'));
ok('sales coupons.manage +', admin_can($db, $sales, 'coupons.manage'));
ok('sales staff.manage -', !admin_can($db, $sales, 'staff.manage'));

/* ---- 9) Endpoint envanteri sayısı ---- */
$actions = 0;
foreach (['pages_core.php', 'pages_ops.php'] as $f) {
    preg_match_all("/\\\$action === '/", $source[$f], $mm);
    $actions += count($mm[0]);
}
ok('envanterde en az 25 POST aksiyonu', $actions >= 25);

/* ---- 10) Audit redaksiyon + bütünlük ---- */
admin_audit($db, 'security.test', 'test', 1, ['password' => 'Sifre123', 'smtp_pass' => 'x'], ['api_key' => 'sk']);
$row = $db->query('SELECT before_json, after_json FROM admin_audit ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
ok('audit redaksiyon', !str_contains((string)$row['before_json'], 'Sifre123') && !str_contains((string)$row['after_json'], 'sk'));
$verify = admin_audit_verify($db, 1000);
ok('audit zinciri geçerli', !empty($verify['ok']));

echo $failed === 0
    ? "✔ Admin güvenlik denetimi geçti: {$passed} kontrol.\n"
    : "✗ {$failed} kontrol başarısız, {$passed} geçti.\n";
exit($failed === 0 ? 0 : 1);
