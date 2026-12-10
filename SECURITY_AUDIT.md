# covisca — Güvenlik Denetimi (OWASP ASVS odaklı)

**Tarih:** 10 Aralık 2026
**Kapsam:** `server/php` (91 PHP dosyası), `public/`, `.htaccess`, `.env` düzeni, veritabanı şeması
**Yöntem:** statik analiz (SQL birleştirme, XSS, CSRF, yetki), dinamik HTTP testleri, kimlik doğrulama akış testleri, sır taraması
**Sınır:** Harici sızma testi (pentest) yapılmadı. Gerçek üretim ortamı ve WAF test edilmedi.

---

## 1. Özet

| Kategori | Durum |
|---|---|
| Erişim kontrolü (sayfa) | ✅ Tüm panel sayfaları `app_require_user()` kullanıyor |
| Erişim kontrolü (API) | ✅ Bu denetimde sıkılaştırıldı |
| SQL enjeksiyonu | ✅ Tüm kullanıcı girdisi parametreli; `$in` yer tutucuları `array_fill` ile üretiliyor |
| XSS | ✅ Çıktılar `view_e()` ile kaçışlanıyor; ham `echo $_GET` yok |
| CSRF (formlar) | ✅ Tüm POST formlarında token var |
| CSRF (API) | ✅ Bu denetimde eklendi |
| Kimlik doğrulama | ✅ Doğrulama kodu, şifre sıfırlama, epoch; ⚠️ 2FA yok |
| Brute-force | ✅ Bu denetimde eklendi |
| Sır yönetimi | ✅ `.env` belge kökü dışında, git dışı, AES-256-GCM |
| Dosya yükleme | ✅ Boyut/açılım sınırı eklendi |
| HTTP başlıkları | ⚠️ HSTS/Permissions-Policy eklendi; CSP yok |
| Loglama/izleme | ⚠️ Yalnız `error_log`; merkezî izleme yok |

---

## 2. Bulgular

### P0-1 — Kök CLI betikleri web'den çalıştırılabiliyordu (KRİTİK, düzeltildi)

**Dosyalar:** `server/php/apply-costs.php`, `apply-costs-2.php`, `apply-old-variants.php`,
`backfill-costs.php`, `compare-melontik.php`, `copy-matching-costs.php`, `cost.php`,
`dogrula-*.php` (5), `export-cost-template.php`, `feed.php`, `import-cost.php`,
`import-melontik.php`, `live-test.php`, `mail_queue.php`, `notify.php`, `report-period.php`,
`report.php`, `resync-user.php`, `sync.php`, `backup.php` (25 dosya)

**Açıklama:** Betiklerin hiçbirinde `PHP_SAPI` kontrolü yoktu. README belge kökünü `server/php`
olarak tarif ediyordu; bu kurulumda `https://alanadi/apply-costs.php` doğrudan çalışır ve
**kullanıcı maliyetlerini değiştirir**, `sync.php`/`notify.php` ise yetkisiz senkron/e-posta tetiklerdi.

**Yeniden üretme (öncesi):**
```powershell
php -S localhost:8011 -t server/php
# tarayıcı: http://localhost:8011/apply-costs.php  → 200, maliyetler yazılır
```

**Beklenen:** 403 / çalışmaz. **Gerçek (öncesi):** 200 + veri değişikliği.

**Düzeltme:**
- Her betiğin başına `if (PHP_SAPI !== 'cli') { http_response_code(403); exit(...); }`
  (`server/php/sync.php:5` ve diğer 24 dosya).
- `server/php/.htaccess` → `FilesMatch` ile bu adlar Apache'de de reddediliyor.
- README belge kökü **`server/php/public`** olarak düzeltildi (`.env` ve `data/` kök dışında).

**Kanıt (sonrası):**
```
/apply-costs.php  → HTTP 403
/sync.php         → HTTP 403
/backup.php       → HTTP 403
/notify.php       → HTTP 403
/resync-user.php  → HTTP 403
```
CLI çalışması bozulmadı: `php server/php/mail_queue.php` → `{"sent":1,...}`

