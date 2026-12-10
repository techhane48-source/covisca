<?php
declare(strict_types=1);

/*
 * covisca — API anahtarlarının güvenli saklanması (AES-256-GCM, PHP openssl).
 * Anahtar ilk çalıştırmada rastgele üretilir ve data/.enc-key dosyasına yazılır.
 * Bu dosya platform kimlik bilgilerini çözebilen tek anahtardır; YEDEKLENMELİ.
 * Kaynak koda gömülmez.
 */

function covisca_data_dir(): string {
    $override = getenv('COVISCA_DATA_DIR');
    if (is_string($override) && trim($override) !== '') {
        return rtrim($override, '/\\');
    }
    return dirname(__DIR__, 2) . '/data'; // server/php/lib -> server/data
}

/** Şifreleme anahtarını üret/getir (32 bayt). */
function covisca_enc_key(): string {
    $file = covisca_data_dir() . '/.enc-key';
    if (is_file($file)) {
        $raw = base64_decode(trim(file_get_contents($file)), true);
        if ($raw !== false && strlen($raw) === 32) {
            return $raw;
        }
    }
    $key = openssl_random_pseudo_bytes(32);
    if (!is_dir(covisca_data_dir())) {
        @mkdir(covisca_data_dir(), 0700, true);
    }
    file_put_contents($file, base64_encode($key), LOCK_EX);
    @chmod($file, 0600);
    return $key;
}

/** Düz metni şifreler; iv + auth tag + şifreli metin (base64) döner. */
function covisca_encrypt(string $plaintext): string {
    $key = covisca_enc_key();
    $iv = openssl_random_pseudo_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    return base64_encode($iv . $tag . $cipher);
}

/** Şifreli yükü çözer; hatalı yük/tag ise RuntimeException fırlatır. */
function covisca_decrypt(string $payload): string {
    $key = covisca_enc_key();
    $raw = base64_decode($payload, true);
    if ($raw === false || strlen($raw) < 12 + 16) {
        throw new RuntimeException('geçersiz şifreli veri');
    }
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $out = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($out === false) {
        throw new RuntimeException('şifre çözülemedi');
    }
    return $out;
}
