# covisca — Ödeme Senaryo Matrisi (Aşama 2)

**Tarih:** 10 Aralık 2026
**Kapsam:** `lib/billing.php`, `lib/payment*.php`, `lib/payment_admin.php`, `app/pages/checkout.php`, `/webhook/odeme`
**Yöntem:** Mock sağlayıcı + `sqlite::memory:` izole DB (`tests/payment.test.php`) ve kaynak/araç düzeyi kontroller (`payment_sandbox.php`)
**Ayırım kuralı:** Mock testleri **gerçek sağlayıcı testi sayılmaz**. iyzico anahtarları ve plan `provider_plan_ref`
değerleri mevcut olmadığı için tüm gerçek sağlayıcı senaryoları **⏳ harici bağımlılık bekliyor** durumundadır.

---

## 1. Motor senaryoları (mock sağlayıcı — kanıtlı)

| # | Senaryo | Beklenen davranış | Durum | Kanıt |
|---|---|---|---|---|
| 1 | Aylık/yıllık fiyat teklifi | 499.90 / 4999 snapshot | ✅ | `payment.test.php` |
| 2 | Kupon (yüzde/sabit/süre/limit/paket uyumu/tek kullanım) | red veya indirim | ✅ | `payment.test.php` |
| 3 | Müşteriye özel fiyat | quote ve checkout'a yansır, idempotent | ✅ | `payment.test.php` |
| 4 | Fatura profili doğrulaması | 11 haneli TCKN, zorunlu alanlar | ✅ | `payment.test.php` |
| 5 | Checkout TTL | `expires_at` ≈ oluşturma + 1800 sn | ✅ | Aşama 2 bloğu |
| 6 | Yabancı mağazaya checkout | red | ✅ | `payment.test.php` |
| 7 | Aktif/past_due abonelikte yeni checkout | red ("paket değişikliği kullanın") | ✅ | `payment.test.php` |
| 8 | Sağlayıcı yapılandırılmadıysa checkout | red (`payment_ready()` = false) | ✅ | Aşama 2 bloğu |
| 9 | İlk ödeme aktivasyonu | abonelik `active`, fiyat dondurulur, fatura + 05/06/12 e-posta | ✅ | `payment.test.php` |
| 10 | Aynı `provider_payment_id` ikinci kez | `duplicate`, süre uzamaz, tek kayıt | ✅ | `payment.test.php` |
| 11 | Yenileme webhook (başarı) | dönem uzar, `renewal` kaydı | ✅ | `payment.test.php` |
| 12 | Webhook replay (aynı event_id) | `duplicate`, uzatma yok, tek event | ✅ | `payment.test.php` |
| 13 | Geçersiz imza | HTTP 400, işlem yok | ✅ | `payment.test.php` |
| 14 | Tutar uyuşmazlığı (±2 kuruş) | red, abonelik değişmez | ✅ | `payment.test.php` + Aşama 2 |
| 15 | Para birimi uyuşmazlığı / harf duyarsızlığı | red / kabul | ✅ | Aşama 2 bloğu |
| 16 | Geç gelen başarısızlık (başarıdan sonra) | yok sayılır, `active` kalır | ✅ | `payment.test.php` |
| 17 | Sıra değişmiş: başarısız → başarılı | `past_due` → `active`, tek ödeme | ✅ | `payment.test.php` |
| 18 | Eşleşmeyen (unmatched) olay + retry | bekler, sonra işlenir | ✅ | `payment.test.php` |
| 19 | Başarısız mock ödeme | `past_due` + 09 e-posta | ✅ | Aşama 2 bloğu |
| 20 | Webhook kısmi iade | `partially_refunded`, erişim sürer | ✅ | Aşama 2 bloğu |
| 21 | Webhook aşırı iade | HTTP 500, olay `error`, ödeme/abonelik değişmez | ✅ | Aşama 2 bloğu |
| 22 | Webhook tam iade | `refunded`, abonelik `expired` | ✅ | Aşama 2 bloğu |
| 23 | Sıfır / başarısız / olmayan ödemeye iade | red | ✅ | Aşama 2 bloğu |
| 24 | Webhook itiraz/chargeback | `disputed` + abonelik `suspended` | ✅ | Aşama 2 bloğu |
| 25 | Tanınmayan olay | kayıt tutulur, `processed`, işlem yok | ✅ | Aşama 2 bloğu |
| 26 | Boş `provider_payment_id` / eşleşmeyen uygulama | red / `unmatched` | ✅ | Aşama 2 bloğu |
| 27 | Plan yükseltme | hemen, yeni dönem, audit | ✅ | `payment.test.php` |
| 28 | Plan düşürme | dönem sonunda `billing_cron` ile uygulanır | ✅ | `payment.test.php` |
| 29 | Fiyat değişikliği mevcut aboneyi etkilemez | snapshot korunur | ✅ | `payment.test.php` |
| 30 | Tarayıcı dönüşü (`/odeme/sonuc`) | yalnız abonelik ref eşler, süre uzatmaz, `billing_apply_payment` çağırmaz | ✅ | kaynak sözleşmesi + `payment.test.php` |
| 31 | Deneme bitiş / yenileme / bitiş e-postaları + dedupe | tek sefer | ✅ | `payment.test.php` |
| 32 | Mutabakat (fatura/iade tutarlılığı) | eksik fatura yakalanır | ✅ | `payment.test.php` |
| 33 | iyzico imza algoritması (abonelik/HPP/direkt, sentetik secret) | geçerli/red | ✅ | `payment.test.php` (ağ yok) |
| 34 | iyzico ön koşullar (plan ref yok, fatura eksik, manuel iade) | ağa çıkmadan red | ✅ | Aşama 2 bloğu |