---

### P1-1 — `/api/*` uçlarında doğrulama/epoch/CSRF eksikliği (YÜKSEK, düzeltildi)

**Dosya:** `server/php/public/index.php` (eski hali: 336–382)

**Açıklama:** API uçları yalnız `covisca_current_user()` kontrol ediyordu:
- e-posta **doğrulanmamış** kullanıcı API'den maliyet/desi değiştirebiliyordu (panel kapalıyken),
- şifre sıfırlama sonrası **eski oturum** (epoch düşmüş) API'yi kullanabiliyordu,
- POST uçlarında **CSRF** yoktu (SameSite=Lax tek savunmaydı).

**Yeniden üretme:** Doğrulanmamış hesapla giriş → `POST /api/products/cost`
→ eski kodda `{"ok":true}`.

**Düzeltme:** `covisca_api_user()` (`public/index.php:103`) ve `covisca_api_csrf()` (`:121`).
Tüm yazma uçları (`/api/integration`, `/api/products/cost|desi|desi/bulk`) bu iki kontrolü çağırıyor.

**Kanıt:**
```
API girişsiz reddedilir       OK  (Giriş gerekli)
API CSRF olmadan yazamaz      OK  (CSRF doğrulaması başarısız)
```

---

### P1-2 — Brute-force koruması yok (YÜKSEK, düzeltildi)

**Dosyalar:** `server/php/app/pages/login.php`, `server/php/public/index.php` (`/api/login`, `/api/register`)

**Açıklama:** Sınırsız parola denemesi; 8 karakterlik parola ile çevrimdışı kırma da kolay.

**Düzeltme:** `lib/throttle.php` + `auth_throttle` tablosu (`lib/db.php:734`).
- Giriş: e-posta+IP 10/15 dk, IP 30/15 dk
- Kayıt: IP 5/saat
- Başarılı girişte kayıt temizlenir

**Kanıt:**
```
9 hatadan sonra hâlâ serbest     OK
10 hatadan sonra kilit           OK
başarılı giriş kilidi kaldırır   OK
IP bazlı limit uygulanır         OK
5 kayıttan sonra kayıt engellenir OK
11 yanlış girişten sonra kilit mesajı OK (HTTP)
```

---

### P1-3 — Tarife sayfasında 13,6 MB HTML (YÜKSEK, düzeltildi)

**Dosya:** `server/php/app/pages/promo_tariff.php` (eski hâl: 725–777)

**Açıklama:** Varyantlar sayfalamaya dahil değildi; 17 grup / 1.599 varyant, her varyant için
4 bant formu + CSRF + 6 gizli filtre alanı basılıyordu → **13,6 MB / 3,4 sn**. Mobil veri ve
paylaşımlı hosting bellek limiti için risk.

**Düzeltme:** Varyantlar varsayılan kapalı; `?varyant=<pid>` ile tek grup, `?vsayfa=N` ile 100'lük sayfalar
(`promo_tariff.php:363-365`). Seçimler DB'de tutulduğu için dışa aktarma etkilenmedi.

**Kanıt:**
```
önce : 3.370 ms · 13,60 MB
sonra:   159 ms ·  0,20 MB
açılan grup: 324 ms · 1,02 MB (100 varyant)
2. sayfa   : 241 ms · 0,69 MB
```

---

### P1-6 — Excel yüklemede boyut sınırı yok (YÜKSEK, düzeltildi)

**Dosya:** `server/php/lib/xlsx.php:8`

**Açıklama:** 9 farklı yükleme noktası (`campaign_files`, `campaign_builder`, `discounts`, `flash`,
`plus`, `star`, `promo_tariff`, `products`) dosyayı doğrudan `ZipArchive` ile açıyordu; boyut/açılım
sınırı yoktu → 1 GB'lık bir xlsx belleği tüketip hesabı kilitleyebilirdi (kimlik doğrulamalı DoS).

