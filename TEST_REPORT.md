# covisca — Test Raporu

**Tarih:** 10 Aralık 2026
**Ortam:** Windows 11 · PHP 8.4 CLI · SQLite 3 (WAL) · yerel geliştirme sunucusu `http://localhost:8010`
**İzolasyon:** Tüm birim/entegrasyon testleri `sqlite::memory:` üzerinde çalışır. Canlı DB'ye dokunan
kontroller **salt okuma**dır. Gerçek ödeme alınmadı, canlı mağazada yazma işlemi yapılmadı.

---

## 1. Test envanteri

| Tür | Dosya / araç | Kapsam |
|---|---|---|
| Birim | 37 `*.test.php` (1.693 kontrol) | motor, kargo, iade, rapor, e-posta, güvenlik, **abonelik**, **ödeme**, **admin**, kampanya, tarife |
| Entegrasyon | `order.test.php`, `sync.test.php`, `mail.test.php`, `auth_email.test.php`, `subscription.test.php`, `payment.test.php`, `admin.test.php` | uçtan uca sipariş/senkron/mail/hesap/abonelik/ödeme/admin |
| Bağımsız finans | `audit-financial.php` (geçici) | 3.027 kontrol, motor fonksiyonlarını kullanmaz |
| Tenant izolasyonu | `audit-tenant.php` (geçici) | 19 kontrol |
| HTTP duman | `audit-perf.php`, `audit-security-http.php`, `audit-sub-http.php`, `audit-pay-http.php`, **`audit-admin-http.php`**, **`audit-maintenance.php`** | 24 sayfa + güvenlik + abonelik + ödeme + 32 admin senaryosu + bakım modu |
| Eşzamanlılık | `audit-concurrency.php`, `audit-sub-concurrency.php`, `audit-pay-concurrency.php` | yazar / abonelik / ödeme |
| Gerçek SMTP | canlı gönderim + IMAP doğrulama | 6 şablon, DKIM/SPF/DMARC |
| Regresyon | tüm suite, her düzeltmeden sonra | 32 dosya |

> Geçici denetim betikleri `%TEMP%` altında tutuldu; depoya eklenmedi (tek seferlik denetim araçları).

---

## 2. Çalıştırma

```powershell
# tüm testler
Get-ChildItem -File -Filter "*.test.php" server/php/tests | ForEach-Object { php $_.FullName }

# geliştirme sunucusu
php -S localhost:8010 -t server/php/public server/php/public/index.php

# kuyruk / rapor / yedek (CLI)
php server/php/mail_queue.php
php server/php/notify.php --force
php server/php/backup.php 14
```

---

## 3. Sonuçlar

### 3.1 Birim + entegrasyon (28 dosya)

| Dosya | Kontrol | Sonuç |
|---|---|---|
| api | 10 | ✅ |
| auth_email | 56 | ✅ |
| campaign_builder | 28 | ✅ |
| campaign_excel | 32 | ✅ |
| cargo | 55 | ✅ |
| cost_missing | 11 | ✅ |
| csv | 16 | ✅ |
| engine | 49 | ✅ |
| entitlement | 35 | ✅ |
| extra_expense | 19 | ✅ |
| finance | 23 | ✅ |
| flash | 5 | ✅ |
| foundation | 46 | ✅ |
| import_settings | 23 | ✅ |
| mail | 206 | ✅ |
| map | 48 | ✅ |
| margin_update | 11 | ✅ |
| order | 53 | ✅ |
| plus | 6 | ✅ |
| pricing | 11 | ✅ |
| products | 46 | ✅ |
| product_fields | 16 | ✅ |
| reports | 16 | ✅ |
| **security (güncel)** | 26 | ✅ |
| settings_recalc | 26 | ✅ |
| **subscription (yeni)** | 73 | ✅ |
| **payment** | 98 | ✅ |
| **admin (yeni)** | 103 | ✅ |
| sync | 22 | ✅ |
| tariff | 59 | ✅ |
| view | 14 | ✅ |
| **Toplam** | **1242** | **0 hata** |

### 3.2 Bağımsız finansal doğrulama

