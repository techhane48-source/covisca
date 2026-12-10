# covisca — Altyapı / Dayanıklılık Denetimi (Aşama 4)

**Tarih:** 10 Aralık 2026
**Kapsam:** Trendyol API hız sınırı/backoff, senkron kilidi, dead-letter kuyruğu, API metrikleri, /healthz, kurucu bildirimleri, yedekleme (şifreli + uzak arşiv + tatbikat), rollback
**Yöntem:** izole DB birim testi (`tests/resilience.test.php`, 49 kontrol) + izole geçici dizinde CLI tatbikatları + gerçek HTTP smoke (`/healthz`)
**Sınır:** Gerçek Trendyol API'sine istek ATILMADI (ağ işlemleri enjekte edilmiş `$get` ile sınandı); gerçek Hostinger üretim ortamı doğrulanmadı.

---

## 1. Teslim edilenler ve kanıt

| # | Özellik | Durum | Kanıt |
|---|---|---|---|
| 1 | Global hız sınırı (pencere sayaç, DB paylaşımlı) | ✅ başarılı | `rate_counters` tablosu; `trendyol_rate_gate()`; test: dolan pencere → `ok=false` + `retry_after>0` |
| 2 | Mağaza bazlı hız sınırı (adalet: bir mağaza diğerlerini tüketemez) | ✅ başarılı | `store:<id>` kapsamı bağımsız (test: store:1 dolu iken store:2 açık); `rate_limit_store_per_min` ayarlanabilir |
| 3 | Retry-After'a saygı | ✅ başarılı | `trendyol_get` header callback ile `Retry-After` yakalar; backoff ona saygı duyar (test: 12 sn → ≥12 sn) |
| 4 | Exponential backoff + jitter | ✅ başarılı | `backoff_delay_ms()`: 500→1000→2000 ms, tavan 8 sn, jitter 0–250 ms; test: 3 eşleme + tavan |
| 5 | Hız kapılı canlı fetch | ✅ başarılı | `trendyol_get_throttled()`: kapı + metrik + 4 deneme (5xx/ağ); test enjekte edilmiş `$get` |
| 6 | Aynı mağazanın eşzamanlı senkronizasyonu engeli | ✅ başarılı | `sync_locks` (DB kilidi, cron+web ortak); `sync_trendyol_locked()`; test: 2. kilit red, bırakma→alım, süresi geçmiş kilit devralma |
| 7 | Global cron çakışması engeli | ✅ başarılı (önceden vardı) | `sync.php` flock + `COVISCA_FULL_SYNC_PER_RUN=5` bütçesi (100+ mağazada yükü dağıtır) |
| 8 | Dead-letter kuyruğu | ✅ başarılı | `job_queue`: dedupe, exponential backoff ile yeniden deneme, maks. 5 deneme → `dead`; test: failed→retry→done ve dead oluşumu |
| 9 | Başarısız senkron otomatik kuyruğa girer | ✅ başarılı | `sync_trendyol_locked()` başarısızlıkta `job_enqueue('sync', …, 'integration:<id>')`; işleyen: `php ops.php queue N` |
| 10 | API metrikleri | ✅ başarılı | `api_metrics` (http kodu, deneme, gecikme); `ops.php metrics [dk]` + admin panel kartı |
| 11 | Senkron/429/metrik görünümü admin panelde | ✅ başarılı | `/admin/sistem` "API / Senkron sağlığı" kartı (son 60 dk çağrı, 429/5xx, gecikme, kuyruk, kilitler, cron nabızları) — `system.view` RBAC |
| 12 | `/healthz` endpoint | ✅ başarılı | HTTP 200 JSON; db/migrations/cron/queue/provider/smtp/locks; sırlar, yol, sürüm bilgisi YOK; `Cache-Control: no-store` |
| 13 | Sistem sorunu → kurucu bildirimi | ✅ başarılı | `ops_notify_if_issues()` → aktif yöneticilere `ops.health` (dedupe 300 sn); test: dead job + stale lock → ok=false + bildirim |
| 14 | SQLite WAL uyumlu otomatik yedek | ✅ başarılı (önceden vardı) | `backup.php` VACUUM INTO (tutarlı kopya) + retention |
| 15 | Şifreli yedek | ✅ başarılı | `backup.php encrypt/decrypt` AES-256-GCM (`COVISCA_BACKUP_KEY`); test: şifreli dosya düz metin içermiyor + çöz-döngü tam |
| 16 | Sunucudan bağımsız arşiv tasarımı | 🔶 kısmi | `backup.php encrypt` çıktısı (`*.enc`) cron ile rclone/rsync/S3'e itilmeli — **uzak hedef anahtarları/hostinger cron'u üretimde kurulmalı (harici bağımlılık)** |
| 17 | Gerçek geri yükleme tatbikatı (izole) | ✅ başarılı | test: yedek → DB dosyası silinip yedekten kurtarma → marker geri geldi; CLI `restore-drill`: integrity ok + RPO/RTO ölçümü |
| 18 | RPO/RTO ölçümü | ✅ başarılı | RPO = son yedek yaşı; RTO = kurtarma süresi; örnekte RTO 0.01 s (boş DB); cron_heartbeat `restore-drill` |
| 19 | Rollback senaryosu | ✅ başarılı | test: "deployment bozması" (marker silinme + ad bozulma) → yedekten dönüş → her iki durum da doğrulandı, RTO < 5 sn |
| 20 | Hostinger kapasite garantisi | ⚠️ yapılmadı | **Gerçek CPU/RAM/disk/cron sınırları doğrulanmadan kapasite garantisi verilmez** — üretim ölçümü gerekir (harici bağımlılık) |