**Düzeltme:** `xlsx_read_rows` başında 20 MB sıkıştırılmış, 120 MB açılmış, 50.000 satır sınırı.

**Kanıt:** `20 MB üstü dosya reddedilir → OK`

---

### P1-7 — Entegrasyon tekilliği DB'de garanti değildi (YÜKSEK, düzeltildi)

**Dosya:** `server/php/lib/integration.php:22-34`, `lib/db.php:741`

**Açıklama:** `SELECT → INSERT/UPDATE` yarış koşulunda aynı kullanıcı için iki entegrasyon satırı
oluşabilirdi (tek mağaza kuralının da temeli).

**Düzeltme:** `CREATE UNIQUE INDEX idx_integrations_user_market ON integrations(user_id, marketplace)`.

**Kanıt:** `ikinci entegrasyon DB seviyesinde reddedilir → OK`

---

### P2-1 — `feed.php` SSRF (ORTA → **kapatıldı**)

**Dosya:** `server/php/lib/feed.php:21` (`feed_url_guard` + `feed_fetch`)

**Yeniden değerlendirme (gerçek etki):** URL yalnız kimliği doğrulanmış kullanıcının kendi
ayarından geliyor; yanıt ürün maliyet/stok alanlarına parse ediliyor. Bu nedenle etki
"kör istek" düzeyindeydi: iç ağdaki servislerin varlığını yoklama, hata mesajı üzerinden kısmi
bilgi sızıntısı ve yönlendirme ile kısıt atlatma. Kritik veri sızıntısı değil, **orta** risk.

**Düzeltme:**
- Tüm A/AAAA kayıtları `FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE` ile doğrulanır
  (127/8, 10/8, 172.16/12, 192.168/16, 169.254/16, ::1, fc00::/7 reddedilir).
- `localhost`, `*.internal` reddedilir.
- `CURLOPT_FOLLOWLOCATION = false`; 3xx yanıt hata sayılır (redirect ile atlatma engellenir).
- `CURLOPT_RESOLVE` ile çözümlenen IP sabitlenir (DNS rebinding engeli).
- 20 MB / 30 sn sınırları korunur.

**Kanıt:** `feed_url_guard` birim testleri (`security.test.php` + yeni kontroller) ve
`http://127.0.0.1/...`, `http://169.254.169.254/...`, `http://localhost/...` reddi.

---

### P2-2 — Eksik güvenlik başlıkları (ORTA, kısmen düzeltildi)

**Dosya:** `server/php/public/.htaccess`

Eklenen: `Strict-Transport-Security`, `Permissions-Policy`.
**CSP yok** (sayfalarda inline `<script>` var). Öneri: inline script'leri nonce/hash ile taşı,
sonra `script-src 'self' 'nonce-...'` politikası ekle.

---

### P2-3 — Trendyol istemcisinde hız sınırı yok (ORTA, açık)

**Dosya:** `server/php/lib/trendyol.php:44-73`

Retry var (429/5xx, 3 deneme, 0,4 sn/0,8 sn) ancak:
- saniye başına istek sınırı yok,
- `Retry-After` başlığı okunmuyor,
- mağaza başına eşzamanlı istek sınırı yok.
100+ mağazada 429 dalgası ve senkron gecikmesi beklenir.

---

### P2-6 — `order_date` boş 4 sipariş (ORTA, veri kalitesi)

**Kanıt:**
```
{"id":1,"user_id":2,"order_number":"11834300211","status":"Cancelled","order_date":null}
... (4 kayıt, hepsi eski/iptal)
```
Bu siparişler tarih aralığı raporlarında görünmüyor. Etkisi düşük (iptal), ancak "tüm siparişler"
toplamı ile dönem toplamı arasında fark yaratır. Öneri: senkron sırasında `packageLastModifiedDate`
yoksa `createdDate`'e düş; mevcut 4 kayıt için tek seferlik onarım scripti.