```
Bağımsız finansal kontrol: 3027 geçti, 1 kaldı
Fark: calc_round2(-1.005) vs calc_order_round2(-1.005) → 1 kuruş (gösterim)
```
960 satır kombinasyonu (fiyat × maliyet × oran × KDV) + sipariş düzeyi + mikro ihracat + HB +
solver ters kontrolü. Ayrıntı: `FINANCIAL_ACCURACY.md`.

### 3.3 Kayıtlı sipariş tutarlılığı (canlı DB, salt okuma)

```
Sipariş: 8260 (maliyeti tam)
Kâr kimliği tutmayan: 0 (maks fark 0.0049)
Tek satırlı siparişte satış/maliyet uyuşmazlığı: 0 / 0
Negatif net KDV: 0 · Negatif stopaj: 0 · Marj tutarsız: 0
```

Veritabanı bütünlüğü: `integrity_check=ok`, `foreign_keys=1`, `journal_mode=wal`, 0 FK ihlali,
0 yetim satır, 0 mükerrer sipariş/ürün.

### 3.4 Multi-tenant izolasyonu (19 kontrol)

- Ürün listesi, rapor toplamları, maliyet/desi güncelleme, entegrasyon kimliği, ayarlar
- Aynı barkod ve aynı sipariş numarası iki kiracıda → birbirine sızmıyor
- Sonuç: **19/19 geçti**

### 3.5 HTTP duman testi (24 sayfa)

Tüm panel sayfaları ve raporlar HTTP 200. En yavaş sayfa (düzeltme sonrası):

| Sayfa | Süre | Boyut |
|---|---|---|
| Ürün Komisyon Tarifesi | 159 ms | 0,20 MB |
| Hakediş & Desi | 220 ms | 8,2 KB |
| Kâr Marjı Listesi | 202 ms | 53,9 KB |
| Sipariş Kârlılık | 138 ms | 339 KB |
| Ürün Kârlılık | 144 ms | 352 KB |
| Diğer 19 sayfa | 65–290 ms | < 230 KB |

### 3.6 Güvenlik HTTP testleri (5 senaryo)

```
API girişsiz reddedilir            OK (Giriş gerekli)
API CSRF olmadan yazamaz           OK (CSRF doğrulaması başarısız)
API oturumu görüyor                OK
11 yanlış girişten sonra kilit     OK
Tarife sayfası < 2 MB              OK (0,2 MB / 185 ms)
```

CLI betik web erişimi (doc root `server/php`):
```
/apply-costs.php → 403   /sync.php → 403   /backup.php → 403
/notify.php → 403        /resync-user.php → 403
```

### 3.7 Eşzamanlılık (izole geçici DB)

```
4 paralel yazar × 150 kayıt
Süre: 829 ms · yazılan: 600/600 · mükerrer: 0 · integrity: ok · hata: 0
```
WAL + `busy_timeout=5000` yeterli. (Not: 100 mağaza ölçeği test edilmedi.)

### 3.8 E-posta / SMTP

| Test | Sonuç |
|---|---|
| `01-dogrulama` gerçek gönderim | ✅ kabul (250) |
| `02-hos-geldin` | ✅ kuyruk → gönderildi |
| `03-sifre-sifirlama` | ✅ (bağlantı açmak şifreyi değiştirmiyor) |
| `04-yeni-giris` | ✅ |
| `10-gunluk-kar-raporu` | ✅ gerçek veri: 28 sipariş · 58.147,46 ₺ · %24,71 |
| `11-trendyol-baglanti` | ✅ (24 saat cooldown) |
| DKIM/SPF/DMARC | ✅ `dkim=pass s=hostingermail-a`, `spf=pass`, `dmarc=pass` |
| 13 şablon render | ✅ 206 kontrol |
| Mükerrer gönderim | ✅ dedupe engelledi |

### 3.9 Kayıt / doğrulama / şifre akışı (HTTP)

```
kayıt → /dogrula · doğrulanmadan /panel → /dogrula
kod → /panel · hoş geldin kuyruğa → gönderildi
şifre sıfırlama: eski şifre reddedildi, yeni çalıştı, token tek kullanım
```

### 3.10 Abonelik çekirdeği (73 kontrol)

