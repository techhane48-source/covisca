# covisca — Ödeme Altyapısı Denetimi

**Tarih:** 10 Aralık 2026
**Kapsam:** `lib/payment*.php`, `lib/billing.php`, `lib/payment_admin.php`, `app/pages/checkout.php`, `/webhook/odeme`, `billing.php` (CLI)
**Sağlayıcı:** iyzico adaptörü (sandbox'a hazır) + mock sağlayıcı · mimari sağlayıcıdan bağımsız
**Durum:** Çekirdek tamam · **canlı iyzico anahtarları olmadığı için gerçek sağlayıcı testi yapılmadı**

---

## 1. Mimari

```
Kullanıcı ──► /panel/abonelik/satin-al
                 │  (sunucu fiyat/kupon/snapshot hesaplar)
                 ▼
        payment_checkouts  ──► CoviscaPaymentProvider::createCheckout()
                 │                    │
                 │                    ├── Mock  → /odeme/mock (sandbox form)
                 │                    └── iyzico→ barındırılan checkout HTML
                 ▼
        /odeme/sonuc  (yalnız SUNUCU doğrulaması; süre uzatılmaz)
                 │
   iyzico webhook ──► /webhook/odeme ──► imza doğrula ──► payment_events (UNIQUE)
                                                              │
                                                              ▼
                                              billing_apply_payment()
                                              (BEGIN IMMEDIATE + UNIQUE provider_payment_id)
                                                              │
                        payments · subscriptions · invoices · e-posta (05/06/12)
```

**Temel ilke:** Abonelik süresi **yalnızca** `billing_apply_payment()` içinde uzar. Tarayıcıdan gelen
"başarılı" parametresi tek başına yetki vermez; iyzico akışında dönüş sayfası sadece abonelik
referansını eşler, süre webhook ile uzar.

### Sağlayıcı arayüzü
`CoviscaPaymentProvider`: `createCheckout`, `verifyPayment`, `refund`, `verifyWebhook`.
Bugün `MockPaymentProvider` ve `IyzicoPaymentProvider`; PayTR eklemek için tek dosya + `PAYMENT_PROVIDER` değişkeni yeterli.

---

## 2. Veritabanı (additive migration, mevcut veri korunur)

| Tablo | Amaç |
|---|---|
| `payment_checkouts` | Sunucu tarafı fiyat/snapshot, kupon, durum, sağlayıcı token'ı |
| `payments` | Her işlem; `provider_payment_id` **UNIQUE** (idempotency), fiyat/sözleşme snapshot'ı |
| `payment_events` | Değişmez webhook/iç olay defteri; `(provider,event_id)` UNIQUE |
| `refunds` / `disputes` | Tam/kısmi iade, itiraz (chargeback) kayıtları |
| `invoices` | Ödeme başına tek fatura (`payment_id UNIQUE`, `number UNIQUE`) |
| `coupons` / `coupon_redemptions` | Kupon + kullanıcı başına tek kullanım |
| `customer_prices` | Müşteriye özel kalıcı fiyat |
| `payment_profiles` | Fatura bilgileri (TCKN/telefon/adres) — **kart bilgisi yok** |
| `billing_audit` | Admin işlemleri (fiyat, iade, plan, kupon) değişmez denetim |
| `reconciliation_runs` | Mutabakat çalışmaları |

`subscriptions` ek kolonları: `billing_period`, `price_snapshot`, `currency`, `contract_version`,
`provider_subscription_ref`, `pending_plan_id`, `pending_billing_period`.

**Kart verisi:** Hiçbir tabloda kart alanı yok; test bunu doğrular (`payments` içinde `%card%` kolonu yok).

---

## 3. İş kuralları ve durum yönetimi

| Kural | Uygulama |
|---|---|
| Aylık / yıllık | `plans.price_monthly` / `price_yearly`, `billing_period` |
| Otomatik yenileme | iyzico `subscription.order.success` webhook'u → dönem uzatma |
| Abonelik başına tek mağaza | `subscriptions.integration_id UNIQUE` |
| Mağaza başına ayrı geçmiş | `payments.integration_id`, mağaza filtresi |
| Başarılı/başarısız ödeme | `payments.status`, abonelik `active`/`past_due` |
| Bekleme / iptal | `payment_checkouts.status=pending/failed`, `cancel_at_period_end` |
| Tam/kısmi iade | `refunds`; tam iade erişimi kapatır, kısmi etkilemez |
| Paket yükseltme | anında, yeni dönem, fiyat snapshot'ı güncellenir |
| Paket düşürme | dönem sonunda (`pending_plan_id`), `billing_cron` uygular |
| Kupon / özel fiyat | `billing_quote`; sunucu hesaplar, istemci tutar göndermez |
| Faturalandırma | `invoices` + 12-fatura-hazir e-postası |
| İptal eden müşteri | dönem sonuna kadar erişir (iade/askı yoksa) |
| Fiyat değişikliği | **mevcut sözleşmeyi değiştirmez**; yalnız yeni satın alımlar etkilenir |
| Ücretsiz deneme | kart istemez; mevcut 7 gün deneme akışı korunur |

Durum geçişleri `lib/subscription.php` `SUB_TRANSITIONS` matrisine tabidir; her geçiş
`subscription_events`'e yazılır.

---

## 4. Güvenlik

| Kontrol | Durum | Kanıt |
|---|---|---|
| Kart bilgisi Covisca'da saklanmaz | ✅ | Şema testi (`%card%` kolonu yok), barındırılan form |
| Sağlayıcı anahtarları env'de | ✅ | `IYZICO_*` yalnız `server/.env`; git dışı |
| Webhook imzası | ✅ | iyzico `X-IYZ-SIGNATURE-V3` (abonelik/HPP/direkt) + mock HMAC |
| Webhook idempotency | ✅ | `payment_events(provider,event_id)` UNIQUE + duplicate 200 |
| Ödeme idempotency | ✅ | `payments.provider_payment_id` UNIQUE; ikinci çağrı süre uzatmaz |
| Transaction güvenliği | ✅ | `BEGIN IMMEDIATE` + yarış kontrolü; testte 2 paralel → 1 kayıt |
| Aynı ödeme iki kez süre uzatmaz | ✅ | Mükerrer ödeme ve webhook testleri |
| Tarayıcıdan aktivasyon | ✅ | Dönüş sayfası süre uzatmaz; iyzico'da webhook şart |
| Tutar/para birimi doğrulaması | ✅ | Snapshot ile karşılaştırma; yanlış tutar/para birimi reddi |
| Sırası değişmiş/gecikmiş olay | ✅ | `payment_events`, `unmatched` + retry; geç hata yok sayılır |
| Değiştirilemez kayıt | ⚠️ | `payment_events`/`billing_audit` append-only; `payments.status` alanı güncellenebilir ama her değişiklik olay/denetim izi bırakır |
| Mutabakat | ⚠️ | Yerel mutabakat (işlem↔fatura↔iade) çalışıyor; iyzico ekstre API karşılaştırması canlı anahtar bekliyor |
| Webhook erişimi | ✅ | İmza zorunlu; oturum gerekmez; 400/200 |

---

## 5. E-posta bağlantısı (kalan 7 şablon)

| Şablon | Olay | Dedupe anahtarı |
|---|---|---|
| 05 abonelik aktif | İlk başarılı ödeme | `sub-active:<sub>:<period_end>` |
| 06 ödeme onayı | Her başarılı ödeme | `pay-ok:<payment_id>` |
| 07 yenileme hatırlatma | Dönem bitiminden 3 gün önce | `renew-warn:<sub>:<period_end>` |
| 08 deneme bitişi | Deneme bitiminden 24 saat önce | `trial-warn:<sub>` |
| 09 ödeme başarısız | Başarısız yenileme/ödeme | `pay-fail:<uid>:<gün>:<ref>` |
| 12 fatura hazır | Fatura oluştuğunda | `invoice:<invoice_id>` |
| 13 abonelik bitişi | `expired`/`canceled` | `sub-end:<sub>:<period_end>` |

Tümü mevcut kuyruk üzerinden gider; mükerrer gönderim dedupe anahtarıyla engellenir (test edildi).

---

## 6. Test sonuçları

| Test | Sonuç |
|---|---|
| `tests/payment.test.php` | **141 kontrol** (Aşama 2 ekleri dahil) (fiyat, kupon, checkout, idempotency, yenileme, iade, itiraz, plan, e-posta, imza, admin, mutabakat, legacy) |
| Ödeme HTTP akışı | **16/16** (form → mock ödeme → sonuç → webhook → mükerrer) |
| Eşzamanlı ödeme | 2 paralel süreç → **1 ödeme, 1 fatura, 31 gün** (çift uzatma yok) |
| Webhook imzası | mock HMAC + iyzico abonelik/HPP/direkt formülleri (birim, ağ yok) |
| Toplam suite | **1.139 kontrol / 30 dosya / 0 hata** |
| Legacy | 3 mevcut müşteri erişimi korunuyor; fiyat snapshot'ı boş legacy'de erişim çalışıyor |

### Mock vs gerçek sağlayıcı

| Alan | Mock | iyzico sandbox | iyzico canlı |
|---|---|---|---|
| Checkout oluşturma | ✅ test | ❌ anahtar yok | ❌ |
| Ödeme doğrulama | ✅ | ❌ | ❌ |
| Webhook imzası | ✅ | ✅ algoritma birim testi | ❌ |
| İade | ✅ (mock) | ⚠️ panelden (adaptör "manuel" döner) | ❌ |
| Mutabakat | ✅ yerel | ❌ ekstre API yok | ❌ |

> **Canlı ödeme alınmadı.** Gerçek kart çekilmedi; testler mock sağlayıcı ve imza birim testleriyle sınırlı.
> iyzico adaptörü resmî uçlara göre yazıldı ancak **sandbox anahtarlarıyla doğrulanmadı**; bu nedenle
> "canlıya hazır" sayılmaz.

---

## 7. Admin servis katmanı (UI sonraki adım)

`lib/payment_admin.php`:
- `admin_payments_list` / `admin_customer_history` (abonelik + ödeme + olay + denetim)
- `admin_refund` (tam/kısmi, sağlayıcı + denetim)
- `admin_plan_price_update`, `admin_plan_feature_set`, `admin_plan_limit_set`
- `admin_customer_price_set`, `admin_coupon_save`
- `admin_plan_provider_ref` (iyzico plan eşleme)
- `admin_subscription_status` (askı/aktif/iptal)
- `admin_reconcile`

**Not:** Bu fonksiyonlar HTTP'ye açılmadı; admin oturumu/yetkilendirmesi olmadan çağrılmamalı.
Admin paneli bir sonraki adımdır.

---

## 8. Bilinen sınırlar / açık işler

| # | Konu | Önem | Not |
|---|---|---|---|
| 1 | iyzico sandbox/canlı doğrulama | **P0** | Anahtarlar yok; adaptör canlı test edilmedi |
| 2 | iyzico abonelik iadesi otomatik değil | P1 | Adaptör `pending_manual` döner; panelden tamamlanır |
| 3 | Admin paneli UI + yetkilendirme | P1 | Servisler hazır, ekran yok |
| 4 | Yükseltmede oransal (proration) yok | P2 | Yükseltme yeni dönem başlatır; düşürme dönem sonu |
| 5 | Çok mağaza veri izolasyonu | P2 | Abonelik/ödeme mağaza bazlı; ürün/sipariş verisi kullanıcı bazlı (önceki rapor) |
| 6 | Sağlayıcı ekstre mutabakatı | P2 | iyzico raporlama API'si bağlanınca genişletilecek |
| 7 | KVKK / hesap silme | P1 | Önceki rapordan devam |
| 8 | 3DS/SCA ve fraud kuralları | P2 | iyzico barındırılan formda sağlayıcı yönetir |

---

## 9. Sonuç

- Ödeme mimarisi **sağlayıcıdan bağımsız**, kart verisi tutmuyor, imza + idempotency + transaction
  güvenliği test edildi.
- Abonelik yaşam döngüsü (ilk ödeme, yenileme, başarısız ödeme, iade, itiraz, plan değişimi) uçtan uca çalışıyor.
- **Canlı lansman için tek zorunlu adım:** iyzico sandbox anahtarlarıyla uçtan uca doğrulama
  (checkout → webhook → iade) ve admin paneli.

---

## 10. Aşama 2 — Ödeme denetimi kapanışı (10 Aralık 2026)

### 10.1 Bulunan ve giderilen kusur

- **Kusur:** `billing_process_refund_event()` sağlayıcı iade webhook'unda `billing_refund()` sonucunu
  yok sayıyordu; kalan tutardan büyük (aşırı) iade olayı **sessizce `processed`** işaretleniyordu ve
  hiçbir yerde görünmüyordu.
- **Düzeltme:** Hata durumunda olay `payment_events.status='error'` kalır, HTTP 500 döner, ödeme ve
  abonelik durumu değişmez. Kanıt: `evt-refund-over` senaryosu (HTTP 500 + durum `error` + ödeme
  `partially_refunded` kalır).

### 10.2 Yeni senaryo kapsamı (`tests/payment.test.php`: 98 → 141)

Checkout TTL; sağlayıcı-kapalı red; başarısız mock ödeme → `past_due` + 09 e-posta; webhook iade
(kısmi → erişim sürer, tam → abonelik `expired`); aşırı iade red; itiraz webhook → `disputed` +
`suspended`; tanınmayan olay; `provider_payment_id` boş/eşleşmeyen ödeme reddi; tutar ±1 kuruş
tolerans / ±2 kuruş red; para birimi harf-duyarsızlık ve uyuşmazlık red; başarısız/olmayan ödemeye
iade reddi; iyzico ön koşulları (plan ref, fatura, manuel iade — ağ çağrısı yok); tarayıcı dönüşünün
`billing_apply_payment` çağırmadığının kaynak sözleşmesi.

### 10.3 Sandbox hazırlık aracı

`server/php/payment_sandbox.php`:
- `check` → anahtar, sandbox URL, `PAYMENT_PROVIDER`, plan `provider_plan_ref` raporu; hazır değilse
  exit 3. İzole geçici `COVISCA_DATA_DIR` ile çalıştırılabilir; canlı DB'ye dokunmaz, ödeme yapmaz.
- `signature-selftest` → yapılandırılmış secret ile sentetik webhook imza doğrulaması (ağ çağrısı yok).

### 10.4 Gerçek sağlayıcı doğrulaması — harici bağımlılık bekliyor

Engeller: IYZICO_API_KEY / IYZICO_SECRET_KEY / IYZICO_MERCHANT_ID yok; `plans.provider_plan_ref`
boş (starter, pro); `PAYMENT_PROVIDER=mock`. Anahtarlar geldiğinde yapılacaklar:
1. iyzico panelinde abonelik planları oluştur; referansları admin panelinden `provider_plan_ref`'e yaz.
2. `PAYMENT_PROVIDER=iyzico`, `IYZICO_BASE_URL=https://sandbox-api.iyzipay.com`.
3. Sandbox kartla ilk ödeme → abonelik aktif + fiyat snapshot doğrulaması.
4. Sandbox'ta yenileme/başarısız ödeme webhook provası → `payment_events` akışı.
5. Panel iade → `refunds` + ödeme durumu; itiraz bildirimi provası.
6. Ekstre mutabakatı (raporlama API) bağlanınca genişletilecek.

### 10.5 Bilinen kalan riskler

| # | Konu | Not |
|---|---|---|
| 1 | Gerçek sandbox/canlı test | P0 — anahtar/ref bekliyor |
| 2 | `refundAmount`'sız iade olayı | Kısmi iadeli ödemede hata → manuel işlem (güvenli) |
| 3 | iyzico iadesi otomatik değil | Panel/özel servis; `pending_manual` |
| 4 | Yükseltmede proration yok | Yeni dönem başlatılır; P2 |
| 5 | Sağlayıcı ekstre mutabakatı | Raporlama API bağlanınca |