---

### P2-7 — `cargo_source` etiket tutarsızlığı (ORTA, açıklık)

```
fatura 8126 · desi tarifesi 4620 · kargo anlaşması 1940 · 0 desi (minimum) 1584
sepet tutarı baremi 440 · kargo anlaşması (0 desi) 17 · tarife 4
```
`tarife` (4) ile `desi tarifesi` (4620) aynı kavram; rapor kırılımını bölüyor. Normalleştirme önerilir.

---

### P3-1 — Negatif yarım kuruşta iki yuvarlama farkı (DÜŞÜK, açık)

`calc_round2(-1.005) = -1.01` (mutlak değer üzerinden), `calc_order_round2(-1.005) = -1.00`
(JS `Math.round` uyumlu). Sipariş kârı ikincisini kullandığı için melontik paritesi korunuyor;
fark yalnız **gösterim** (`calc_format`) tarafında 1 kuruş. Kapatmak için `calc_round2`'yi
`calc_order_round2` ile aynı tie-breaking'e taşımak yeterli (altın testler gözden geçirilmeli).

---

### P1-8 — Paket yetkileri yalnız frontend'de olabilirdi (YÜKSEK → kapatıldı)

**Yeni dosyalar:** `lib/subscription.php`, `app/pages/subscription.php`

**Kontrol noktaları:**
- Sayfa: `app_require_feature()` — 20+ sayfa fonksiyonunda
- API: `covisca_api_user_paid()` — tüm `/api/*` veri uçlarında
- İndirme: ürün Excel, promosyon/plus/star/flash/tarife indirmeleri, kampanya dışa aktarma
- Rapor penceresi: `sub_report_floor()` — deneme 7 gün, ücretli 30, pro 3650

**Yetki atlatma testi (HTTP):** deneme kullanıcısı rapor/promosyon/hakediş/Excel/API uçlarında
**403 + premium ekran**; abonelik aktive edilince aynı uçlar **200**. Süre bitince tekrar **403**.
Aynı kullanıcının 2 mağazasından birinde abonelik varken diğeri **yetkisiz** kalıyor
(`sub_entitlements_for_store`).

**Sonuç:** İstemci tarafı gizleme tek savunma değil; karar sunucuda veriliyor.

---

### P1-10 — Ödeme güvenliği (YÜKSEK → kapatıldı)

**Dosyalar:** `lib/payment.php`, `lib/payment_iyzico.php`, `lib/billing.php`, `public/index.php`

| Kontrol | Uygulama | Test |
|---|---|---|
| Kart verisi saklama | Hiçbir kolon yok; barındırılan form | Şema testi |
| Sağlayıcı sırları | Yalnız `server/.env`; git dışı | `git check-ignore` |
| Webhook imzası | iyzico `X-IYZ-SIGNATURE-V3` (3 format) / mock HMAC | 4 imza testi |
| Idempotency | `payment_events(provider,event_id)` + `payments.provider_payment_id` UNIQUE | mükerrer testleri |
| Transaction | `BEGIN IMMEDIATE` + yarış kontrolü | 2 paralel → 1 kayıt |
| Tutar doğrulama | Sunucu snapshot'ı; istemci tutarı yok sayılır | yanlış tutar/para birimi |
| Tarayıcı callback | Süre uzatmaz; iyzico'da webhook şart | HTTP testi |
| Gecikmiş/sırasız olay | `unmatched` + retry, geç hata yok sayılır | senaryo testleri |
| Denetim izi | `billing_audit` + `payment_events` append-only | admin testi |
| İade sınırı | Kalan tutarı aşamaz; tam iade erişimi kapatır | iade testleri |

**Açık:** iyzico adaptörü canlı/sandbox anahtarla doğrulanmadı; abonelik iadesi iyzico'da manuel.

---

### P1-11 — Super Admin paneli (YÜKSEK → kapatıldı)

