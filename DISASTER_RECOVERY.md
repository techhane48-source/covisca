# covisca — Felaket Kurtarma Planı (Aşama 4)

**Tarih:** 10 Aralık 2026
**Durum:** Plan + araçlar hazır; üretim tatbikatı Hostinger'e deploy sonrası yapılacaktır (harici bağımlılık).

---

## 1. Veri envanteri ve kayıp sınıfı

| Veri | Nerede | Kayıp sınıfı | Koruma |
|---|---|---|---|
| Uygulama veritabanı (sipariş, kâr, abonelik, ödeme kayıtları, kullanıcı) | `data/app.sqlite` (WAL) | **Kritik** | VACUUM INTO yedek (günlük) + WAL |
| Entegrasyon anahtarları (Trendyol) | `integrations` (AES-256-GCM şifreli) | Kritik | Yedek içinde şifreli; `data/.enc-key` ayrıca yedeklenmeli |
| .env sırları | `server/.env` | Kritik | Git dışı; el ile güvenli kopya |
| Yedek dosyaları | `data/backups/` | Kritik (tek sunucu!) | Şifreli kopya uzak hedefe itilir (kurulum: harici bağımlılık) |
| Audit dış logu | `data/audit/admin-audit.log` | Önemli | HMAC imzalı snapshot (`php audit.php snapshot`) + offsite kopya |
| Kod | git `origin/master` | Orta | GitHub uzak depo |

---

## 2. RPO / RTO hedefleri ve ölçüm

| Hedef | Değer | Ölçüm yöntemi | Ölçülen |
|---|---|---|---|
| **RPO** (kayıp penceresi) | ≤ 24 saat (günlük yedek) | `php backup.php restore-drill` → `rpo_seconds` | 0 sn (yedek alındıktan hemen sonra, boş DB) |
| **RTO** (kurtarma süresi) | < 30 dakika | `restore-drill` RTO + tarafı süreler (değiştirme, cron yeniden başlatma) | 0.01 sn (izole tatbikat, boş DB); gerçek DB ile üretimde yeniden ölçülecek |

Not: RPO, yedek sıklığına eşittir. Sık kritik güncellemeler için cron günde 2–4 kez çalıştırılabilir
(disk alanı sınırları Hostinger'da doğrulanmalı).

---

## 3. Yedekleme akışı

1. **Günlük yedek:** `php backup.php 14` → `data/backups/app-YYYYMMDD-HHMMSS.sqlite` (VACUUM INTO: WAL dahil tutarlı) + heartbeat.
2. **Şifreleme:** `php backup.php encrypt` → aynı isimli `.enc` (AES-256-GCM; anahtar `COVISCA_BACKUP_KEY`, **sunucuda tutulmaz**, parola yöneticisinde + kâğıt kopya).
3. **Uzak kopya:** `rclone copy data/backups remote:covisca-backups` (cron; hedef: S3/R2/NFS — kurulum üretimde yapılacaktır).
4. **Tatbikat (aylık):** `php backup.php restore-drill` → integrity_check + RPO/RTO + heartbeat (`restore-drill`).
5. **Audit arşivi:** `php audit.php snapshot <dir>` → HMAC imzalı JSON; aynı uzak hedefe itilir.

---

## 4. Geri yükleme prosedürü (ellesen)

```bash
# 1) Önce MEVCUT bozuk durumu koru (adli analiz için)
mv data/app.sqlite data/app.broken-$(date +%s).sqlite
mv data/app.sqlite-wal data/app.broken-*-wal 2>/dev/null || true

# 2) Uzak/kaynak yedeği çöz
php backup.php decrypt backups/app-YYYYMMDD-HHMMSS.sqlite.enc data/app.sqlite
#   (uzak hedeften: rclone copy remote:covisca-backups/app-...sqlite.enc backups/)

# 3) Bütünlük doğrula
php backup.php verify data/app.sqlite   # integrity: "ok" beklenir

# 4) İzinler + WAL
chmod 600 data/app.sqlite
# İlk web isteği WAL'i yeniden kurar; doğrulama:
php -r "require 'server/php/lib/crypto.php'; require 'server/php/lib/db.php'; \$d=covisca_db(); echo \$d->query('PRAGMA integrity_check')->fetchColumn();"

# 5) Servisi doğrula: /healthz 200 ve cron nabızları taze; admin panelde metrikler.
# 6) Sorunlu dönemin işlemleri iyzico/webhook ekstresiyle mutabakat: /admin/finans → mutabakat + billing_retry_unmatched
```

**Yedek sonrası boşluk (RPO penceresi):** yedekten bugüne kadar gelen webhook olayları iyzico
taraflı yeniden gönderimle kurtarılır (iyzico webhook tekrar servisi) — bütünlük `payment_events`
UNIQUE + `billing_retry_unmatched` ile korunur. Bu adım gerçek sağlayıcı kanıtını Aşama 2'den miras alır.

---

## 5. Rollback prosedürü (hatalı deployment)

```bash
# 1) Hatalı sürümün çıktısını/etkisini durdur: bakım modu (admin /sistem → maintenance)
# 2) Kodu eski sürüme al:
git -C /home/.../covisca checkout <son-iyi-commit>   # mevcut: b016c03/4443f45 sonrası push edilen head
# 3) DB değişikliği yapan migration geri dönüyorsa: pre-deploy yedeği ile kurtar (Bölüm 4)
# 4) /healthz + /panel + /admin smoke
# 5) deploy_history kaydı: hatalı sürüm + geri dönüş nedeni
```

**Kanıt (izole tatbikat):** `resilience.test.php` Bölüm 8 — "deployment bozması" sonrası yedekten dönüş;
marker verisi geri geldi, bozulmuş ad yok, RTO < 5 sn.

---

## 6. Senaryo matrisi

| Senaryo | Etki | Yanıt | Kanıt |
|---|---|---|---|
| Disk dolması | yazma hatası | yedek temizliği + WAL checkpoint; /healthz `db=error` + bildirim | healthz + ops notify (test) |
| DB bozulması | kritik | Bölüm 4 prosedürü; RTO < 30 dk hedef | integrity_check + test Bölüm 8 |
| Hatalı deployment | kritik | rollback (Bölüm 5) | test Bölüm 8 (rollback) |
| Trendyol 429 fırtınası | senkron gecikmesi | hız kapısı + Retry-After backoff + kuyruk | resilience.test Bölüm 1-5 |
| Cron çalışmıyor | artık veri | /healthz `cron=stale` + ops.health bildirimi | resilience.test Bölüm 7 |
| Sunucu kaybı | kritik | uzak yedekten yeni Hostinger hesabına kurulum (DEPLOYMENT_CHECKLIST, Aşama 6) | `.enc` + enc-key dokümantasyonu |
| Audit zinciri bozulması | güvenlik | `admin.audit_integrity_failed` alarmı + bildirim (Aşama 1) | admin.test |

---

## 7. Sorumluluk ve kanıt kaydı

| Görev | Sorumlu | Kanıt kaydı |
|---|---|---|
| Yedek cron'un çalışması | kurucu | cron_heartbeats (`backup`), /healthz |
| Uzak kopya işleme | kurucu | rclone çıktı logu + uzak hedef dosya listesi |
| Aylık tatbikat | kurucu | `php backup.php restore-drill` çıktısı (heartbeat `restore-drill`) |
| RPO/RTO doğrulama (üretim) | kurucu | üretim DB boyutunda tatbikat sonucu — **bekliyor (harici bağımlılık)** |