**Toplam kanıt:** `php server/php/tests/payment.test.php` → ✔ **141 kontrol** (mock motor, izole DB).

---

## 2. Gerçek sağlayıcı senaryoları (iyzico) — HEPSİ BEKLİYOR

Ön koşullar (mevcut engel): `IYZICO_API_KEY` / `IYZICO_SECRET_KEY` / `IYZICO_MERCHANT_ID` yok;
`plans.provider_plan_ref` boş (starter, pro); `PAYMENT_PROVIDER=mock`.

| # | Senaryo | Durum | Engel |
|---|---|---|---|
| R1 | Sandbox checkout formu oluşturma (barındırılan) | ⏳ harici bağımlılık | anahtarlar |
| R2 | Sandbox kartla ilk ödeme → abonelik aktif + fiyat snapshot | ⏳ harici bağımlılık | anahtarlar + plan ref |
| R3 | Gerçek webhook: `subscription.order.success` → dönem uzar | ⏳ harici bağımlılık | anahtarlar |
| R4 | Gerçek webhook: yenileme başarısız → `past_due` | ⏳ harici bağımlılık | anahtarlar |
| R5 | İptal/plan değişikliği iyzico tarafında | ⏳ harici bağımlılık | anahtarlar |
| R6 | Panel/özel servis iade → `refunds` + ödeme durumu | ⏳ harici bağımlılık | anahtarlar |
| R7 | İtiraz/chargeback bildirimi | ⏳ harici bağımlılık | anahtarlar |
| R8 | Sağlayıcı ekstre mutabakatı (raporlama API) | ⏳ harici bağımlılık | API entegrasyonu |
| R9 | Sandbox'tan canlıya geçiş (URL değişimi + anahtar rotasyonu) | ⏳ harici bağımlılık | üretim anahtarları |

---

## 3. Sandbox hazırlık aracı

```
php server/php/payment_sandbox.php check
php server/php/payment_sandbox.php signature-selftest
```

- `check`: anahtar/sandbox URL/sağlayıcı/plan referans durumu JSON rapor; hazır değilse **exit 3**.
  İzole çalıştırmak için `COVISCA_DATA_DIR` geçici dizine ayarlanabilir; canlı DB'ye dokunmaz, ödeme yapmaz.
- `signature-selftest`: yapılandırılmış secret ile sentetik imza doğrulaması; ağ çağrısı **yok**.
- Son ölçüm (10 Aralık 2026, izole geçici dizin): `ready_for_real_sandbox=false` (exit 3),
  anahtarlar yok, `plans_missing_provider_ref=[starter, pro]`; `signature-selftest` sentetik secret ile `ok`.

---

## 4. Aşama 2'de giderilen kusur

| Kusur | Etki | Düzeltme | Kanıt |
|---|---|---|---|
| `billing_process_refund_event()` iade hatasını yutuyordu | Aşırı iade olayı sessizce `processed` | Hata durumunda olay `error` kalır + HTTP 500; ödeme/abonelik değişmez | `evt-refund-over` senaryosu |

---

## 5. Bilinen sınırlar

1. Mock akışı gerçek sağlayıcı davranışını (ağ, 3DS/fraud, iyzico paneli) kapsamaz.
2. `refundAmount` içermeyen iade olayı orijinal tutarı dener; kısmi iadeli ödemede hataya düşer → manuel işlem gerekir (güvenli davranış).
3. iyzico abonelik iadesi otomatik değildir; `pending_manual` kaydı panelden tamamlanır.
4. Yükseltmede oransal faturalandırma (proration) yok; yükseltme yeni dönem başlatır.
5. Gerçek HTTP/tarayıcı otomasyonu (E2E) bu matriste yok; kanıt işlev/DB düzeyindedir.
