<?php
declare(strict_types=1);

/**
 * covisca — otomatik duman testi (her deploy sonrası koştur).
 *
 * Kullanım: php smoke.php  → tüm kritik yolları test eder, tablo döndürür.
 * Canlı:    https://covisca.com/smoke.php?k=CRON_KEY (hPanel cron'da da çalışır)
 *
 * Çıkış kriteri: TÜM testler pass olmalı. Herhangi biri fail → deploy geri alınmalı.
 */

if (PHP_SAPI === 'cli' && isset($argv[1]) && $argv[1] === 'help') {
    echo "Kullanım: php smoke.php\n";
    exit(0);
}

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/env.php';
covisca_env_load();
require_once __DIR__ . '/lib/settings.php';
require_once __DIR__ . '/lib/experience.php';
require_once __DIR__ . '/lib/subscription.php';
require_once __DIR__ . '/lib/payment.php';
require_once __DIR__ . '/lib/payment_iyzico.php';
require_once __DIR__ . '/lib/billing.php';
require_once __DIR__ . '/lib/trendyol.php';
require_once __DIR__ . '/lib/map.php';
require_once __DIR__ . '/lib/sync_run.php';
require_once __DIR__ . '/lib/integration.php';
require_once __DIR__ . '/lib/recalc.php';
require_once __DIR__ . '/lib/monitor.php';
require_once __DIR__ . '/lib/recalc.php';
require_once __DIR__ . '/lib/mail_events.php';

$db = covisca_db();
$results = [];
$failCount = 0;

function t(string $name, bool $pass, string $detail = ''): void {
    global $results, $failCount;
    $results[] = ['test' => $name, 'sonuç' => $pass ? 'PASS' : 'FAIL', 'detay' => $detail];
    if (!$pass) $failCount++;
}

/* ── 1) KRİTİK ROTALAR (HTTP 200) ── */
$publicRoutes = ['/', '/hakkimizda', '/iletisim', '/fiyat', '/yardim',
    '/hukuki/privacy', '/hukuki/kvkk', '/hukuki/cookie', '/hukuki/terms',
    '/hukuki/subscription', '/hukuki/distance_sales', '/hukuki/digital_delivery', '/hukuki/refund',
    '/giris', '/giris?kayit=1', '/sifremi-unuttum'];
foreach ((PHP_SAPI === 'cli' ? $publicRoutes : []) as $route) {
    $ch = curl_init((function_exists('covisca_app_url') ? covisca_app_url() : 'https://covisca.com') . $route);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    t("Rota: {$route}", in_array($code, [200, 302], true), "HTTP {$code}");
}

/* ── 2) PANEL ROTALARI (admin session ile test edilemez; kod varlık kontrolü) ── */
$panelPages = ['ads_live.php', 'buybox.php', 'campaigns.php', 'checkout.php', 'dashboard.php',
    'discounts.php', 'flash.php', 'integration.php', 'login.php', 'onboarding.php', 'orders.php',
    'plus.php', 'pricing_margin.php', 'products.php', 'promo_tariff.php', 'reports.php',
    'settings.php', 'star.php', 'subscription.php', 'support.php'];
foreach ($panelPages as $pg) {
    $f = __DIR__ . '/app/pages/' . $pg;
    t("Panel sayfa: {$pg}", is_file($f), is_file($f) ? '' : 'dosya yok');
}