**Dosyalar:** `lib/admin.php`, `app/admin/*`, `public/index.php`

| Kontrol | Uygulama | Test |
|---|---|---|
| Müşteriden tam ayrı kimlik | ayrı çerez `covisca_admin`, ayrı `admin_users` | HTTP + servis |
| Zorunlu 2FA | TOTP (RFC 6238), kurulum olmadan panel kapalı | vektör + akış |
| RBAC | `admin_role_permissions` DB'de, her modülde `admin_require` | 4 rol × modül |
| Kritik işlem | reauth (10 dk) → iade/fiyat/uzatma/silme/bakım/senkron | HTTP 302 → reauth |
| Denetim | `admin_audit` (yönetici, işlem, varlık, IP) | 103 testte >= 10 kayıt |
| Maskeleme | satıcı ID/anahtar gizli | sayfa testi |
| Bakım modu | müşteri 503, admin 200 | HTTP |
| Brute-force | ayrı `admin_login` sayacı | servis |
| Kart verisi | admin tablosunda yok | şema |

**Açık:** impersonation (süreli/gerekçeli), oturum boşta zaman aşımı, audit hash zinciri.

---

## 3. Yapılan pozitif kontroller

| Kontrol | Sonuç |
|---|---|
| SQL birleştirme taraması (tüm `prepare/query/exec`) | Kullanıcı verisi hiçbir SQL dizesine girmiyor; `$in` yer tutucuları `array_fill` |
| `$whereSql` üretimi (`orders`, `products`, `alerts`, `flash`, `plus`, `star`) | Her biri `user_id = ?` (veya sahibi doğrulanmış `upload_id = ?`) ile başlıyor |
| `$col`/`$band` dinamik kolon adları | `star.php:59` `in_array($band,[1,2,3])`, `tariff` sabit |
| XSS | `echo $_GET/POST` yok; tüm çıktı `view_e()`/`htmlspecialchars` |
| CSRF form sayımı | 22 sayfada 42 POST formu, 42 token |
| Oturum çerezi | `httponly`, `SameSite=Lax`, HTTPS'te `secure` |
| Şifre saklama | `password_hash` (bcrypt), düz metin yok |
| API anahtarları | AES-256-GCM, anahtar `server/data/.enc-key` (git dışı) |
| Doğrulama kodu | HMAC-SHA256, 5 dk, 5 deneme, tek kullanım |
| Sıfırlama token'ı | 32 bayt, SHA-256 özeti, 30 dk, tek kullanım |
| `.env` sızıntısı | `git check-ignore -v server/.env` → ignore; belge kökü dışında |
| Repo sır taraması | Anahtar/parola içeren dosya yok (yalnız `.env.example`) |

---

## 4. ASVS 4.0 eşlemesi (özet)

| ASVS bölümü | Durum | Not |
|---|---|---|
| V1 Mimari | ⚠️ | Katmanlar ayrı; tehdit modeli belgesi yok |
| V2 Kimlik doğrulama | ✅ | Parola + e-posta doğrulama; admin TOTP 2FA zorunlu |
| V3 Oturum | ⚠️ | Fixation/epoch + ayrı admin çerezi; boşta zaman aşımı yok |
| V4 Erişim kontrolü | ✅ | Sayfa + API + tenant + admin RBAC doğrulandı |
| V5 Doğrulama/serialization | ✅ | Parametreli SQL, JSON şema kontrolü, dosya sınırı |
| V6 Kriptografi | ✅ | AES-256-GCM, `password_hash`, rastgele token, webhook HMAC |
| V7 Hata/log | ❌ | Merkezî log, korelasyon ID, alarm yok |
| V8 Veri koruma | ❌ | KVKK saklama/silme politikası yok |
| V9 İletişim | ✅ | TLS, DKIM/SPF/DMARC `pass` |
| V10 Kötü amaçlı kod | ✅ | `eval`/`exec`/dinamik include yok |
| V11 İş mantığı | ✅ | Abonelik + ödeme durumları, paket yetkileri, deneme suistimali backend'de |
| V12 Dosya | ✅ | Boyut/açılım sınırı, uzantı kontrolü |
| V13 API | ✅ | Kimlik + CSRF + metot + paket yetkisi |
| V14 Yapılandırma | ⚠️ | `.env` iyi; CSP ve güvenlik duvarı yok |

