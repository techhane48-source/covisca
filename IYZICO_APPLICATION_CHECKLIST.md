# covisca — iyzico Başvuru Kontrol Listesi (üyeye özel)

**Tarih:** 10 Aralık 2026 · **Kaynaklar:** iyzico Yardım Merkezi "Başvuru koşulları" (iyzico.com/destek/yardim-merkezi),
Çerçeve Hizmet Sözleşmesi Genel Şartları (iyzico.com/genel-sartlar), EN application-requirements sayfası,
docs.iyzico.com/urunler/abonelik. Bu liste iyzico'nun yayımladığı **güncel resmî gereksinimlere** göre derlenmiştir.

**Durum göstergeleri:** ✅ tamamlandı · 🔶 kısmi (kod var, içerik/veri bekliyor) · ❌ eksik · ⏳ harici bağımlılık

---

## 1. Web sitesi hazır olmalı (ürün + fiyat bilgileri)

| Gereksinim | Durum | Not |
|---|---|---|
| Ürün/hizmet açıklamaları | ✅ | `/panel` özellikleri public `/fiyat` sayfasında paket başına listeleniyor (DB kaynaklı) |
| Fiyat bilgileri (aylık/yıllık) | ✅ | `/fiyat` plans tablosundan: Başlangıç 499,90 ₺/ay · 4.999 ₺/yıl; Profesyonel 999,90 ₺/ay · 9.999 ₺/yıl |
| Ana sayfa | 🔶 | `/` oturumlu kullanıcıyı panele, oturumsuz kullanıcıyı `/giris`'e yönlendiriyor; **public landing sayfası ekleniyor** (iyzico-prep commit'i) |
| Hakkımızda | ❌ → 🔶 | `/hakkimizda` sayfası ekleniyor; **şirket bilgileri sizden bekleniyor** |
| İletişim (unvan, adres, telefon, e-posta) | ❌ → 🔶 | `/iletisim` sayfası ekleniyor; sistem ayarlarından şirket alanları render edilir |

## 2. Zorunlu hukuki sayfalar (iyzico listesi)

| iyzico gereksinimi | Covisca sayfası | Durum |
|---|---|---|
| Gizlilik politikası | `/hukuki/privacy` | 🔶 yayınlandı, **TASLAK (uzman onayı bekliyor)** |
| KVKK aydınlatma metni | `/hukuki/kvkk` | 🔶 TASLAK |
| Çerez politikası | `/hukuki/cookie` | 🔶 eklendi (TASLAK) |
| Kullanım koşulları | `/hukuki/terms` | 🔶 TASLAK |
| Abonelik sözleşmesi | `/hukuki/subscription` | 🔶 TASLAK (dijital abonelik hizmetine göre yazıldı) |
| **Mesafeli satış sözleşmesi** | `/hukuki/distance_sales` | 🔶 eklendi (TASLAK) — iyzico listesinde açıkça isteniyor |
| **Teslimat / dijital teslimat koşulları** | `/hukuki/digital_delivery` | 🔶 eklendi (TASLAK) — fiziksel teslim yok; dijital erişim anında teslim |
| İptal / cayma / iade politikası | `/hukuki/refund` | 🔶 TASLAK (dönem sonuna kadar erişim; tam iade erişimi kapatır; kısmi iade etkilemez) |

> ⚠️ **Bunlardan hiçbiri uzman onaylı değildir.** iyzico incelemesi için yayınlanabilir; lansman öncesi
> avukat onayı zorunludur. Onaylanan sürümler admin panelinden "hukuki uzman onaylandı" bayrağıyla yayınlanır.

## 3. Şirket ve iletişim bilgileri (İletişim sayfasında eksiksiz — iyzico genel şartlar m.11-c)

| Bilgi | Sistem ayarı | Durum |
|---|---|---|
| Ticari unvan | `company_title` | ✅ Ümit Aslan (seed) |
| Merkez adresi | `company_address` | ✅ Pendik adresi (seed) |
| Vergi dairesi / vergi no | `company_tax_office`, `company_tax_no` | 🔶 daire=Pendik ✅ · VKN ⏳ teyit bekliyor |
| MERSİS / ticari sicil no | `company_registry_no` | ⏳ teyit bekliyor (işletme statüsüne göre) |
| Telefon | `company_phone` | ✅ 0544 914 76 47 (doğrulandı) |
| Destek e-posta | `support_email` | ✅ info@covisca.com (işletme sahibi doğruladı) |
| KEP (varsa) | `company_kep` | ⏳ teyit bekliyor (varsa girin) |
| Web sitesi alan adı | — | ✅ covisca.com |

Bu değerler admin `/admin/kurucu` → Şirket bilgileri kartından girilir; `/iletisim` + footer otomatik gösterir.

## 4. Teknik gereksinimler