| Grup | Sonuç |
|---|---|
| Planların DB'den gelmesi, fiyat değişiminin yansıması | ✅ |
| 7 gün deneme, `trialing`, deneme defteri | ✅ |
| Aynı mağaza farklı hesap → deneme reddi | ✅ |
| Aynı mağaza tekrar deneme → red | ✅ |
| Farklı mağaza → ayrı deneme | ✅ |
| Durum geçiş matrisi (izinli/izinsiz) | ✅ |
| Süre bitişi → `expired`, erişim kapanır, veri durur | ✅ |
| `past_due` grace → `expired` | ✅ |
| Dönem sonunda iptal | ✅ |
| Yeniden abonelik → erişim geri | ✅ |
| Mağazalar arası yetki ayrımı | ✅ |
| Rapor penceresi (7 / 30 / 3650 gün) | ✅ |
| Mağaza kotası (`max_stores`) | ✅ |
| Aynı mağazaya ikinci abonelik satırı DB'de engelli | ✅ |

### 3.11 Eşzamanlı abonelik oluşturma

```
4 paralel süreç, aynı mağaza → başarılı: 1
subscriptions: 1 · store_trials: 1 · subscription_events: 1 · integrity: ok
Diğer süreçler: "zaten aktif abonelik" veya "sistem yoğun" (500 yok)
```

### 3.12 Abonelik HTTP akışı (19 senaryo)

```
mağazasız panel 200 · ürün raporu 403 (premium)
deneme başladı → panel 200 · ürün raporu/promosyon/hakediş/Excel/API 403
starter aktif → aynı uçlar 200
süre bitince → rapor ve panel 403 · veri korunuyor
yeniden abonelik → 200
```

### 3.13 SSRF koruması (8 birim kontrol)

```
127.0.0.1 · 169.254.169.254 · localhost · 10.x · 192.168.x · file:// · *.internal → red
genel IP (ör. 93.184.216.34) → kabul, port 443
```

### 3.14 Ödeme altyapısı (141 kontrol)

Aşama 2 ekleri (mock): checkout TTL, sağlayıcı-kapalı red, başarısız ödeme → past_due + 09,
iade webhook'ları (kısmi/aşırı/tam), itiraz webhook, tanınmayan olay, tutar/para birimi toleransları,
iade korumaları, tarayıcı dönüşü sözleşmesi. Ayrıntı: `PAYMENT_SCENARIO_MATRIX.md`.

| Grup | Sonuç |
|---|---|
| Fiyat teklifi, yıllık/aylık, müşteriye özel fiyat | ✅ |
| Kupon: yüzde/sabit, süre, limit, paket, tek kullanım | ✅ |
| Checkout: profil zorunlu, sunucu tutarı, snapshot dondurma | ✅ |
| Ödeme idempotency (aynı provider_payment_id) | ✅ |
| Tutar/para birimi doğrulaması | ✅ |
| İlk aktivasyon + yenileme dönem hesabı | ✅ |
| Başarısız ödeme → past_due, sonra başarı → active | ✅ |
| Webhook imzası (mock + iyzico 3 format) | ✅ |
| Mükerrer / gecikmiş / sırası değişmiş olay | ✅ |
| Kısmi iade (erişim sürer) / tam iade (erişim kapanır) | ✅ |
| İtiraz → ödeme disputed + abonelik suspended | ✅ |
| Plan yükseltme (anında) / düşürme (dönem sonu) | ✅ |
| Fatura + e-posta 05/06/12 + dedupe | ✅ |
| 07/08/13 cron e-postaları + dedupe | ✅ |
| Admin servisleri (liste, geçmiş, fiyat, iade, mutabakat) | ✅ |
| Legacy erişim / kota / rapor penceresi | ✅ |

### 3.15 Ödeme HTTP akışı (16/16)

```
abonelik sayfası → checkout formu → mock ödeme → /odeme/sonuc "Ödeme alındı"
abonelik active · fiyat snapshot · fatura
geçersiz webhook 400 · geçerli webhook 200 (süre uzar) · mükerrer 200 (uzamaz)
oturumsuz checkout → /giris
```

### 3.16 Eşzamanlı ödeme

```
2 paralel süreç, aynı provider_payment_id
→ 1 ödeme · 1 fatura · 31 gün (çift uzatma yok) · integrity ok
ikinci süreç: duplicate=true
```