---

## 5. Açık risklerin öncelik sırası

1. **iyzico sandbox/canlı doğrulama yok** — ödeme yolu gerçek anahtarla denenmedi (iş riski).
2. Admin impersonation (süreli/gerekçeli) ve oturum boşta zaman aşımı yok.
3. KVKK public metinleri + kayıt onayı + pazarlama izni akışı eksik.
4. Audit kaydı DB seviyesinde değiştirilemez değil (hash zinciri yok).
5. Abonelik iadesi iyzico'da otomatik değil (manuel).
6. CSP yokluğu (P2-2).
7. Trendyol hız sınırı (P2-3).
8. Merkezî log/alarm yokluğu (V7).
9. 2FA yedek kodu yok.

---

## 8. Aşama 1 — Super Admin sertleştirme kapanışı (10 Aralık 2026)

### 8.1 Oturum güvenliği

| Kontrol | Uygulama | Durum |
|---|---|---|
| Boşta kalma | `ADMIN_IDLE_TTL = 900` (15 dk), her istekte `admin_session_touch()` | ✅ kod + test |
| Mutlak süre | `ADMIN_ABSOLUTE_TTL = 28800` (8 saat) | ✅ kod + test |
| Eşzamanlı oturum | `admin_sessions`, en fazla `ADMIN_MAX_SESSIONS = 5`; eski oturumlar `max_sessions` ile iptal | ✅ kod + test |
| Oturum listeleme/sonlandırma | `/admin/guvenlik` aktif oturum tablosu + tek/tümünü sonlandır | ✅ kod + test |
| Rol değişimi | `admin_user_update()` → `admin_session_revoke_all(role_changed)` | ✅ test |
| Pasifleştirme | `admin_user_update(is_active=0)` → tüm oturumlar iptal | ✅ test |
| Parola değişimi | `admin_user_update(password)` → tüm oturumlar iptal | ✅ test |
| 2FA sıfırlama | `admin_twofa_reset()` → tüm oturumlar + kurtarma kodları iptal | ✅ test |
| Session fixation | 2FA ve 2FA setup başarısında `session_regenerate_id(true)` | ✅ kod |
| Çerezler | `HttpOnly`, `SameSite=Lax`, HTTPS’te `Secure`, `use_strict_mode`, `use_only_cookies`, `cookie_lifetime=0` | ✅ kod |
| Zaman aşımı kapsamı | Tüm korumalı rotalar `admin_require()` → `admin_current()` → `admin_session_touch()` | ✅ statik + test |

### 8.2 TOTP ve kurtarma kodları

- Aynı TOTP adımı (`step`) ikinci kez kullanılamaz: `admin_totp_used` PK + `admin_totp_claim()`.
- 10 eşzamanlı TOTP denemesinde yalnızca **1** başarılı oldu (`admin.test.php`).
- Kurtarma kodları `password_hash()` ile saklanır, tek kullanımlıdır; 10 eşzamanlı denemede yalnızca **1** başarılı.
- Yeniden üretim eski **kullanılmamış** kodları siler; eski kodlar geçersizdir.
- TOTP secret `covisca_encrypt()` (AES-256-GCM) ile şifreli saklanır; düz metin DB’de yok.
- 2FA/kurtarma denemeleri `admin_2fa` throttling ile sınırlanır (15 dk / 5 hata).

### 8.3 Audit bütünlüğü