| Gereksinim | Durum | Kanıt |
|---|---|---|
| Ödeme sayfasında SSL/HTTPS | ⏳ | Hostinger'da SSL kurulumu + HTTPS yönlendirmesi → `HOSTINGER_DEPLOYMENT.md` |
| Web sitesi erişilebilir (canlı domain) | ⏳ | Deployment planı onayınızdan sonra yüklenir |
| Ürün/hizmet lisansları | ✅ | Yazılım SaaS; özel lisans gerektirmeyen faaliyet (gıda vb. değil) |
| iyzico + Visa + Mastercard logoları | ✅ | Resmî paket uygulandı: `assets/pay/iyzico-card-band.svg` (iyzico+Visa+Mastercard+Troy) footer+checkout; admin toggle ile görünür yapılır | Logolar yalnız **gerçek ödeme aktifken** render edilir; logo paketini siz sağlayınca `server/php/public/assets/pay/` altına konur (dosya adları: `iyzico.svg|png`, `visa.svg|png`, `mastercard.svg|png`) — onaysız hizmet onaylı gösterilmez |

## 5. Başvuru belgeleri (⊙ — sizin yüklemeniz gerekir, iyzico paneli üzerinden)

- [ ] Vergi levhası
- [ ] İmza sirküleri / imza beyannamesi
- [ ] Ticaret sicil gazetesi (sermaye şirketleri)
- [ ] Ortak/yetkili kimlik bilgileri
- [ ] Şirket IBAN'ı (banka onaylı gerekirse)
- [ ] Yetkili e-posta + telefon doğrulaması

> **Not:** Şahıs şirketi de kabul edilir; şirket şartı kurumsal/marketplace çözümleri için geçerlidir (iyzico EN help-center).

## 6. Abonelik (Subscription) ürünü için ayrı adımlar

1. [ ] Üyelik başvurusu onaylandıktan sonra iyzico Kontrol Paneli → **Eklentiler** bölümünden **Abonelik Yönetimi** eklentisini satın alın
    (ilk 3 ay ücretsiz; sonrasında 199 TL/ay — resmî dokümantasyon, docs.iyzico.com/urunler/abonelik).
2. [ ] Panelde veya API ile ödeme planları oluşturun: Starter aylık/yıllık, Pro aylık/yıllık (fiyatlar `/fiyat` ile aynı olmalı).
3. [ ] Her planın `pricingPlanReferenceCode` değerini admin `/admin/paketler` → `provider_plan_ref` alanına yazın.
4. [ ] Sandbox'ta prova (`IYZICO_SANDBOX_GUIDE.md`) → canlıya geçişte aynı referanslar production panelinden yenilenir.

## 7. Başvuru akışı (adım adım — sizin yapacaklarınız)

1. https://sandbox-merchant.iyzipay.com/auth/register → **sandbox hesabı** açın (ticari hesaptan bağımsızdır).
2. https://merchant.iyzipay.com/auth/register (veya iyzico.com → Kayıt Ol) → **üye iş yeri başvurusu**:
   iletişim + şirket bilgileri + yukarıdaki belgeler + web sitesi (bu repo deploy edilmiş halde) ibrazı.
3. Onay ~24 saat; iş modeline göre ek belge istenebilir.
4. Onay sonrası: kontrol paneli → Eklentiler → **Abonelik Yönetimi** satın al → planlar oluştur → referans kodlarını bize iletin.
5. Sandbox API anahtarlarını (API Key / Secret / Merchant) **asla buraya yazmayın**; `.env`'e girin → `IYZICO_SANDBOX_GUIDE.md`.
6. İnceleme döneminde site **PRE_LAUNCH** modda yayınlanır; gerçek ödeme kapalıdır (iyzico'ya açıkça beyan edilir).

## 8. Covisca'nın iyzico incelemesine hazır olma değerlendirmesi

**Sonuç: 🔶 ŞARTLI HAZIR** — kod/sayfa altyapısı eksiksiz; kapanması gerekenler:
- Şirket bilgileri (Bölüm 3 — sizden tek seferde istenecek)
- Logo paketi (siz sağlayınca otomatik render)
- Canlı deployment + SSL (HOSTINGER_DEPLOYMENT.md, onayınıza bağlı)
- Hukuki metinler: inceleme için yayınlanabilir (taslak bayrağıyla); uzman onayı lansman öncesi


---

## 9. 10 Aralık uygulama güncellemesi (d34a35f)

- 8 hukuki metin + Hakkımızda/İletişim metinleri işletme tarafından sağlanan dosyadan uygulandı
  (migration seed; uzman onaylı sürüme dokunulmaz; tümü hâlâ **TASLAK** — avukat onayı lansman şartı).
- Resmî iyzico logo paketi: footer band + checkout düğmesi asset'lere eklendi; görünürlük admin toggle
  (`show_payment_logos`) veya gerçek ödeme aktifliği ile kontrol edilir; incelenme notu ile.
- **Ön Bilgilendirme Formu** checkout ekranına bağlandı: paket/özellikler, mağaza, dönem, vergiler dahil
  toplam, indirim, ödeme yöntemi, dönem başlangıç/bitiş, yenileme/iptal, cayma/iade — **tümü gerçek
  sipariş verisinden**; "okudum" onayı zorunlu ve `consents` tablosuna kaydedilir; son düğme
  "Ödeme yap ve aboneliği başlat".
- Admin `/admin/site` sözleşme formundaki çift Metin alanı tek alana indirildi.
- Test: `launch.test.php` 79 kontrol; tam suite **37 dosya / 1.720 kontrol / 0 hata**.
