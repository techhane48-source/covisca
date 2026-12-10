# covisca

Pazaryeri (Trendyol) net kâr analizi — PHP 8.4 + SQLite. Melontik ile **birebir** hesap paritesi hedeflenir.

## Ne yapar

- Trendyol sipariş/iade/kargo faturası senkronu
- Sipariş bazında net kâr: satış − maliyet − ekstra gider − komisyon − kargo − hizmet − net KDV − stopaj − reklam − ceza − diğer
- İade motoru (Trendyol claims), kargo faturası mutabakatı
- Raporlar: sipariş, ürün, kategori, iade zarar, reklam, kampanya kârlılığı
- Promosyon: ürün komisyon tarifesi, Plus, avantajlı ürün etiketi, flash ürünler, indirimler, kampanyalar
- Kendi kampanyanı oluştur: Trendyol çoklu kampanya Excel’i yükle → maksimum fiyat kârlılığı → eşikle seç → aynı formatta Excel indir
- Ürün ayarları (maliyet / KDV / desi / ekstra gider / teslimat tipi), kâr marjı listesi, uyarılar, hakediş & desi kontrolü
- Kâr Marjı Listesi'nden onaylı TSF güncelleme (önce rapor indirme, max 1.000 ürün, stok korunur)
- Promosyon ekranlarında (komisyon/plus/etiket/flash/indirim) kâr eşiğine göre toplu seçim
- E-posta: 13 kurumsal şablon, doğrulama kodu, şifre sıfırlama, yeni cihaz uyarısı, günlük kâr raporu, bağlantı hatası bildirimi
- Abonelik: mağaza başına paket, 7 gün deneme, durum yönetimi, backend paket yetkileri (ödeme sağlayıcısından bağımsız)

## Gereksinimler

- PHP 8.4 (pdo_sqlite, curl, zip, mbstring, simplexml)
- SQLite 3

## Yerel çalıştırma

```bash
php -S localhost:8010 -t server/php/public server/php/public/index.php
```

Panel: http://localhost:8010/panel

## Senkron

```bash
php server/php/sync.php auto    # cron: son tam senkron 20 saatten eskiyse tam, değilse artımlı
php server/php/sync.php full    # onaylı ürün kataloğu + 98 gün sipariş + kargo faturası
php server/php/sync.php fast    # yalnız son 7 gün
```

## Doğrulama araçları

Melontik canlı API'siyle karşılaştırma (Bearer token elle verilir):

```bash
php server/php/dogrula-melontik.php "<Bearer ...>" 3
php server/php/dogrula-faturasiz.php "<Bearer ...>" 3
php server/php/dogrula-kategori.php "<Bearer ...>" 3
```

## Testler

```bash
# tests/*.test.php dosyalarının tamamı
Get-ChildItem -File -Filter "*.test.php" server/php/tests | ForEach-Object { php $_.FullName }
```

## Yayına alma (Hostinger / paylaşımlı hosting)

1. **Belge kökü (document root) = `server/php/public`** olacak şekilde yükle.
   - `public/index.php` giriş noktasıdır; `public/.htaccess` yönlendirmeyi yapar.
   - Böylece `server/.env`, `server/data` ve `server/php/lib|app|tests` **belge kökünün dışında** kalır.
   - `server/php/.htaccess` ikinci savunma hattıdır (`lib|app|tests|data|vendor` + CLI betikleri reddeder).
   - `server/php` kökündeki tüm `*.php` betikleri **yalnız CLI** içindir; web'den çağrılırsa 403 döner.
2. **Ortam dosyası**: `server/.env.example` → `server/.env` olarak kopyala, doldur.
   - `server/.env` belge kökünün **bir üstünde** durur, web'den erişilemez ve Git'e girmez.
   - SMTP şifresi yalnız burada tutulur; panelde düz metin gösterilmez.
   - İzin: `chmod 600 server/.env`.
   ```
   SMTP_HOST=smtp.hostinger.com
   SMTP_PORT=465
   SMTP_SECURE=true            # true = implicit TLS (465), tls = STARTTLS (587)
   SMTP_USER=info@covisca.com
   SMTP_PASSWORD=...
   MAIL_FROM_ADDRESS=info@covisca.com
   MAIL_FROM_NAME=Covisca
   APP_URL=https://covisca.com  # e-posta bağlantıları bu adresi kullanır
   ```
