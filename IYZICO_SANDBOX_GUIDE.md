# covisca — iyzico Sandbox Rehberi

**Kural:** Sandbox ve production **kesin olarak ayrıdır**. Farklı hesaplar, farklı anahtarlar,
farklı plan referansları, farklı `.env`. Production anahtarları asla sandbox'a (ve tersine) girilmez.

---

## 1. Sizin yapacaklarınız (adım adım)

### 1.1 Sandbox hesabı açın
1. https://sandbox-merchant.iyzipay.com/auth/register → kayıt ol (gerçek şirket belgesi gerekmez; sandbox bağımsızdır).
2. E-posta doğrulamasını tamamlayın.

### 1.2 Abonelik ürününü sandbox'ta etkinleştirin
1. Sandbox merchant paneline giriş yapın.
2. **Eklentiler** bölümünden **Abonelik Yönetimi**'ni etkinleştirin.
   (Üretimde: İlk 3 ay ücretsiz, sonrası 199 TL/ay — resmî dokümantasyon; sandbox'ta ücretlendirme olmaz.)
3. Abonelik eklentisi ayrı bir üründür: **kart saklama** eklentisini almaya gerek yoktur (docs.iyzico.com/urunler/abonelik).

### 1.3 Sandbox'ta abonelik planları oluşturun (iyzico paneli → Abonelik → Ürün/Planlar)
| Plan | İsim (örnek) | Periyot | Fiyat | Deneme |
|---|---|---|---|---|
| Starter aylık | covisca-starter-m | 1 ay | 499,90 TL | — |
| Starter yıllık | covisca-starter-y | 1 yıl | 4.999 TL | — |
| Pro aylık | covisca-pro-m | 1 ay | 999,90 TL | — |
| Pro yıllık | covisca-pro-y | 1 yıl | 9.999 TL | — |

> Plan fiyataları `/fiyat` sayfasındaki DB değerleriyle **birebir aynı** olmalı; iyzico aboneliği
> sağlayıcı taraf fiyatıyla işler, tutar uyuşmazlığı uygulama tarafında reddedilir.

### 1.4 Bize iletmeniz gereken bilgiler (güvenli kanalla)
**Panel referansları (gizli değil):**
- [ ] 4 planın `pricingPlanReferenceCode` değerleri (örn. `b0c8b3a1-...`)

**Sandbox API kimlik bilgileri (gizli):**
- [ ] `IYZICO_API_KEY` (sandbox)
- [ ] `IYZICO_SECRET_KEY` (sandbox)
- [ ] `IYZICO_MERCHANT_ID` (sandbox)

> ⚠️ Bu değerleri GitHub'a, kaynak koda, e-posta ekinde düz metin olarak GİRMEYİN. Sunucuda
> SSH ile `server/.env` dosyasına girin veya güvenli parola paylaşım aracı kullanın. Bu repo yalnızca
> `.env.example` şablonu içerir; gerçek değerler git dışıdır.

---

## 2. Bizim yapacaklarımız (kod tarafı — sandbox anahtarları geldiğinde)

1. `.env` (sunucuda, git dışı):
```
PAYMENT_PROVIDER=iyzico
IYZICO_BASE_URL=https://sandbox-api.iyzipay.com
IYZICO_API_KEY=<sandbox>
IYZICO_SECRET_KEY=<sandbox>
IYZICO_MERCHANT_ID=<sandbox>
```
2. `plans.provider_plan_ref` güncelleme: admin panel `/admin/paketler` → her pakete referans kodu.
3. Hazırlık kontrolü: `php server/php/payment_sandbox.php check` → `ready_for_real_sandbox: true` beklenir.
4. Webhook adresini iyzico sandbox paneline girin: `https://<domain>/webhook/odeme` (POST).

---

## 3. Sandbox'ta doğrulanacak senaryolar (sıra ile)

| # | Senaryo | Nasıl | Beklenen sonuç |
|---|---|---|---|
| 1 | Sandbox bağlantı kontrolü | `payment_sandbox.php check` | ready=true, sandbox URL |
| 2 | İmza öz-test | `payment_sandbox.php signature-selftest` | ok (ağ yok) |
| 3 | Aylık abonelik satın alma | Test kullanıcı → `/panel/abonelik/satin-al` → iyzico sandbox formu | checkout formu + `payment_checkouts` kaydı |
| 4 | Yıllık abonelik satın alma | aynı (yıllık) | aynı |
| 5 | Başarılı ödeme | Sandbox test kartı | `subscriptions.status=active`, fiyat snapshot, fatura |
| 6 | Başarısız ödeme | Reddedilen kart / form iptal | checkout failed; abonelik yok |
| 7 | Abonelik yenileme | İyzico panelinden veya zaman geçişi + webhook | `subscription.order.success` → dönem uzar, tek ödeme |
| 8 | Abonelik iptali | İyzico paneli | webhook event kaydı; dönem sonuna kadar erişim |
| 9 | Tam iade | İyzico panelinden iade | `refunds` + `refunded` + abonelik `expired` |
| 10 | Kısmi iade | Kısmi tutar | `partially_refunded` + erişim sürer |
| 11 | Webhook imza doğrulaması | Geçerli/bozuk imzalı istek | geçerli işlenir; bozuk 400 |
| 12 | Mükerrer webhook | Aynı event_id 2 kez | ikincisi `duplicate`, süre uzamaz |
| 13 | Paket aktivasyonu | Ödeme sonrası panel abonelik ekranı | doğru paket + dönem bitişi |
| 14 | Abonelik başına tek mağaza | İkinci checkout aynı mağaza | "zaten aktif abonelik var" red |
| 15 | Kupon/özel fiyat | Kuponlu checkout | indirimli snapshot; iyzico planı = liste fiyat; fark kuponlardan |
| 16 | E-posta bildirimleri | Ödeme sonrası | 05/06/12 şablonları kuyruğa + SMTP ile teslim |
| 17 | Admin ödeme kayıtları | `/admin/musteri` + `/admin/finans` | ödeme/fatura/olay görünür |
| 18 | Mutabakat | `/admin/finans` → mutabakat + `billing_reconcile` | 0 uyumsuzluk (ekstre karşılaştırma API'si bağlanınca genişler) |
| 19 | **Sağlayıcı formundaki tutar = Covisca tutarı** | Checkout OB ekranındaki kesin tutar ↔ iyzico sandbox formundaki plan fiyatı birebir; ödeme sonrası `payments.amount` = OB tutarı | Eşleşmezse: plan ref/fiyat düzeltilir; `billing_apply_payment` tutar uyuşmazlığını zaten reddeder |
| 20 | **Panelden iptal → sonraki tahsilat durur** | Abonelik ekranından iptal → iyzico panelinde abonelik durumu **CANCELED** (Abonelik Detayı: `/v2/subscription/subscriptions/{ref}`) → sonraki çekim GELMEZ; kanıt: panel ekran görüntüsü + `cancel_at_period_end=1` + iyzico detayı. İptal adresi resmî: `POST /v2/subscription/subscriptions/{ref}/cancel` — sağlayıcı iptali başarısızsa müşteriye başarı gösterilmez, tekrar deneme düğmesi kalır, kurucuya bildirim gider |

**Kanıt:** her senaryo için ekran görüntüsü + `payment_events` kaydı; `PAYMENT_AUDIT.md`'e gerçek bölümü işlenir.
**Sınırlar:** mock testleri gerçek sandbox testi SAYILMAZ; iyzico iadesi panel/özel servisten yürür (adaptör manuel döner — bilinçli tasarım).

---

## 4. Production'a geçiş (ayrı liste — GO_LIVE_CHECKLIST.md)

- Production API anahtarları + production plan referansları (production panelde yeniden oluşturulur)
- `IYZICO_BASE_URL=https://api.iyzipay.com`
- `launch_mode=PRODUCTION` değişikliği yalnız Super Admin + reauth + yazılı onay + audit
- İlk canlı ödemenin izlemesi: `/admin/finans` + iyzico kontrol paneli ekstre karşılaştırması


---

## 5. Canlı ödeme kapısı (güncelleme)

`real_payment_enabled()` artık dört koşullu: PRODUCTION modu + iyzico yapılandırılmış +
**`iyzico_sandbox_verified=1`** (senaryo 19/20 provaları admin notuyla onaylanmış) — bu dördü
tamamlanmadan checkout ve webhook uygulaması gerçek sağlayıcıda çalışmaz.


---

## 6. İzole prova sonucu (10 Aralık 2026 — `audit-iyzico-sandbox-flow.php`, 20/20 ✔)

Sahte sandbox sunucusu (iyzico API sözleşmesi: initialize, checkoutform, pricing-plans, cancel, webhook)
üzerinde **gerçek adaptör + gerçek motor** ile uçtan uca akış kanıtlandı:

| Prova | Sonuç | Kanıt |
|---|---|---|
| P1: Kuponlu kesin tutar (374,92 ₺) = sağlayıcı form tutarı | ✅ | İndirimli fiyat planı çözümü (`resolveDiscountedPlan`) ile sağlayıcıya iletilir |
| P1: checkoutform doğrulama ACTIVE + webhook (resmî imza) | ✅ | abonelik `active`, fiyat snapshot = form tutarı, fatura/e-posta |
| P2: **Panelden iptal → iyzico `cancelSubscription` → sonraki tahsilat DURUR** | ✅ | sahte zamanlayıcı iptal edilmiş abonelik için çekim üretmez; `charges=0` |
| P2: İmzasız webhook → 400 | ✅ | imza zorunluluğu |
| `iyzico_sandbox_verified` bayrağı | **bilinçli olarak SET EDİLMEDİ** | iki prova gerçek sandbox'ta da geçince `/admin/kurucu` → not ile işaretlenir |
| CANLİ adres (`api.iyzipay.com`) + doğrulama yok | ✅ gerçek ödeme kapalı | `real_payment_enabled()` kapı semantiği |

**Bu prova sonunda yakalanan ve giderilen gerçek entegrasyon kusuru:** iyzico ilk ödemede abonelik satırı
yokken tarayıcı dönüşü referans eşleyemiyor, webhook unmatched kalıyordu → `billing_link_callback()` ile
yer tutucu abonelik + referans eşleme düzeltildi (`checkoutform` doğrulaması iyzico FORM token'ı ile yapılır).

**Gerçek sandbox'ta yapılacaklar (anahtarlar geldiğinde):** aynı iki prova
(§3 senaryo 19 + 20) gerçek `sandbox-api.iyzipay.com` üzerinde koşulur → ekran görüntüsü + `payment_events`
kanıtı → `/admin/kurucu` → doğrulama notu → bayrak. Sonrasında canlı ödeme hâlâ kapalıdır;
`GO_LIVE_CHECKLIST.md` tamamlanmadan açılmaz.


---

## 7. Resmî doküman uyumu (10 Aralık 2026 — docs.iyzico.com API reference)

- **İptal:** `POST /v2/subscription/subscriptions/{subscriptionReferenceCode}/cancel` (Abonelik İşlemleri → Abonelik İptali). Eski `POST /v2/subscription/cancel/{ref}` adresi **resmî değildir**; sahte sandbox artık bu yanlış adresi 404 ile REDDER.
- **İptal başarısı KATI tanım:** HTTP 2xx **ve** `status:success` birlikte zorunlu — 200 + `status:failure` başarısız sayılır (izole prova P3).
- **Eksik iyzico abonelik referansı:** `provider_subscription_ref` yoksa sağlayıcı iptali çağrılamaz → `ok:false` açık hata; `cancel_at_period_end` yazılmaz; müşteri tekrar deneyebilir (her deneme sağlayıcıya yeniden istek atar — izole prova P3).
- **Fiyat planı oluşturma:** `POST /v2/subscription/products/{productReferenceCode}/pricing-plans` — zorunlu alanlar: `name, price, currencyCode (TRY/USD/EUR), paymentInterval (DAILY/WEEKLY/MONTHLY/YEARLY), planPaymentType (RECURRING)`. Listeleme yanıtı `data.items[]`. Eksik/yanlış alan sahte sandbox'ta 400 ile reddedilir.
- **İptal sonrası abonelik durumu:** Abonelik Detayı (`GET /v2/subscription/subscriptions/{ref}`) → `subscriptionStatus: CANCELED`.
- İzole prova bu sıkılaştırılmış sahte sunucu üzerinde **20/20 ✔** (kuponlu tutar = form tutarı; iptal → tahsilat durur).


---

## 8. Gerçek sandbox doğrulama listesi (anahtarlar geldiğinde — flag ve canlı ödeme bunlara bağlı)

1. **Form tutarı:** kuponlu checkout → iyzico sandbox formundaki tutar = OB ekranındaki kesin tutar (374,92 ₺ senaryosu).
2. **Yenileme fiyatı:** ödeme sonrası Abonelik Detayı (`GET /v2/subscription/subscriptions/{ref}`) → `price` ve `orders[].price` = aynı tutar.
3. **İptal → CANCELED:** panelden iptal → Abonelik Detayı → `subscriptionStatus: CANCELED` → sonraki periyotta çekim yok.
   (Sağlayıcı iptali başarısız dönerse müşteriye başarı gösterilmez; tekrar deneme mümkün.)
Kanıt seti: her adım için ekran görüntüsü + `payment_events`/`payments` kayıtları. Bu üçü doğrulanınca
`/admin/kurucu` → doğrulama notu → `iyzico_sandbox_verified=1`. **Canlı ödeme hâlâ kapalıdır** —
`GO_LIVE_CHECKLIST.md` tamamlanmadan açılmaz.