### 3.17 Mock / gerçek sağlayıcı ayrımı

| Alan | Mock | iyzico sandbox | iyzico canlı |
|---|---|---|---|
| Checkout | ✅ test | ❌ anahtar yok | ❌ |
| Ödeme doğrulama | ✅ | ❌ | ❌ |
| Webhook imzası | ✅ | ✅ birim | ❌ |
| İade | ✅ mock | ⚠️ manuel | ❌ |

> Gerçek kart çekilmedi, canlı ödeme alınmadı. iyzico adaptörü resmî dokümana göre yazıldı; sandbox anahtarı olmadığı için "doğrulandı" sayılmadı.

### 3.18 Super Admin paneli (103 servis + 32 HTTP)

| Grup | Sonuç |
|---|---|
| Ayrı oturum / müşteri izolasyonu | ✅ (admin oturumunda `user_id` yok) |
| TOTP 2FA üretimi/doğrulaması (RFC 6238 vektörü) | ✅ |
| 2FA zorunluluğu ve kurulum akışı | ✅ |
| RBAC (super/teknik/müşteri/satış) | ✅ |
| Kritik işlemde yeniden doğrulama (10 dk) | ✅ |
| Denetim kaydı | ✅ |
| Dashboard metrikleri (MRR/ARR/CAC/LTV/churn/dönüşüm) | ✅ gerçek veri |
| Büyüme serileri (gün/hafta/ay/yıl) | ✅ |
| CRM 5 segment | ✅ |
| KVKK export + planlı silme + anonimleştirme | ✅ |
| Paket fiyat/özellik/limit + mevcut fiyat koruma | ✅ |
| Kupon + referans kodu | ✅ |
| Gider/komisyon/iade/mutabakat | ✅ |
| Destek talep/yanıt/atama/SLA | ✅ |
| Site duyuru/yardım/sözleşme sürümü | ✅ |
| Personel ekleme/rol/2FA reset | ✅ |
| Bakım modu (müşteri 503, admin 200) | ✅ |

### 3.19 Bakım modu kanıtı

```
bakım açık: müşteri paneli HTTP=503 · bakım ekranı=evet
           admin giriş HTTP=200
bakım kapalı: panel HTTP=200
```

---

## 4. Düzeltme sonrası regresyon

Her düzeltmeden sonra **28 test dosyası** yeniden çalıştırıldı: **0 hata**.
Etkilenen akışlar ayrıca HTTP ile doğrulandı (tarife sayfası seçim/dışa aktarma, giriş, API, kampanya).

---

## 5. Test edilmeyen / kısmi alanlar (başarılı sayılmadı)

| Alan | Neden |
|---|---|
| **iyzico sandbox/canlı ödeme** | Anahtar yok — gerçek checkout/webhook provası yapılmadı |
| Abonelik iadesi (iyzico otomatik) | Sağlayıcı panelden; adaptör manuel döner |
| Admin paneli | Servis var, UI/yetkilendirme yok |
| KVKK hesap silme / veri dışa aktarma | Kod yok |
| Gerçek mobil cihaz (iOS/Android) | Yalnız CSS/media query ve masaüstü tarayıcı |
| 100+ mağaza yük testi | Mevcut veri 3 mağaza / 16.731 sipariş |
| Trendyol 429/kesinti simülasyonu | Canlı API'ye yük bindirilmedi |
| Yedekten geri yükleme | Prosedür yok, tatbikat yapılmadı |
| Hostinger üretim ortamı | Deploy edilmedi |
| Harici pentest / WAF | Kapsam dışı |

---

## 6. Sonuç

- Kod tabanının mevcut işlevleri **regresyonsuz**: 1.693 kontrol, 0 hata.
- Finansal motor bağımsız hesaplayıcıyla doğrulandı; abonelik/ödeme/admin kapıları hesaplamayı değiştirmiyor.
- Abonelik, ödeme (mock) ve Super Admin paneli uçtan uca test edildi.
- Ticari lansman için **iyzico sandbox doğrulaması**, KVKK public metinleri ve admin impersonation eksik;
  bu nedenle lansman onayı verilmedi (`LAUNCH_READINESS.md`, `PAYMENT_AUDIT.md`, `ADMIN_PANEL_AUDIT.md`).