- `admin_audit` satırları `prev_hash` + `row_hash` SHA-256 zinciri taşır.
- `admin_audit` üzerinde `UPDATE`/`DELETE` engelleyen SQLite trigger’ları vardır (append-only).
- Migration öncesi hash’siz kayıtlar `covisca_migrate()` sırasında geriye dönük zincire alınır ve doğrulanabilir.
- Eşzamanlı yazımda çatallanmayı önlemek için `BEGIN IMMEDIATE` + retry kullanılır; iki ayrı bağlantıyla 10 yazım sonrası zincir doğrulandı.
- Hassas anahtarlar (`password`, `secret`, `token`, `api_key`, `smtp_pass`, `card`, `cvv` …) audit JSON’unda `[redacted]` olur.
- Zincir bozulursa `admin_audit_verify()` `admin.audit_integrity_failed` kritik olayı + bildirim üretir.
- Dış kayıt: `data/audit/admin-audit.log` (append-only dosya).
- Sunucudan bağımsız arşiv: `php audit.php snapshot [outDir]` → HMAC-SHA256 imzalı JSON + `.sig`; bu dosya S3/rclone/rsync/NFS ile başka sunucuya itilmelidir.

**Dış log sınırlaması:** Aynı sunucudaki dosya, sunucu ele geçirilirse saldırgan tarafından silinebilir/değiştirilebilir. Bu yüzden tek başına delil sayılmaz; imzalı snapshot’ın **farklı bir güvenlik alanına** (başka hesap/sunucu, WORM/S3 Object Lock) kopyalanması zorunludur. Uygulama düzeyinde offsite yükleme yapılmaz; tasarım gereği operasyonel cron ile yapılır.

### 8.4 Güvenlik bildirimleri

| Olay | Kayıt | E-posta |
|---|---|---|
| Başarısız yönetici girişi | `admin_security_events` + audit | ✅ (yapılandırılmışsa) |
| TOTP replay | ✅ | ✅ |
| 2FA sıfırlama | ✅ | ✅ |
| Rol değişikliği | ✅ | ✅ |
| Yeni yönetici | ✅ | ✅ |
| Kritik finansal işlem (iade, plan fiyatı) | ✅ | ✅ |
| Audit bütünlüğü bozulması | ✅ kritik | ✅ |

**Bombardıman koruması:** `ADMIN_NOTIFY_DEDUPE = 300`; aynı `kind` 5 dakika içinde tekrar ederse e-posta gönderilmez, olay yine kaydedilir.

**Gerçek SMTP teslimi:** Hostinger SMTP yapılandırması mevcut olsa da bu denetimde canlı alıcıya güvenlik e-postası gönderimi **test edilmedi**. Kod yolu (`mail_config` + `smtp_send_mime`) mevcut; teslim kanıtı **harici bağımlılık bekliyor**.

### 8.5 Hostinger / Linux uyumluluğu

- `admin.php create <email> <ad-soyad> [rol]` parolayı **argv’den almaz**; Linux’ta TTY varsa `stty -echo`, Windows’ta PowerShell `Read-Host -AsSecureString` kullanır.
- Parola shell geçmişine, process argümanlarına veya loglara yazılmaz.
- `admin.php` ve `audit.php` web’den çağrılırsa `403` döner (`PHP_SAPI !== 'cli'`).
- Hostinger gereksinimleri: **PHP 8.1+ (önerilen 8.4)**, `pdo_sqlite`, `sqlite3`, `openssl`, `mbstring`, `fileinfo` eklentileri; `data/` yazılabilir ve web kökü dışında; `data/.enc-key` yedeklenmeli; WAL için `data/` ve `data/backups/` disk alanı izlenmeli.

### 8.6 Açık kalanlar

1. Gerçek Hostinger Linux terminalinde interaktif parola akışının canlı çalıştırılması — **harici bağımlılık**.
2. Gerçek SMTP güvenlik bildirimi teslimi — **harici bağımlılık**.
3. Bağımsız harici pentest/WAF testi — **yapılmadı**.
