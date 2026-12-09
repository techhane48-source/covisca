<?php
declare(strict_types=1);

/*
 * covisca — görünüm yardımcıları (kaçış, para/tarih biçimi, durum etiketi, CSRF).
 * Sunucu tarafı render; JS yalnızca küçük etkileşimler için.
 */

require_once __DIR__ . '/engine.php';
require_once __DIR__ . '/session.php';

/** HTML kaçışı. */
function view_e(mixed $s): string {
    return htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8');
}

/** Türkçe para biçimi: "1.234,56 ₺". */
function view_money(?float $v, bool $symbol = true): string {
    if ($v === null) return '—';
    return calc_format((float)$v) . ($symbol ? ' ₺' : '');
}

/** Yüzde biçimi: "%17,12". */
function view_pct(?float $v): string {
    if ($v === null) return '—';
    return '%' . calc_format((float)$v);
}

/** Tarih: "8 Ara 2026" ya da saatli "8 Ara 2026 · 02:46". */
function view_date(?string $dt, bool $withTime = false): string {
    if ($dt === null || $dt === '') return '—';
    $ts = strtotime($dt);
    if ($ts === false) return view_e($dt);
    $months = [1 => 'Oca', 'Şub', 'Mar', 'Nis', 'May', 'Haz', 'Tem', 'Ağu', 'Eyl', 'Eki', 'Kas', 'Ara'];
    $out = date('j', $ts) . ' ' . $months[(int)date('n', $ts)] . ' ' . date('Y', $ts);
    if ($withTime) $out .= ' · ' . date('H:i', $ts);
    return $out;
}

/** Tarih aralığı: bitiş (dışlayıcı) bir önceki güne çevrilerek "10 Kas 2026 – 7 Ara 2026". */
function view_date_range(?string $from, ?string $to, string $sep = ' – '): string {
    $toLabel = '—';
    if ($to !== null && $to !== '') {
        $ts = strtotime($to);
        if ($ts !== false) $toLabel = view_date(date('Y-m-d H:i:s', $ts - 1));
    }
    return view_date($from) . $sep . $toLabel;
}

/** Sipariş durumu → [etiket, ton]. */
function view_status(?string $status): array {
    $s = strtolower(trim((string)$status));
    $map = [
        'created'        => ['Oluşturuldu', 'info'],
        'unpacked'       => ['Paketlenmedi', 'warn'],
        'picking'        => ['Toplanıyor', 'info'],
        'invoiced'       => ['Faturalandı', 'info'],
        'shipped'        => ['Sevk edildi', 'ok'],
        'delivered'      => ['Teslim edildi', 'ok'],
        'undelivered'    => ['Teslim edilemedi', 'warn'],
        'cancelled'      => ['İptal', 'bad'],
        'returned'       => ['İade', 'bad'],
        'unsupplied'     => ['Karşılanamadı', 'bad'],
        'unpacked '      => ['Paketlenmedi', 'warn'],
    ];
    return $map[$s] ?? [($status ?? '—'), 'muted'];
}

/** Menüde aktif bağlantı. */
function view_active(string $href, string $route): bool {
    return $href === $route;
}

/* ---- CSRF ---- */

function csrf_token(): string {
    covisca_session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_valid(?string $token): bool {
    covisca_session_start();
    return is_string($token) && $token !== '' && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}

function csrf_field(): string {
    return '<input type="hidden" name="_csrf" value="' . view_e(csrf_token()) . '">';
}

/** Mevcut sorgu dizesini koruyarak bağlantı üretir. */
function view_url(string $path, array $query = []): string {
    $query = array_filter($query, static fn($v) => $v !== null && $v !== '');
    return $path . ($query ? '?' . http_build_query($query) : '');
}

/* ---- flash mesaj (POST → redirect → göster) ---- */

function flash_set(string $tone, string $message): void {
    covisca_session_start();
    $_SESSION['flash'] = ['tone' => $tone, 'message' => $message];
}

/** @return array{tone:string, message:string}|null */
function flash_get(): ?array {
    covisca_session_start();
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($f) ? $f : null;
}

function flash_render(): void {
    $f = flash_get();
    if ($f === null) return;
    echo '<div class="alert ' . view_e($f['tone']) . '">' . view_e($f['message']) . '</div>';
}
