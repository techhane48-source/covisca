# covisca — Deployment Checklist (Hostinger paylaşımlı hosting)

**Kullanım:** Lansman öncesi her satır tek tek işaretlenir. Kod tarafı maddeler bu depodan; üretim
maddeler (⊙) Hostinger panelinde/SSH'de yapılır ve çıktısı kanıt olarak saklanır.

---

## 1. Sunucu gereksinimleri (⊙)

- [ ] PHP **8.1+ (önerilen 8.4)** ve eklentiler: `pdo_sqlite`, `sqlite3`, `openssl`, `mbstring`, `curl`, `fileinfo`, `gd` (opsiyonel)
  - Doğrulama: `php -v` + `php -m | grep -E "pdo_sqlite|sqlite3|openssl|mbstring|curl"`
- [ ] SQLite: PHP sürümüyle gelen libsqlite ≥ 3.35 (RETURNING kullanılmıyor; UPSERT için 3.24+)
- [ ] `allow_url_fopen` kapalı olabilir; kod yalnız curl kullanır
- [ ] `memory_limit` senkron için 256M+ (`sync.php` kendini 1024M'ye yükseltmeyi dener; Hostinger izni kontrol edilir)
- [ ] Cron özelliği aktif (hPanel → Cron Jobs)

## 2. Kod ve dizin yapısı (⊙)

- [ ] Depoyu çek: `git clone https://github.com/techhane48-source/covisca.git` (veya FTP yükleme)
- [ ] Web kökü = `server/php/public` (alt dizin/domain-point) — **belge kökü `data/` içermez**
- [ ] `server/data/` yazılabilir (`chmod -R 700` veya sahiplik kullanıcıya)
- [ ] `server/data/backups/` ve `server/data/audit/` oluşturuldu (backup/audit CLI'lar kendi oluşturur)
- [ ] `server/.env` oluşturuldu ve **git dışı** (aşağıdaki değerlerle)

## 3. .env değerleri (⊙ — sırlar panelden/SSH'den girilir)

```
APP_URL=https://covisca.com
SMTP_HOST=smtp.hostinger.com
SMTP_PORT=465
SMTP_SECURE=true
SMTP_USER=info@covisca.com
SMTP_PASSWORD=<Hostinger e-posta parolası>
MAIL_FROM_ADDRESS=info@covisca.com
MAIL_FROM_NAME=Covisca
PAYMENT_PROVIDER=mock          # iyzico anahtarları gelene kadar mock; sonra iyzico
PAYMENT_MOCK_ENABLED=0         # ÜRETİMDE 0! (mock akışı kapalı)
IYZICO_API_KEY=<sandbox/live>  # Aşama 2 engeli kapanınca
IYZICO_SECRET_KEY=...
IYZICO_MERCHANT_ID=...
IYZICO_BASE_URL=https://sandbox-api.iyzipay.com   # canlıya geçişte https://api.iyzipay.com
COVISCA_BACKUP_KEY=<rastgele 32+ karakter>        # sunucuda DEPOLANMAZ; parola yöneticisinde + kâğıt
```

## 4. İlk kurulum (⊙)

- [ ] `php server/php/admin.php create <kurucu-email> <ad-soyad> super_admin` → parola TTY'den gizli girilir (argv yok)
- [ ] İlk girişte 2FA kurulumu (authenticator) → kurtarma kodlarını güvenli yere kopyala
- [ ] Ek yöneticiler: en az yetkili rol (tech/cs/sales) ile oluştur; herkes 2FA zorunlu
- [ ] `php server/php/audit.php verify` → zincir boş/ok
- [ ] Admin panel → /admin/site: site adı, destek e-posta, `security_notify_email` ayarla

## 5. Cron kurulumu (⊙ — hPanel Cron Jobs)

```
0 * * * *      php /home/USER/.../server/php/sync.php auto        # saatlik senkron
*/10 * * * *   php /home/USER/.../server/php/ops.php queue 5      # kuyruk (dead-letter yeniden deneme)
0 6 * * *      php /home/USER/.../server/php/ops.php notify       # sağlık bildirimi
30 4 * * *     php /home/USER/.../server/php/backup.php 14        # günlük yedek + retention
40 4 * * *     php /home/USER/.../server/php/backup.php encrypt && rclone copy ... # offsite (hedef kurulunca)
0 5 1 * *      php /home/USER/.../server/php/backup.php restore-drill  # aylık tatbikat
0 3 1 * *      php /home/USER/.../server/php/audit.php snapshot /home/USER/audit-archive
```

- [ ] İlk 24 saat: `/admin/sistem` → cron nabızları 'ok'; `ops.php health` exit 0

## 6. Hukuki içerik (Aşama 3)

- [ ] `/hukuki/*` sayfaları açılıyor; **tüm metinler TASLAK (uzman onayı bekliyor)** — avukat onayı
      sonrası admin `/admin/site` → metni güncelle + "hukuki uzman onaylandı" kutusunu işaretle
- [ ] KVKK aydınlatma metni + saklama süreleri kesinleşince sürüm yükselt (yeni sürüm → kullanıcı kabulü yeniden kaydolur)

## 7. Ödeme (Aşama 2 engelleri)

- [ ] iyzico panelinde abonelik planları oluştur; referansları `/admin/paketler` → `provider_plan_ref` alanına yaz
- [ ] `PAYMENT_PROVIDER=iyzico` + anahtarlar + sandbox URL
- [ ] `php server/php/payment_sandbox.php check` → `ready_for_real_sandbox: true`
- [ ] Sandbox kartla uçtan uca prova (checkout → webhook → iade) — mock kanıt değildir, gerçek prova kaydı tutulur
- [ ] Webhook URL'i iyzico paneline: `https://covisca.com/webhook/odeme` (POST)

## 8. Post-deploy smoke (⊙ — canlıda 10 dakika)

- [ ] `/` → panel/login yönlendirmesi; `/fiyat`, `/yardım`, `/hukuki/privacy` 200
- [ ] `/healthz` 200 + `"ok":true` (cron nabızları tazelenince)
- [ ] Müşteri kaydı → doğrulama kodu e-posta geliyor (SMTP teslim kanıtı — ekran görüntüsü)
- [ ] Mağaza bağlama → ilk senkron → kâr raporu (E2E)
- [ ] Deneme hesabı ile mock KAPALIYken checkout → iyzico sandbox formu
- [ ] `/admin` 4 rol smoke + `/admin/guvenlik` audit zinciri "ok"
- [ ] `deploy_history` kaydı (sürüm + not)

## 9. Rollback

- [ ] `git -C ... checkout <son-iyi-commit>` + (DB migration geri dönerse) Bölüm-4 yedek prosedürü: `DISASTER_RECOVERY.md §4`
- [ ] Pre-deploy yedek: `php backup.php` her deployment öncesi (elle tetiklenebilir)
- [ ] Bakım modu: `/admin/sistem` → bakım aç; işlem bitince kapat

## 10. Lansman onayı engelleri (kapanmadan açılmaz)

- [ ] iyzico sandbox gerçek prova (§7) — harici bağımlılık
- [ ] SMTP teslim kanıtı (§8) — harici bağımlılık
- [ ] Hukuki uzman onayı (§6) — harici bağımlılık
- [ ] Hostinger üretim doğrulaması + RPO/RTO ölçümü + offsite yedek (§1, §5, DR) — harici bağımlılık
- [ ] Gerçek cihaz görünüm turu — kalan kalem
