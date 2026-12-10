<?php
declare(strict_types=1);

/*
 * covisca — sunucu ortam değişkenleri.
 *
 * Amaç: SMTP şifresi gibi sırları kaynak kodda / veritabanında / Git'te tutmamak.
 * Konum: server/.env  (belge kökü server/php DIŞINDA, web'den erişilemez).
 * Öncelik: gerçek ortam değişkeni (getenv) → server/.env → varsayılan.
 *
 * Desteklenen biçim:  KEY=değer
 *   - # ile başlayan satırlar ve boş satırlar yok sayılır
 *   - değer tek/çift tırnak içindeyse tırnaklar kaldırılır
 *   - "export KEY=..." biçimi de kabul edilir
 */

/** server/.env yolu (belge kökünün bir üstü). */
function covisca_env_file(): string {
    return dirname(__DIR__, 2) . '/.env';
}

/** .env dosyasını bir kez okuyup ortam değişkenlerine yükler. */
function covisca_env_load(): void {
    static $loaded = false;
    if ($loaded) return;
    $loaded = true;

    $file = covisca_env_file();
    if (!is_file($file) || !is_readable($file)) return;

    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) return;

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        if (str_starts_with($line, 'export ')) $line = trim(substr($line, 7));
        $pos = strpos($line, '=');
        if ($pos === false) continue;

        $key = trim(substr($line, 0, $pos));
        if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) continue;

        $value = trim(substr($line, $pos + 1));
        $len = strlen($value);
        if ($len >= 2) {
            $first = $value[0];
            $last = $value[$len - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $value = substr($value, 1, $len - 2);
            }
        }

        // Gerçek ortam değişkeni varsa onu ezme (12-factor önceliği).
        if (getenv($key) !== false) continue;
        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
    }
}

/** Ortam değişkeni (env → .env → varsayılan). */
function covisca_env(string $key, string $default = ''): string {
    covisca_env_load();
    $v = getenv($key);
    if ($v === false || $v === '') {
        return $default;
    }
    return (string)$v;
}

/** Ortam değişkeni sayısal. */
function covisca_env_int(string $key, int $default): int {
    $v = covisca_env($key, '');
    return $v !== '' && is_numeric($v) ? (int)$v : $default;
}

/** Ortam bayrağı: 1/true/yes/on → true. */
function covisca_env_bool(string $key, bool $default = false): bool {
    $v = strtolower(covisca_env($key, ''));
    if ($v === '') return $default;
    return in_array($v, ['1', 'true', 'yes', 'on'], true);
}

/** Uygulamanın dış adresi (e-posta bağlantıları için), sonda / olmadan. */
function covisca_app_url(): string {
    $url = rtrim(covisca_env('APP_URL', ''), '/');
    if ($url !== '') return $url;

    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    // Host başlığı enjeksiyonuna karşı yalnız geçerli ana makine biçimi kabul edilir.
    if ($host === '' || !preg_match('/^[A-Za-z0-9.\-]+(:\d{2,5})?$/', $host)) {
        return 'https://covisca.com';
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    return ($https ? 'https' : 'http') . '://' . $host;
}

/** SMTP şifresi ortam değişkeninde mi tanımlı? (panelde uyarı için) */
function covisca_env_smtp_active(): bool {
    return covisca_env('SMTP_HOST', '') !== '';
}