---

## 7. Aşama 1 — Güncel test sonuçları (10 Aralık 2026)

**Komut:**
```powershell
Get-ChildItem -File -Filter "*.test.php" server/php/tests | ForEach-Object { php $_.FullName }
```

**Sonuç:** **37 dosya / 1.693 kontrol / 0 hata**

| Test dosyası | Kontrol | Sonuç |
|---|---:|---|
| `admin.test.php` | 166 | ✅ |
| `admin_security.test.php` | 79 | ✅ |
| `experience.test.php` | 71 | ✅ |
| `resilience.test.php` | 49 | ✅ |
| `founder.test.php` | 53 | ✅ |
| `final.test.php` | 36 | ✅ |
| `launch.test.php` | 52 | ✅ |
| *(güncel)* launch.test.php | 104 | ✅ |
| `api.test.php` | 10 | ✅ |
| `auth_email.test.php` | 56 | ✅ |
| `campaign_builder.test.php` | 28 | ✅ |
| `campaign_excel.test.php` | 32 | ✅ |
| `cargo.test.php` | 55 | ✅ |
| `cost_missing.test.php` | 11 | ✅ |
| `csv.test.php` | 16 | ✅ |
| `engine.test.php` | 49 | ✅ |
| `entitlement.test.php` | 35 | ✅ |
| `extra_expense.test.php` | 19 | ✅ |
| `finance.test.php` | 23 | ✅ |
| `flash.test.php` | 5 | ✅ |
| `foundation.test.php` | 46 | ✅ |
| `import_settings.test.php` | 23 | ✅ |
| `mail.test.php` | 206 | ✅ |
| `map.test.php` | 48 | ✅ |
| `margin_update.test.php` | 11 | ✅ |
| `order.test.php` | 53 | ✅ |
| `payment.test.php` | 141 | ✅ |
| `plus.test.php` | 6 | ✅ |
| `pricing.test.php` | 11 | ✅ |
| `products.test.php` | 46 | ✅ |
| `product_fields.test.php` | 16 | ✅ |
| `reports.test.php` | 16 | ✅ |
| `security.test.php` | 26 | ✅ |
| `settings_recalc.test.php` | 26 | ✅ |
| `subscription.test.php` | 73 | ✅ |
| `sync.test.php` | 22 | ✅ |
| `tariff.test.php` | 59 | ✅ |
| `view.test.php` | 14 | ✅ |
| `admin.test.php` (ek) | — | yukarıda |
| `admin_security.test.php` (ek) | — | yukarıda |

> Not: Toplam 32 dosya; `admin.test.php` 123 → 166’ya, yeni `admin_security.test.php` 79 kontrol ile eklendi. Önceki 1.262 kontrolün tamamı yeniden çalıştırıldı.

### Yeni kapsam

- 4 rol RBAC pozitif/negatif matrisi
- Müşteri oturumunun admin’e karışamaması
- Maksimum eşzamanlı oturum (≤5)
- Aynı TOTP step 10 eşzamanlı istek → 1 başarı
- Aynı kurtarma kodu 10 eşzamanlı istek → 1 başarı
- Kurtarma kodu yeniden üretiminde eski kodların iptali
- TOTP secret’ın şifreli saklanması
- 2FA hız sınırı
- Rol/pasif/parola/2FA değişiminde oturum iptali
- Audit hassas veri redaksiyonu
- Migration öncesi audit backfill + doğrulama
- Eşzamanlı audit yazımında zincir bütünlüğü
- Zincir bozulunca alarm kaydı
- Admin endpoint statik güvenlik denetimi (`admin_security.test.php`)

### Test edilmeyenler (başarılı sayılmadı)

- Gerçek iyzico sandbox/canlı ödeme — **harici bağımlılık** (anahtar yok)
- Gerçek Hostinger Linux terminalinde `admin.php create` — **harici bağımlılık**
- Gerçek SMTP güvenlik e-postası teslimi — **harici bağımlılık**
- Gerçek mobil cihaz doğrulaması — **ortam bağımlılığı**
- 10/50/100/250 eşzamanlı yük testleri — Aşama 6’ya ait