/* ── 3) VERİ BÜTÜNLÜĞÜ ── */
// model_code dolu mu? (Trendyol senkronda map edilir)
$users = $db->query("SELECT id, email FROM users WHERE email_verified_at IS NOT NULL ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
foreach ($users as $u) {
    $uid = (int)$u['id'];
    $total = (int)$db->query("SELECT COUNT(*) FROM products WHERE user_id = {$uid}")->fetchColumn();
    if ($total === 0) continue; // ürünü yoksa test etme
    $withModel = (int)$db->query("SELECT COUNT(*) FROM products WHERE user_id = {$uid} AND model_code IS NOT NULL AND model_code != ''")->fetchColumn();
    $pct = $total > 0 ? round($withModel / $total * 100) : 100;
    t("Model kodu (user {$uid})", $pct >= 80, "%{$pct} dolu ({$withModel}/{$total})");
}

// cost_missing: maliyetli ürünü olan müşterinin siparişlerinde cost_missing=1 olmamalı
foreach ($users as $u) {
    $uid = (int)$u['id'];
    $withCost = (int)$db->query("SELECT COUNT(*) FROM products WHERE user_id = {$uid} AND cost IS NOT NULL AND cost > 0")->fetchColumn();
    if ($withCost === 0) continue; // maliyet girmemişse test etme
    $st = $db->prepare("SELECT COUNT(*) FROM orders WHERE user_id = ? AND cost_missing = 1");
    $st->execute([$uid]);
    $miss = (int)$st->fetchColumn();
    t("Cost_missing (user {$uid})", $miss === 0, $miss > 0 ? "{$miss} sipariş maliyet bekliyor" : 'temiz');
}

/* ── 4) ENTEGRASYON SAĞLIĞI ── */
$ints = $db->query("SELECT id, user_id, seller_id, status, last_sync_at FROM integrations WHERE status = 'ok'")->fetchAll(PDO::FETCH_ASSOC);
foreach ($ints as $i) {
    $iid = (int)$i['id'];
    $lastSync = (string)($i['last_sync_at'] ?? '');
    $age = $lastSync !== '' ? time() - verify_ts($lastSync) : PHP_INT_MAX;
    t("Sync fresh (int {$iid}, seller {$i['seller_id']})", $age < 7200, $lastSync !== '' ? round($age / 60) . ' dk önce' : 'hiç senkron yok');
    $st = $db->prepare("SELECT COUNT(*) FROM orders WHERE integration_id = ? AND cost_missing = 1");
    $st->execute([$iid]);
    $miss = (int)$st->fetchColumn();
    t("Cost_missing (int {$iid})", $miss === 0, $miss > 0 ? "{$miss} sipariş" : 'temiz');
}

/* ── 5) ABONELİK + ÖDEME ── */
$activeSubs = $db->query("SELECT s.id, s.user_id, s.integration_id, s.status, s.current_period_end FROM subscriptions s WHERE s.status = 'active'")->fetchAll(PDO::FETCH_ASSOC);
foreach ($activeSubs as $s) {
    $endTs = verify_ts((string)$s['current_period_end']);
    t("Abonelik aktif (user {$s['user_id']})", $endTs > time(), 'bitiş: ' . $s['current_period_end']);
}

// bekleyen checkout (24 saatten eski pending = callback kaçmış)
$stuck = (int)$db->query("SELECT COUNT(*) FROM payment_checkouts WHERE status = 'pending' AND created_at < datetime('now', '-24 hours')")->fetchColumn();
t("Bekleyen checkout (24s+)", $stuck === 0, $stuck > 0 ? "{$stuck} stuck checkout" : 'temiz');

/* ── 6) ENTEGRASYON_SEÇİMİ: archived entegrasyon kullanılmasın ── */
$archivedActive = $db->query(
    "SELECT COUNT(*) FROM integrations i1 WHERE i1.status = 'archived'
     AND EXISTS (SELECT 1 FROM integrations i2 WHERE i2.user_id = i1.user_id AND i2.marketplace = i1.marketplace AND i2.status = 'ok' AND i2.id != i1.id)"
)->fetchColumn();
t("Arşivli entegrasyon çakışması", $archivedActive === 0, $archivedActive > 0 ? "{$archivedActive} kullanıcıda archived + ok çakışıyor" : 'temiz');

/* ── 7) FİNANS: iyzico ödeme + sistem aboneliği tutarlı mı? ── */
$paidNoSub = $db->query(
    "SELECT COUNT(*) FROM payments p WHERE p.status = 'paid' AND p.provider = 'iyzico'
     AND NOT EXISTS (SELECT 1 FROM subscriptions s WHERE s.id = p.subscription_id AND s.status = 'active')"
)->fetchColumn();
t("Ödeme-abonelik tutarlılığı", $paidNoSub === 0, $paidNoSub > 0 ? "{$paidNoSub} ödemenin aboneliği aktif değil" : 'tutarlı');

/* ── 8) HATA İZLEME: son 24 saatte fatal var mı? ── */
$fatal24 = (int)$db->query("SELECT COUNT(*) FROM error_events WHERE level IN ('fatal','exception') AND last_seen >= datetime('now', '-24 hours')")->fetchColumn();
t("Fatal hata (24 saat)", $fatal24 === 0, $fatal24 > 0 ? "{$fatal24} fatal" : 'temiz');

/* ── ÇIKTI ── */
$pass = count($results) - $failCount;
echo json_encode([
    'toplam' => count($results),
    'pass' => $pass,
    'fail' => $failCount,
    'durum' => $failCount === 0 ? 'TÜM TESTLER GEÇTİ ✅' : 'BAŞARISIZ — yukarıdaki FAIL satırlarını incele ❌',
    'tests' => $results,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
exit($failCount === 0 ? 0 : 1);