**Test sonucu:** `php server/php/tests/resilience.test.php` → ✔ **49 kontrol**.
**Tam suite:** 34 dosya / 1.547 kontrol / 0 hata.

---

## 2. Koruyucu hız sınırı değerleri (canlıda ölçülmeli)

| Ayar | Varsayılan | Not |
|---|---|---|
| `rate_limit_global_per_min` | 120 | Tüm Trendyol çağrılarının dakikalık toplam sınırı |
| `rate_limit_store_per_min` | 60 | Mağaza başına dakikalık sınır (adalet) |

> Trendyol'un resmi dakikalık kotası belgelenmediği için bu değerler **koruyucu varsayılandır**; canlı trafikte
> 429 görülürse düşürülür, hiç görülmezse yükseltilebilir (`system_settings` üzerinden; kod değişikliği gerekmez).
> **Gerçek sağlayıcı limit ölçümü: harici bağımlılık (canlı API).**

---

## 3. Operasyon komutları (Hostinger cron önerisi)

```cron
# Saatlik senkron (mevcut)
0 * * * * php /home/.../server/php/sync.php auto
# Yedek + retention (mevcut)
30 4 * * * php /home/.../server/php/backup.php 14
# Şifreli kopyayı uzak hedefe it (yeni; hedef kurulunca)
40 4 * * * php /home/.../server/php/backup.php encrypt && rclone copy /home/.../data/backups remote:covisca-backups
# Kuyruk işleme (yeniden deneme) — 10 dakikada bir
*/10 * * * * php /home/.../server/php/ops.php queue 5
# Sağlık bildirimi (sorun varsa kurucuya e-posta)
0 6 * * * php /home/.../server/php/ops.php notify
# Aylık restore tatbikatı
0 5 1 * * php /home/.../server/php/backup.php restore-drill
```

`ops.php` ve `backup.php` yalnızca CLI'dır; web'den 403 döner.

---

## 4. Sınırlar / test edilmedi / harici bağımlılık

| Madde | Durum |
|---|---|
| Gerçek Trendyol 429/Retry-After davranışı (canlı API) | ⏳ harici bağımlılık (sentez ile sınandı) |
| Uzak yedek hedefinin (S3/rclone/NFS) kurulumu ve ilk itiş | ⏳ harici bağımlılık |
| Hostinger cron/CLI üretim doğrulaması | ⏳ harici bağımlılık |
| Hostinger paket limitleri ölçümü (CPU/RAM/disk) | ⏳ harici bağımlılık — **kapasite garantisi verilmez** |
| Gerçek SMTP teslimi (ops bildirimleri) | ⏳ harici bağımlılık |
| 100+ mağazada gerçek yük dağılımı ölçümü | ⏳ Aşama 6 yük testi |

Ayrıntılı felaket kurtarma planı: `DISASTER_RECOVERY.md`.
