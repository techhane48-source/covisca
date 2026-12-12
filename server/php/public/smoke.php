<?php
declare(strict_types=1);
// Basit smoke test: yalnız DB kontrolleri. Web + CLI çalışır.
if (!isset($_GET['k']) || $_GET['k'] !== '2a90ae4452a07e994e983a84d23c83aa') { http_response_code(403); exit(json_encode(['ok' => false, 'error' => 'yetkisiz'])); }
header('Content-Type: application/json; charset=utf-8');
require dirname(__DIR__) . '/server/php/lib/crypto.php';
require dirname(__DIR__) . '/server/php/lib/db.php';
require_once dirname(__DIR__) . '/server/php/lib/env.php';
covisca_env_load();
require_once dirname(__DIR__) . '/server/php/lib/settings.php';
require_once dirname(__DIR__) . '/server/php/lib/experience.php';
$db = covisca_db();
$results = []; $failCount = 0;
function t(string $name, bool $pass, string $detail = ''): void {
    global $results, $failCount;
    $results[] = ['test' => $name, 'sonuç' => $pass ? 'PASS' : 'FAIL', 'detay' => $detail];
    if (!$pass) $failCount++;
}

// 1) Veri bütünlüğü: her kullanıcının ürünleri model kodu dolu mu?
$users = $db->query("SELECT id, email FROM users WHERE email_verified_at IS NOT NULL ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
foreach ($users as $u) {
    $uid = (int)$u['id'];
    $total = (int)$db->query("SELECT COUNT(*) FROM products WHERE user_id = {$uid}")->fetchColumn();
    if ($total === 0) continue;
    $withModel = (int)$db->query("SELECT COUNT(*) FROM products WHERE user_id = {$uid} AND model_code IS NOT NULL AND model_code != ''")->fetchColumn();
    $pct = $total > 0 ? round($withModel / $total * 100) : 100;
    t("Model kodu (user {$uid})", $pct >= 80, "%{$pct} dolu ({$withModel}/{$total})");
}

// 2) cost_missing: maliyetli ürünü olan müşterinin siparişlerinde cost_missing=1 olmamalı
foreach ($users as $u) {
    $uid = (int)$u['id'];
    $withCost = (int)$db->query("SELECT COUNT(*) FROM products WHERE user_id = {$uid} AND cost IS NOT NULL AND cost > 0")->fetchColumn();
    if ($withCost === 0) continue;
    $st = $db->prepare("SELECT COUNT(*) FROM orders WHERE user_id = ? AND cost_missing = 1");
    $st->execute([$uid]);
    $miss = (int)$st->fetchColumn();
    t("Cost_missing (user {$uid})", $miss === 0, $miss > 0 ? "{$miss} sipariş maliyet bekliyor" : 'temiz');
}

// 3) Entegrasyon sağlığı
$ints = $db->query("SELECT id, user_id, seller_id, status, last_sync_at FROM integrations WHERE status = 'ok'")->fetchAll(PDO::FETCH_ASSOC);
foreach ($ints as $i) {
    $lastSync = (string)($i['last_sync_at'] ?? '');
    $age = $lastSync !== '' ? time() - (strtotime($lastSync . ' UTC') ?: 0) : PHP_INT_MAX;
    t("Sync fresh (int {$i['id']})", $age < 7200, $lastSync !== '' ? round($age / 60) . ' dk önce' : 'hiç yok');
}

// 4) Abonelik: aktif aboneliği olan kullanıcının dönemi geçmemiş olmalı
$subs = $db->query("SELECT s.id, s.user_id, s.status, s.current_period_end FROM subscriptions s WHERE s.status = 'active'")->fetchAll(PDO::FETCH_ASSOC);
foreach ($subs as $s) {
    $end = strtotime((string)$s['current_period_end'] . ' UTC');
    t("Abonelik (user {$s['user_id']})", $end > time(), 'bitiş: ' . $s['current_period_end']);
}

// 5) Bekleyen checkout (24s+ pending = callback kaçmış)
$stuck = (int)$db->query("SELECT COUNT(*) FROM payment_checkouts WHERE status = 'pending' AND created_at < datetime('now', '-24 hours')")->fetchColumn();
t("Stuck checkout", $stuck === 0, $stuck > 0 ? "{$stuck} adet" : 'temiz');

// 6) Arşivli entegrasyon çakışması
$conflict = (int)$db->query("SELECT COUNT(*) FROM integrations i1 WHERE i1.status = 'archived' AND EXISTS (SELECT 1 FROM integrations i2 WHERE i2.user_id = i1.user_id AND i2.marketplace = i1.marketplace AND i2.status = 'ok' AND i2.id != i1.id)")->fetchColumn();
t("Arşivli-ok çakışması", $conflict === 0, $conflict > 0 ? "{$conflict} kullanıcıda" : 'temiz');

// 7) Ödeme-abonelik tutarlılık
$incon = (int)$db->query("SELECT COUNT(*) FROM payments p WHERE p.status = 'paid' AND p.provider = 'iyzico' AND NOT EXISTS (SELECT 1 FROM subscriptions s WHERE s.id = p.subscription_id AND s.status = 'active')")->fetchColumn();
t("Ödeme-abonelik tutarlı", $incon === 0, $incon > 0 ? "{$incon} ödeme" : 'tutarlı');

// 8) Fatal hata (24 saat)
$fatal = (int)$db->query("SELECT COUNT(*) FROM error_events WHERE level IN ('fatal','exception') AND last_seen >= datetime('now', '-24 hours')")->fetchColumn();
t("Fatal hata (24s)", $fatal === 0, $fatal > 0 ? "{$fatal} adet" : 'temiz');

$pass = count($results) - $failCount;
echo json_encode(['toplam' => count($results), 'pass' => $pass, 'fail' => $failCount,
    'durum' => $failCount === 0 ? 'TÜM TESTLER GEÇTİ ✅' : 'BAŞARISIZ ❌', 'tests' => $results], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
