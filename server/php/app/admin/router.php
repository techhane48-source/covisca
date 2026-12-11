<?php
declare(strict_types=1);

/*
 * covisca — Super Admin rotaları.
 */

require_once __DIR__ . '/../../lib/admin.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/pages_core.php';
require_once __DIR__ . '/pages_ops.php';
require_once __DIR__ . '/pages_errors.php';

function admin_route(PDO $db, string $route, string $method): void {
    /* Giriş */
    if ($route === '/admin/giris') {
        if ($method === 'GET' && admin_current($db) !== null) { header('Location: /admin'); exit; }

        if ($method === 'POST') {
            if (!admin_csrf_valid($_POST['_csrf'] ?? null)) {
                admin_login_page($db, 'Oturum doğrulaması başarısız. Sayfayı yenileyin.');
                return;
            }
            $action = (string)($_POST['action'] ?? '');
            if ($action === '2fa') {
                $r = admin_login_2fa($db, (string)($_POST['code'] ?? ''));
                if (empty($r['ok'])) { admin_2fa_page($db, (string)($r['error'] ?? 'Doğrulanamadı.')); return; }
                header('Location: /admin');
                exit;
            }
            $r = admin_login($db, (string)($_POST['email'] ?? ''), (string)($_POST['password'] ?? ''), verify_client_ip());
            if (empty($r['ok'])) { admin_login_page($db, (string)($r['error'] ?? 'Giriş başarısız.')); return; }
            if (!empty($r['need_setup'])) { header('Location: /admin/guvenlik?setup=1'); exit; }
            if (!empty($r['need_2fa'])) { admin_2fa_page($db); return; }
            header('Location: /admin');
            exit;
        }

        admin_session_start();
        if ((int)($_SESSION['admin_pending_id'] ?? 0) > 0) { admin_2fa_page($db); return; }
        admin_login_page($db);
        return;
    }

    if ($route === '/admin/cikis') {
        admin_logout();
        header('Location: /admin/giris');
        exit;
    }

    if ($route === '/admin/guvenlik') {
        admin_security_page($db);
        return;
    }

    /* Dashboard */
    if ($route === '/admin') { admin_dashboard_page($db); return; }

    $map = [
        '/admin/musteriler' => ['admin_customers_page', 'customers.view'],
        '/admin/musteri' => ['admin_customer_detail_page', 'customers.view'],
        '/admin/paketler' => ['admin_plans_page', 'plans.view'],
        '/admin/kampanyalar' => ['admin_coupons_page', 'coupons.view'],
        '/admin/finans' => ['admin_finance_page', 'finance.view'],
        '/admin/eposta' => ['admin_email_page', 'email.view'],
        '/admin/entegrasyon' => ['admin_integrations_page', 'integrations.view'],
        '/admin/sistem' => ['admin_system_page', 'system.view'],
        '/admin/hatalar' => ['admin_errors_page', 'system.view'],
        '/admin/kurucu' => ['admin_founder_page', 'system.view'],
        '/admin/crm' => ['admin_crm_page', 'crm.view'],
        '/admin/destek' => ['admin_support_page', 'support.view'],
        '/admin/personel' => ['admin_staff_page', 'staff.manage'],
        '/admin/site' => ['admin_site_page', 'site.manage'],
    ];

    if (isset($map[$route])) {
        [$fn, $perm] = $map[$route];
        admin_require($db, $perm);
        $fn($db);
        return;
    }

    http_response_code(404);
    $admin = admin_require($db, 'dashboard.view');
    admin_layout_start($db, $admin, 'Bulunamadı');
    echo '<div class="card"><h2>Sayfa bulunamadı</h2><p class="muted">' . admin_e($route) . '</p><a class="btn" href="/admin">Dashboard</a></div>';
    admin_layout_end();
}
