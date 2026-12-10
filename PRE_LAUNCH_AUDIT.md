# covisca — Ön Lansman (PRE_LAUNCH) Denetimi

**Tarih:** 10 Aralık 2026
**Amaç:** iyzico ticari hesap incelemesi ve kontrollü müşteri kabulü için sitenin PRE_LAUNCH modunda
güvenli yayınlanması. Canlıya geçiş (deployment) ile ticari lansman ayrıdır.

**Kanıt:** `launch.test.php` (52 kontrol) + `final.test.php` (36) + `audit-final-http.php` (20) + tam suite **37 dosya / 1.693 kontrol / 0 hata**.

---

## 1. Yayın modu kapıları (backend zorunlu)

| Kapı | PRE_LAUNCH | BETA | PRODUCTION | Kanıt |
|---|---|---|---|---|
| Kayıt kabulü | yalnız davetli (`beta_invites` / beta üyesi) | yalnız davetli/beta üyesi | herkese açık | `registration_open()` testleri |
| `/api/register` kapısı | ✅ API düzeyinde | ✅ | açılır | index.php kayıt case |
| Giriş ekranı kayıt POST kapısı | ✅ | ✅ | açılır | login.php register dalı |
| **Gerçek ödeme (iyzico)** | ❌ KAPALI (checkout backend red) | ❌ varsayılan kapalı | ✅ + sağlayıcı yapılandırılmışsa | `real_payment_enabled()` + `billing_checkout_create` red testi (ağ çağrısı yok) |
| Mock ödeme | yalnız `PAYMENT_MOCK_ENABLED=1` (dev/test; üretimde 0) | aynı | aynı (sağlayıcı mock → gerçek ödeme sayılmaz) | test blokları |
| Otomatik yenileme | ❌ kapalı | ❌ kapalı | ✅ (sys ayarı `auto_renewal`) | `auto_renewal_enabled()` |
| Admin panel | normal (RBAC) | normal | normal | Aşama 1+6 HTTP denetimi |

**Kritik tasarım:** kapı `billing_checkout_create` içinde uygulanır — kullanıcının URL manipülasyonu
veya doğrudan API çağrısıyla aşması mümkün değildir; kapı sağlayıcı + mod + yapılandırma üçlüsüne bakar.

## 2. Mod değişikliği yönetimi (audit)

- Konum: `/admin/kurucu` → "Lansman ve Ödeme Durumu"
- Gereklilik: `system.manage` RBAC + CSRF + **reauth**; **PRODUCTION'a geçiş için onay kutusuna
  "PRODUCTION" yazılması zorunlu**; değişim `founder.launch_mode` audit zincirine yazılır (before/after).
- Kanıt: `launch.test.php` kaynak sözleşme bloğu + Aşama 6 HTTP denetimi (reauth akışı).

## 3. Public sayfa erişilebilirliği (PRE_LAUNCH'ta iyzico incelemesi için)

| Sayfa | Rota | Durum | Kanıt |
|---|---|---|---|
| Ana sayfa | `/` | ✅ public landing (hero + paket CTA) | `app_home_page` render testi |
| Fiyatlandırma | `/fiyat` | ✅ DB kaynaklı | fiyat=DB eşleşme testi (her paket) |
| Hakkımızda | `/hakkimizda` | 🔶 sayfa hazır; şirket bilgileri bekleniyor | render testi (placeholder dahil) |
| İletişim | `/iletisim` | 🔶 sayfa hazır; şirket bilgileri bekleniyor | render testi |
| Yardım merkezi | `/yardim` | ✅ | Aşama 3 |
| Hukuki metinler (8 adet) | `/hukuki/*` | 🔶 hepsi erişilebilir; **hepsi TASLAK** | render testleri (`cookie`, `distance_sales`, `digital_delivery` dahil) |

## 4. Şirket bilgileri (iyzico İletişim gereksinimi)

Sistem ayarları: `company_title, company_address, company_tax_office, company_tax_no,
company_registry_no, company_phone, company_kep` — admin `/admin/kurucu` → Şirket bilgileri kartından girilir;
`/iletisim`, `/hakkimizda` ve public footer otomatik gösterir.

- 🔶 **10 Aralık güncellemesi:** Doğrulanan değerler seed'e işlendi — unvan **Ümit Aslan**, adres
  Kavakpınar Mah. Burak Sok. No:24 İç Kapı 3 Pendik/İstanbul, vergi dairesi Pendik, iş telefonu
  0544 914 76 47, info@covisca.com. **VKN, sicil/MERSİS, KEP ve işletme statüsü TEYİT BEKLİYOR**
  (alanlar `/admin/kurucu` kartında korunur; teyit edilince girilir). Kimlik numarası/belge taraması
  siteye veya repoya eklenmez — iyzico paneli üzerinden iletilir.

## 5. Ödeme logoları (onaysız gösterim yok)