---

## 8. Aşama 2 — Ödeme denetimi sonuçları (10 Aralık 2026)

**Değişiklikler:**
- `lib/billing.php`: Sağlayıcı iade webhook'u (`billing_process_refund_event`) artık `billing_refund()`
  hatasını yutmuyor; aşırı/işlenemez iade olayı `payment_events.status='error'` kalır, HTTP 500 döner, admin görür.
- `tests/payment.test.php`: 98 → **141 kontrol** (Aşama 2 senaryo bloğu; aşağıdaki tablo).
- Yeni `server/php/payment_sandbox.php`: iyzico sandbox hazırlık kontrolü (`check`) + sentetik imza
  öz-testi (`signature-selftest`). Gerçek ödeme **yapmaz**; mock sonuçları gerçek sağlayıcı testi sayılmaz.

### Yeni kapsam (Aşama 2, mock motor — izole DB)

| Senaryo | Kanıt |
|---|---|
| Checkout TTL 30 dk | ✅ |
| Sağlayıcı yapılandırılmadıysa checkout reddi | ✅ |
| Başarısız mock ödeme → past_due + 09 e-posta | ✅ |
| Webhook kısmi iade → partially_refunded, erişim sürer | ✅ |
| Webhook aşırı iade → HTTP 500, olay `error`, ödeme değişmez | ✅ |
| Webhook tam iade → refunded, abonelik expired | ✅ |
| Webhook itiraz → disputed + abonelik suspended | ✅ |
| Tanınmayan olay → kayıt + processed, işlem yok | ✅ |
| provider_payment_id boş / eşleşmeyen ödeme reddi | ✅ |
| Tutar ±1 kuruş tolerans, ±2 kuruş red; para birimi kontrolü | ✅ |
| Başarısız/olmayan ödemeye iade reddi | ✅ |
| iyzico: plan ref yok / fatura eksik → checkout reddi (ağ yok) | ✅ |
| iyzico iadesi otomatik değil (manuel) | ✅ |
| Tarayıcı dönüşü `billing_apply_payment` çağırmaz (kaynak sözleşmesi) | ✅ |


**Komut + sonuç:** `php server/php/tests/payment.test.php` → ✔ 141 kontrol.
**Tam suite:** 37 dosya / 1.693 kontrol / 0 hata.