3. **`server/data` yazılabilir** olmalı (SQLite + `.enc-key` + `backups/`). İzin: `0750` (dosyalar `0640`).
   - `.enc-key` ilk çalıştırmada otomatik üretilir; **bu dosyayı kaybetme**, entegrasyon anahtarları,
     doğrulama kodu HMAC'i ve şifre çözme onunla çalışır.
4. **HTTPS** zorunlu (Hostinger panelinden Let's Encrypt).
5. **Cron** (Hostinger > Gelişmiş > Cron Jobs):
   ```
   0 * * * *  php /home/KULLANICI/domains/ALANADI/server/php/sync.php auto
   */5 * * * * php /home/KULLANICI/domains/ALANADI/server/php/mail_queue.php
   0 8 * * *  php /home/KULLANICI/domains/ALANADI/server/php/billing.php cron
   30 3 * * * php /home/KULLANICI/domains/ALANADI/server/php/backup.php 14
   0 9 * * *  php /home/KULLANICI/domains/ALANADI/server/php/notify.php
   0 6 * * *  php /home/KULLANICI/domains/ALANADI/server/php/feed.php
   ```
   - `sync.php auto`: son tam senkron 20 saatten eskiyse tam, değilse artımlı (saatlik).
   - `mail_queue.php`: e-posta kuyruğu (geri çekilmeli yeniden deneme, günde en fazla 5 deneme).
   - `backup.php 14`: günlük SQLite yedeği, 14 gün saklama (`data/backups/`).
   - `notify.php`: günlük performans raporu (sipariş yoksa veya senkron 26 saatten eskiyse gönderilmez).
   - `feed.php`: XML/CSV beslemesini çekip maliyet/stok/fiyat/desi günceller (**Ayarlar → Toplu**).
6. **E-posta kimlik doğrulama**: covisca.com için **DKIM zaten aktif** (seçici `hostingermail-a`,
   `d=covisca.com`) · SPF `include:_spf.mail.hostinger.com` · DMARC `p=none`.
   Gerçek gönderimde `dkim=pass`, `spf=pass`, `dmarc=pass` doğrulandı.
   - `hostingermail-b` / `hostingermail-c` kayıtları `v=DKIM1;p=` (boş anahtar) görünümündedir;
     bu normaldir, imzalama `-a` seçicisiyle yapılır. hPanel'de DKIM pasif görünüyorsa tekrar yayınla.
   - DMARC şu an yalnız izleme modunda (`p=none`). Birkaç hafta sorunsuz geçtikten sonra
     `p=quarantine` → `p=reject` sıkılaştırılabilir.
   - İlk gönderimden sonra Gmail/Outlook/telefon görünümünü kontrol et.
7. **İlk kurulum**: `/panel/entegrasyon` üzerinden Trendyol satıcı ID + API anahtarı + **mağaza adı** gir,
   sonra bir kez `php server/php/sync.php full` çalıştır (ürün + 98 gün sipariş + kargo faturası).
8. **Güvenlik**: `data/` dizinine tarayıcıdan erişilemediğini doğrula
   (`/server/data/app.sqlite` → 403/404), paneli güçlü parolayla kullan.

## E-posta sistemi

Şablonlar: `server/php/app/mail/` (13 HTML + 13 düz metin + `manifest.json` + CID görseller).
Motor: `lib/mail.php` (render + MIME + kuyruk), `lib/mail_events.php` (olaylar), `lib/verify.php`
(doğrulama kodu / şifre sıfırlama / cihaz).

| Şablon | Tetikleyici | Durum |
|---|---|---|
| 01 doğrulama | kayıt / yeniden kod | bağlı |
| 02 hoş geldin | e-posta doğrulandı | bağlı |
| 03 şifre sıfırlama | şifremi unuttum | bağlı |
| 04 yeni giriş | yeni cihaz | bağlı |
| 10 günlük kâr raporu | cron 09:00 | bağlı |
| 11 Trendyol bağlantı | senkron hatası (24 saatte 1) | bağlı |
| 05,06,07,08,09,12,13 | abonelik / ödeme / fatura | altyapı yok, sahte olayla tetiklenmez |

Kurallar: 6 haneli kod (baştaki sıfır korunur), 5 dakika, 5 yanlış deneme, 60 sn yeniden gönderim aralığı,
tek kullanımlık; kodlar HMAC ile saklanır. Şifre sıfırlama token'ı 32 bayt, 30 dakika, yalnız SHA-256 özeti.
Doğrulama kodu ve token **kuyruğa yazılmaz**, anında gönderilir. E-posta doğrulanmadan panel açılmaz.

## Abonelik

**Model:** her abonelik **tek mağaza** içindir (`subscriptions.integration_id` UNIQUE). Aynı hesap
farklı mağazalar için ayrı abonelik alabilir. `integrations` tekilliği `(user_id, marketplace, seller_id)`.

| Tablo | İçerik |
|---|---|
| `plans` | ad, aylık/yıllık fiyat, deneme günü, grace, public/aktif |
| `plan_features` | özellik anahtarı → açık/kapalı (hardcode değil) |
| `plan_limits` | `report_days`, `max_products`, `max_stores` (-1 sınırsız) |
| `subscriptions` | durum, deneme/period tarihleri, sağlayıcı, iptal/askı |
| `subscription_events` | değişmez durum geçiş kaydı |
| `store_trials` | mağaza başına ömür boyu 1 deneme (hesaplar arası suistimal engeli) |

**Durumlar:** `trialing`, `active`, `past_due`, `canceled`, `expired`, `suspended`.
Geçişler `lib/subscription.php` içindeki `SUB_TRANSITIONS` matrisine tabidir; her geçiş
`subscription_events`'e yazılır. Süre bitince veri silinmez, yalnız erişim kapanır;
yeniden abonelikte erişim geri açılır.

**Özellik kapıları backend'de:**
- Sayfalar: `app_require_feature('reports.basic' | 'promo.tools' | 'export.excel' | …)`
- API: `covisca_api_user_paid()` (tüm veri uçları)
- İndirmeler: ürün Excel, promosyon/plus/star/flash/tarife, kampanya dışa aktarma
- Rapor penceresi: deneme 7 gün · Başlangıç 30 gün · Pro 3650 gün

Yetkisiz istek **403 + kurumsal premium ekranı** alır. Plan/fiyat/özellik değişikliği
veritabanından yapılır (ileride admin paneli). Ödeme sağlayıcısı henüz bağlı değildir;
aktivasyon `sub_activate()` üzerinden sağlayıcı webhook'una hazırdır.

**Mevcut müşteriler:** migration, bu sürümden önceki her mağazaya `legacy` aktif abonelik (10 yıl)
yazar; erişim kesilmez. Yeni mağazalar deneme/ödeme akışına girer.

`/panel/abonelik`: durum, mağaza listesi, deneme başlatma, paketler ve abonelik geçmişi.

## Ödeme

Sağlayıcıdan bağımsız ödeme çekirdeği (`lib/payment.php`, `lib/billing.php`). Kart bilgisi
Covisca'ya **girmez**; sağlayıcının barındırılan formu kullanılır.

| Uç / dosya | Görev |
|---|---|
| `/panel/abonelik/satin-al` | Plan + dönem + fatura bilgisi + kupon → checkout |
| `/odeme/sonuc` | Dönüş sayfası (yalnız sunucu doğrulaması; süreyi uzatmaz) |
| `/odeme/mock` | Yalnız mock sağlayıcı test formu |
| `/webhook/odeme` | İmzalı sağlayıcı webhook'u (idempotent) |
| `php billing.php cron` | Deneme/yenileme/bitiş e-postaları + süre tazeleme |
| `php billing.php reconcile` | Yerel mutabakat (ödeme ↔ fatura ↔ iade) |
| `php billing.php retry` | Eşleşmemiş webhook olaylarını yeniden işle |

**Akış:** checkout → sağlayıcı formu → webhook (imza) → `billing_apply_payment()`.
Aynı ödeme `provider_payment_id` UNIQUE ile **bir kez** süre uzatır; tekrar gelen webhook 200 döner.

Tablolar: `payment_checkouts`, `payments`, `payment_events`, `refunds`, `disputes`, `invoices`,
`coupons`, `coupon_redemptions`, `customer_prices`, `payment_profiles`, `billing_audit`, `reconciliation_runs`.

**Ortam değişkenleri** (`server/.env`):
```
PAYMENT_PROVIDER=mock            # canlıda: iyzico
PAYMENT_MOCK_ENABLED=1           # yalnız test
PAYMENT_MOCK_SECRET=...
IYZICO_API_KEY=...
IYZICO_SECRET_KEY=...
IYZICO_MERCHANT_ID=...
IYZICO_BASE_URL=https://sandbox-api.iyzipay.com
```
`plans.provider_plan_ref` alanı iyzico ödeme planı referansıyla eşlenir (admin servisi:
`admin_plan_provider_ref`).

**Mock / gerçek:** Mock sağlayıcı yalnız test içindir. iyzico adaptörü resmî uçlara göre yazıldı ancak
gerçek anahtarla doğrulanmadı; canlıya çıkmadan sandbox'ta uçtan uca test edilmelidir.
Ayrıntı: `PAYMENT_AUDIT.md`.

## Super Admin paneli

Müşteri panelinden **tamamen bağımsız**: ayrı çerez (`covisca_admin`), ayrı `admin_users` tablosu,
zorunlu TOTP 2FA, rol bazlı izin ve kritik işlemlerde yeniden doğrulama.

- Giriş: `/admin/giris` (ilk girişte 2FA kurulumu zorunlu)
- Modüller: dashboard · müşteriler · paketler · kampanyalar · finans · e-posta · entegrasyon ·
  sistem · CRM · destek · personel · site
- Bakım modu: müşteri paneli 503, admin paneli açık
- Denetim: her işlem `admin_audit` tablosuna yazılır

İlk yönetici:
```bash
php server/php/admin.php create admin@covisca.com "GucluParola-123" "Ad Soyad" super_admin
php server/php/admin.php list
```

Cron (ek):
```
0 8 * * * php /home/KULLANICI/domains/ALANADI/server/php/billing.php cron
```

Ayrıntı ve eksik listesi: `ADMIN_PANEL_AUDIT.md`.

## Dizin yapısı

```
server/php/
  app/            layout + ekranlar (pages)
  app/mail/       e-posta şablonları (13 HTML + 13 metin + manifest + CID görseller)
  lib/            çekirdek: order (kâr motoru), sync, map, cargo, campaigns, discounts, xlsx,
                  mail (SMTP/MIME/kuyruk), mail_events, verify (doğrulama/şifre/cihaz), env
  public/         tek giriş noktası (index.php), assets
  tests/          PHP testleri
  sync.php        cron girişi
  mail_queue.php  e-posta kuyruğu işçisi (cron)
  notify.php      günlük rapor (cron)
  data/           SQLite + şifreleme anahtarı  (git'e girmez)
server/.env       SMTP + APP_URL (git'e girmez)
```

## Notlar

- `server/data/` (veritabanı, `.enc-key`, yedekler, dışa aktarımlar) sürüm kontrolüne **girmez**.
- Kargo: barem → kişisel anlaşma → taşıyıcı tarifesi; fatura kesilince `Gönderi Kargo Bedeli + İade Kargo Bedeli` ile kesinleşir.
- Maliyeti girilmemiş sipariş "kâr hesaplanamadı" sayılır (kâr 0, maliyet yalnız bilinen satırlar).
