<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — senkron (CLI).
 *
 * Hostinger cron (SAATTE BİR):
 *   0 * * * * php /home/KULLANICI/.../server/php/sync.php auto
 *
 * Modlar:
 *   auto  → son TAM senkron 20 saatten eskiyse TAM, değilse HIZLI (artımlı).
 *   fast  → yalnız son 7 günün siparişleri + durum/komisyon güncellemeleri (ürün/fatura yok).
 *   full  → onaylı ürün kataloğu + 98 gün sipariş + kargo faturası mutabakatı.
 *
 * Neden hibrit? 15 bin ürün + 98 gün + faturaları her saat çekmek gereksiz yük ve
 * Trendyol 429 riski. Saatte bir hafif artımlı çekim; günde bir kez tam senkron yeter.
 * Trendyol, komisyon oranını bazı siparişlerde birkaç saat gecikmeyle bildirir;
 * hızlı mod bu siparişleri tekrar çekip oran geldiğinde otomatik düzeltir.
 */

require __DIR__ . '/lib/crypto.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/integration.php';
require __DIR__ . '/lib/engine.php';
require __DIR__ . '/lib/order.php';
require __DIR__ . '/lib/trendyol.php';
require __DIR__ . '/lib/hb.php';
require __DIR__ . '/lib/sync.php';
require __DIR__ . '/lib/map.php';
require __DIR__ . '/lib/sync_run.php';
require __DIR__ . '/lib/mail.php';
require __DIR__ . '/lib/verify.php';
require __DIR__ . '/lib/mail_events.php';
require __DIR__ . '/lib/subscription.php';

$mode = $argv[1] ?? 'auto';
if (!in_array($mode, ['auto', 'fast', 'full'], true)) {
    fwrite(STDERR, "Kullanım: php sync.php [auto|fast|full]\n");
    exit(2);
}

// 15 bin ürünlü mağazada tam senkron 128 MB'ı aşabilir (CLI). Hostinger'da izin varsa yükselt.
@ini_set('memory_limit', '1024M');

$db = covisca_db();
covisca_migrate($db);

// Aynı anda iki senkron çalışmasın (üst üste binen cron → SQLite yazma çakışması + çift API).
$lockPath = covisca_data_dir() . '/sync.lock';
$lock = @fopen($lockPath, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo json_encode(['ok' => 0, 'error' => 'başka bir senkron zaten çalışıyor'], JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}
register_shutdown_function(static function () use ($lock): void {
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
});

// Bir cron çalışmasında en fazla kaç mağaza TAM senkron yapılır (100+ mağazada yükü saatlere yayar).
const COVISCA_FULL_SYNC_PER_RUN = 5;

// Önce en uzun süredir tam senkron görmeyenler (NULL'lar en önde).
$integrations = $db->query(
    "SELECT id, user_id, last_full_sync_at FROM integrations WHERE marketplace = 'trendyol'
     ORDER BY (last_full_sync_at IS NOT NULL), last_full_sync_at ASC"
)->fetchAll(PDO::FETCH_ASSOC);

$summary = ['ok' => 0, 'error' => 0, 'products' => 0, 'orders' => 0, 'full' => 0, 'fast' => 0];
$fullDone = 0;

foreach ($integrations as $it) {
    $userId = (int)$it['user_id'];
    $creds = integration_credentials($db, $userId, 'trendyol');
    if ($creds === null) continue;

    $isFull = ($mode === 'full');
    if ($mode === 'auto') {
        // Son tam senkron 20 saatten eskiyse (ya da hiç yoksa) tam çalıştır; ama saatlik bütçeyi aşma.
        $lastFull = (string)($it['last_full_sync_at'] ?? '');
        $stale = $lastFull === '' || (strtotime($lastFull) < time() - 20 * 3600);
        $isFull = $stale && $fullDone < COVISCA_FULL_SYNC_PER_RUN;
    }

    $opts = $isFull
        ? ['products' => true, 'windows' => COVISCA_ORDER_WINDOWS, 'invoices' => true]
        : ['products' => false, 'windows' => 1, 'invoices' => false];

    $r = sync_trendyol_locked($db, $userId, $creds, (int)$it['id'], null, $opts);
    $summary[$r['ok'] ? 'ok' : 'error']++;
    if (empty($r['ok'])) {
        // 11 — Trendyol bağlantı uyarısı (24 saatte en fazla 1, kuyruğa girer).
        mail_event_sync_error($db, $userId, (int)$it['id'], (string)($r['error'] ?? 'Bilinmeyen hata'));
    }
    $summary['products'] += $r['products'];
    $summary['orders'] += $r['orders'];
    $summary[$isFull ? 'full' : 'fast']++;
    if ($isFull) $fullDone++;
}

// Abonelik sürelerini sunucu tarafında tazele (deneme/period bitişi, grace).
$subStats = sub_sync_all($db);
$summary['subs_checked'] = (int)$subStats['checked'];
$summary['subs_changed'] = (int)$subStats['changed'];

cron_heartbeat($db, 'sync', (int)$summary['error'] > 0 ? 'error' : 'ok', $summary);

echo json_encode($summary, JSON_UNESCAPED_UNICODE), "\n";