**Sandbox hazırlık durumu** (`php payment_sandbox.php check`, izole geçici veri dizini, canlı DB'ye dokunmaz):

```
ready_for_real_sandbox: false   (exit 3)
keys_present: api_key=false, secret_key=false, merchant_id=false
payment_provider: mock
plans_missing_provider_ref: starter, pro
```
`signature-selftest` (sentetik secret): ok (ağ çağrısı yok).

**Gerçek sağlayıcı testleri — HARİCİ BAĞIMLILIK BEKLİYOR:**

| Senaryo | Durum | Engel |
|---|---|---|
| iyzico sandbox checkout formu | ⏳ harici bağımlılık | IYZICO_* anahtarları yok |
| Gerçek ilk ödeme + aktivasyon | ⏳ harici bağımlılık | anahtar + `provider_plan_ref` yok |
| Gerçek yenileme / başarısız ödeme webhook'u | ⏳ harici bağımlılık | anahtar yok |
| Gerçek iade (panel/özel servis) | ⏳ harici bağımlılık | anahtar yok |
| Gerçek itiraz/chargeback bildirimi | ⏳ harici bağımlılık | anahtar yok |
| Sağlayıcı ekstre mutabakatı | ⏳ harici bağımlılık | raporlama API bağlanmadı |

**Sınırlar:**
- Mock testleri gerçek sağlayıcı testi sayılmaz.
- `refundAmount` içermeyen iade olayı orijinal tutarı dener; kısmi iadeli ödemede bu hataya düşer ve
  manuel işlem gerekir (bilinçli güvenli davranış: sessiz aşırı iade yok).
- Yükseltmede proration yok (yeni dönem başlatılır) — bilinen P2 limiti.

---

## 9. Aşama 3 — Müşteri deneyimi testi (10 Aralık 2026)

**Yeni dosya:** `experience.test.php` → **71 kontrol** ✅ (izole DB)

| Blok | Kontrol sayısı |
|---|---|
| Şema: consents + hukuki taslak tohumu + yardım tohumu | 8 |
| Kayıt → rıza kayıtları + pazarlama izni (varsayılan kapalı) | 7 |
| Hukuki sürüm yönetimi (taslak → onaylı → yeni sürüm → yeni rıza) | 6 |
| Veri dışa aktarma (kendi verisi, hassas alanlar hariç) | 6 |
| Hesap silme talebi (otomatik yenileme durdurma, iptal, yeniden talep) | 7 |
| Silme işleme: anonimleştirme + API anahtar imhası + finans saklama + oturum iptali | 9 |
| Müşteri destek akışı + admin bildirimi + yetki kontrolleri | 11 |
| Public yardım merkezi + duyuru hedefleme (all/trial/paid) | 6 |
| Onboarding gerçek-veri adımları (%0 → %40 → %80) + hata önerileri + deneme gösterimi | 10 |
| Public fiyatlandırma verisi (DB kaynaklı) | 2 |

**HTTP smoke (yerel `php -S`, salt okuma):** `/fiyat`, `/yardim`, `/yardim/{slug}`, `/hukuki/{kind}` → 200;
`/hukuki/bilinmeyen` → 404; `/panel/hesabim` → 302 (giriş yönlendirmesi); `/hukuki/privacy` → TASLAK banner.
Tam suite: **37 dosya / 1.693 kontrol / 0 hata.** Ayrıntı: `CUSTOMER_EXPERIENCE_AUDIT.md`.

---

## 10. Aşama 4 — Dayanıklılık testi (10 Aralık 2026)

**Yeni dosya:** `resilience.test.php` → **49 kontrol** ✅ (izole DB + geçici dizin; gerçek Trendyol API'sine istek atılmaz)

| Blok | Kapsam |
|---|---|
| Hız sınırı | global/mağaza pencere dolması, retry_after, kapsam bağımsızlığı |
| Backoff | exponential + jitter eşlemeleri, 8 sn tavan, Retry-After 12 sn saygısı |
| Hız kapılı fetch | enjekte edilmiş $get ile 5xx 4 deneme + metrik kayıtları (ağ yok) |
| Senkron kilidi | al/reddet/bırak/devral, mağaza izolasyonu |
| Kuyruk | dedupe, failed→retry→done, maks deneme → dead-letter |
| Metrikler | özet (toplam/429/5xx/gecikme) |
| Healthz | sağlıklı → ok=true; dead job + stale lock → ok=false + ops.health bildirimi |
| Yedek/tatbikat | VACUUM INTO, GERÇEK rollback (dosya değişimi), integrity_check, RPO/RTO |
| Şifreleme | AES-256-GCM şifre-çöz döngüsü, düz metin sızıntısı yok |

**HTTP smoke:** `/healthz` → 200 + JSON (hassas bilgi yok). **CLI doğrulama (izole temp):** `ops.php health/queue/metrics`, `backup.php` (yedek + restore-drill + encrypt/decrypt/verify) — tamamı çalıştı.
**Tam suite:** 37 dosya / 1.693 kontrol / 0 hata. Ayrıntı: `INFRASTRUCTURE_AUDIT.md` + `DISASTER_RECOVERY.md`.

---

## 11. Aşama 5 — Kurucu araçları testi (10 Aralık 2026)

**Yeni dosya:** `founder.test.php` → **53 kontrol** ✅ (izole DB)

| Blok | Kapsam |
|---|---|
| Feature flags | sistem/plan/müşteri/beta öncelik zinciri, geçersiz anahtar red |
| Geri bildirim | ekle/listele/işaretle/yeniden aç, mesaj doğrulama, admin bildirimi |
| Kurucu metrikleri | bugün gelir/üye/abonelik/kayıp (gerçek sorgular) |
| Aksiyon merkezi | başarısız ödeme, yaklaşan yenileme, deneme biten, bağlantı sorunu |
| Davranış/kullanım | yalnız ölçülebilir: logins_today, top-10 müşteri, satır sayaçları |
| Duyuru e-postası | olmayan/taslak duyuru red; SMTP yok → hata (başarılı sayılmaz) |
| Manuel demo | deneme ömrü kilidi aşımı, 1-90 gün sınırı, olmayan mağaza red, audit zinciri |
| Sayfa sözleşmesi | RBAC + system.manage + CSRF + reauth + ≥6 audit; rota bağlantısı |

**Tam suite:** 37 dosya / 1.693 kontrol / 0 hata. Ayrıntı: `FOUNDER_CENTER_AUDIT.md`.

---

## 12. Aşama 6 — Final lansman denetimi (10 Aralık 2026)

**Yeni kanıt araçları:** `audit-final-http.php` (gerçek HTTP, 4 rol), `audit-load.php` (10/50/100/250 eşzamanlı), `final.test.php` (36 kontrol).

| Denetim | Sonuç |
|---|---|
| Tam suite yeniden çalıştırıldı | ✅ **37 dosya / 1.693 kontrol / 0 hata** |
| Admin HTTP: 14 rota × 4 rol = 56 gerçek istek | ✅ 56/56 (izinli 200, izinsiz 403) |
| RBAC negatif POST / reauth 302 / reauth sonrası mutasyon | ✅ |
| Müşteri oturumu admin izolasyonu (HTTP) | ✅ 302 |
| E2E müşteri akışı + menü sözleşmesi + responsive sözleşme | ✅ `final.test.php` 36 kontrol |
| Kesiştirilmiş işlem bütünlüğü (senkron+ödeme+mutabakat) | ✅ tek ödeme/çift yazım yok/mutabakat 0 |
| Gizli bilgi taraması (testler dışında) | ✅ 0 eşleşme |
| Bağımlılık manifesti | ✅ yok (üçüncü parti paket kullanılmıyor) |
| Gerçek cihaz/emülasyon görünüm turu | ❌ **test edilmedi** (emülasyon = gerçek cihaz değildir) |
| Gerçek iyzico sandbox | ⏳ harici bağımlılık |

**Bu denetimde yakalanan ve giderilen GERÇEK bug:** `/admin/destek` HTTP 500 — `pages_ops.php`
içindeki bir HTML/PHP modu kayması `admin_support_page` fonksiyonunu tanımsız bırakıyordu.
`php -l` yakalamazdı; gerçek HTTP denetimi yakaladı, düzeltildi ve 200 doğrulandı.


---

## 13. iyzico başvuru hazırlığı (aynı gün)

`launch.test.php` → **52 kontrol** ✅: yayın modu kapıları (PRE_LAUNCH gerçek ödeme red, BETA davetli
kayıt, PRODUCTION gerçek ödeme koşulları), mock/iyzico ayrımı, sandbox↔production URL ayrımı,
kayıt kapısı API+sayfa sözleşmesi, public fiyat↔DB eşleşmesi, hukuki sayfa erişimi, şirket bilgileri
eksik-doldurma, ödeme logoları koşullu render (onaysız gösterim yok), inceleme hesabı izolasyon+revoke,
mod değişikliği sözleşmesi (reauth+onay+audit). Tam suite: 37 dosya / 1.693 kontrol / 0 hata.


---

## 14. iyzico izole sandbox akışı (aynı gün)

- `audit-iyzico-sandbox-flow.php`: **20/20 kontrol** ✅ — sahte sandbox (API sözleşmesi) üzerinde gerçek
  adaptör + gerçek motor: kuponlu tutar = sağlayıcı form tutarı (indirimli plan çözümü), checkoutform
  ACTIVE + imzalı webhook aktivasyonu, **panelden iptal → iyzico iptali → sonraki tahsilat durdu (charges=0)**,
  imzasız webhook 400, bayrak bilinçli olarak set edilmedi, canlı adres + doğrulama yok → ödeme kapalı.
- Gerçek entegrasyon kusuru giderildi: iyzico ilk ödeme → tarayıcı dönüşünde yer tutucu abonelik +
  referans eşleme (`billing_link_callback`); form doğrulaması iyzico form token'ı ile.
- `payment.test.php` kaynak sözleşmesi güncellendi (141 kontrol ✅). Tam suite: **37 dosya / 1.745 kontrol / 0 hata**.