- Logolar (`/assets/pay/{iyzico,visa,mastercard}.{svg|png}`) **yalnız** `real_payment_enabled()` = true
  iken render edilir; PRE_LAUNCH/BETA'da veya dosya yoksa hiç görünmez.
- Oran/renk bozulmaz (orijinal dosyadan `height:auto` ölçekleme); iyzico logo paketi sizden bekleniyor.
- Kanıt: `launch.test.php` §8 (PRE_LAUNCH → boş; PRODUCTION + dosya → render).

## 6. İnceleme (reviewer) hesabı

- `/admin/kurucu` → "iyzico inceleme hesabı": sentetik demo mağazası + **gerçek motorla** hesaplanmış
  demo sipariş/raporlar; gerçek müşteri verisine erişemez (veri kullanıcı bazlı); `/admin` → 302;
  gerçek ödeme yapamaz (mod kapısı); admin panelde yok; iptal edilebilir (demo verisiyle silinir).
- Kanıt: `launch.test.php` §9 (izolasyon + revoke).

## 7. Sınırlar / sınıflandırma

| Madde | Durum |
|---|---|
| PRE_LAUNCH modunda gerçek ödeme engeli | ✅ başarılı (backend kapısı, testli) |
| Sandbox/production ayrımı | ✅ URL/env düzeyi kanıt; gerçek sandbox anahtarları ⏳ harici |
| Public sayfalar | ✅; şirket bilgileri ❌ (sizden) |
| Hukuki metinler | 🔶 TASLAK — iyzico incelemesine yeterli görünebilir; **uzman onayı lansman şartı** |
| Logo paketi | ⏳ sizden (dosyalar konunca otomatik) |
| Canlı deployment + SSL | ⏳ onayınıza bağlı (`HOSTINGER_DEPLOYMENT.md`) |
| Mobil görünüm (statik sözleşme) | ✅; gerçek cihaz turu ❌ test edilmedi |

## 8. PRE_LAUNCH'a geçiş prosedürü (onayınızla)

1. Deployment (HOSTINGER_DEPLOYMENT.md) → `launch_mode` zaten `PRE_LAUNCH` (varsayılan).
2. Admin `/admin/kurucu` → şirket bilgileri + beta davetlerini gir.
3. iyzico inceleme hesabı oluştur (bir kez; şifreyi ekran dışında paylaşmayın — bu rapora yazmayın).
4. iyzico başvuru formunda site adresini bildirin; "gerçek ödeme henüz etkin değildir" beyanı
   (`IYZICO_APPLICATION_CHECKLIST.md` §7-6) — beyan doğrudur: ödeme kapıları kapalıdır.


---

## 9. Kupon/onay akışı + kabul kaydı (güncelleme)

| Senaryo | Durum | Kanıt |
|---|---|---|
| S1: Kupon **onaydan önce** uygulanır; müşteri vergiler dahil **kesin tutarı** görür (374,92 ₺ örneği) | ✅ | `launch.test.php` S1 |
| S2: Tutar değişirse (kupon/fiyat) eski onay geçersiz — **yeniden onay zorunlu** (sunucu tutar bağlama) | ✅ | `app_checkout_verify_amount` + checkout "Tutar değişti" akışı |
| S3: Her ödeme oturumuna: görülen **Ön Bilgilendirme içeriği** (okunabilir metin) + kabul edilen **tüm sözleşme sürümleri** (8 tür) + kupon/tutar kaydedilir | ✅ | `payment_checkouts.pre_billing_json` / `consent_versions_json` |
| Otomatik yenileme: sandbox "iptal → sonraki tahsilat durur" provası **doğrulanana kadar KAPALI** | ✅ kapı | `auto_renewal_enabled` üçlü koşul (PRODUCTION + doğrulama + toggle) |
| Panelden iptal → iyzico sonraki tahsilatı durdurma **sandbox provası** | ⏳ **harici bağımlılık** (sandbox anahtarları) |

Checkout artık iki adımlıdır: 1) kupon+profil → kesin tutar önizlemesi; 2) onay → checkout.
Son düğme: "Ödeme yap ve aboneliği başlat — ₺kesin-tutar".


---

## 10. Sunucu-tarafı onay kaydı (güncelleme)

- Onay ekranı verileri (tutar/paket/mağaza/dönem/kupon + OB metni + 8 sürüm) artık **adım 1'de
  `checkout_confirmations` tablosuna sunucuda** yazılır (30 dk TTL); adım 2 bu kayıtla eşleşmek zorunda.
- Profil yalnız **adım 1'de** kaydedilir; adım 2 POST'u profili değiştirmez.
- Gerçek HTTP E2E: `audit-checkout-http.php` (giriş → adım1 → adım2 → mock ödeme → sonucu paid →
  kabul kaydı kontrolü → tutar değişimi red → profil koruması).
