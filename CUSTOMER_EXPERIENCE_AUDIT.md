# covisca — Müşteri Deneyimi Denetimi (Aşama 3)

**Tarih:** 10 Aralık 2026
**Kapsam:** public bilgi sayfaları, hukuki metin/rıza altyapısı, veri hakları (KVKK), müşteri destek, public fiyatlandırma/yardım merkezi, onboarding sihirbazı
**Yöntem:** izole DB birim testi (`tests/experience.test.php`, 71 kontrol) + gerçek HTTP smoke testi (yerel `php -S`)
**Tasarım:** mevcut `auth-wrap`/`card` tasarım dili korundu; yeni sayfalar aynı CSS (`/assets/app.css`) ile basıldı.

---

## 1. Teslim edilenler ve kanıt

| # | Özellik | Durum | Kanıt |
|---|---|---|---|
| 1 | Public gizlilik/KVKK/kullanım koşulları/abonelik sözleşmesi/iptal-iade sayfaları (`/hukuki/*`) | ✅ başarılı | HTTP 200; sürümlü `legal_versions`; bilinmeyen tür → 404 |
| 2 | Hukuki metinlerin "uzman onayı bekleyen taslak" işaretlenmesi | ✅ başarılı | `legal_versions.reviewed` (0=taslak); public sayfada **TASLAK** banner; admin formda "uzman onaylandı" onay kutusu; tohumlanan 5 metin `reviewed=0` |
| 3 | Sözleşme sürümleri + kullanıcı kabul kayıtları | ✅ başarılı | `consents` tablosu (kullanıcı, tür, sürüm, kaynak, IP, zaman); kayıt ve checkout'ta otomatik kayıt; yeni sürüm → yeni kabul |
| 4 | Pazarlama izni ayrı yönetim, varsayılan kapalı | ✅ başarılı | `users.marketing_consent` DEFAULT 0; aç/kapa UI (`/panel/hesabim`); test: varsayılan 0, açılabilir, kapatılabilir |
| 5 | Kullanıcının kendi verisini dışa aktarması | ✅ başarılı | `/panel/verilerim` JSON indirme; parola hash'i ve API şifreleri hariç; yalnız kendi verisi (test: kullanıcı A export'unda B'nin siparişi 0) |
| 6 | Hesap silme talebi + abonelik/otomatik ödeme/yasal saklama kuralları | ✅ başarılı | talep → `cancel_at_period_end=1` (dönem sonuna kadar erişim korunur); 14 gün bekleme; işleme: PII anonimleştirme + API anahtar imhası + session epoch artışı; finans kayıtları yasal saklama için anonim kalır; talep iptal edilebilir |
| 7 | Yedeklerdeki eski kopyaların saklama politikası | ⚠️ belgelendi | `CUSTOMER_EXPERIENCE_AUDIT.md` + `/panel/hesabim` metni: purged veri eski yedeklerde rotasyona kadar bulunabilir; anonimleştirme kademeli |
| 8 | Müşteri destek talebi oluşturma/yanıtlama ekranı | ✅ başarılı | `/panel/destek` (listele, oluştur, yanıtla); admin yanıtı → `answered`, müşteri yanıtı → tekrar `open`; kapalı talebe yanıt red; başkasının talebine erişim yok |
| 9 | Destek talebi → admin bildirimi | ✅ başarılı | aktif yöneticilere `admin_notify_security` → `admin_security_events` + SMTP varsa e-posta (dedupe'li); testte event kaydı ≥ 1 |
| 10 | Public fiyatlandırma sayfası DB'ye bağlı | ✅ başarılı | `/fiyat` plans/plan_features/plan_limits'ten okur (statik fiyat yok); ücretli public planlar: Başlangıç + Profesyonel; HTTP 200 |
| 11 | Public yardım merkezi, admin'den yönetilir | ✅ başarılı | `/yardim` + `/yardim/{slug}`; içerik `help_articles` (admin Site yönetimi sayfasından düzenlenir); 3 tohum içerik (Trendyol API rehberi dahil) |
| 12 | Kurulum sihirbazı (5 adım, gerçek veri) | ✅ başarılı | `/panel/kurulum`: e-posta doğrulama, mağaza bağlantısı, ilk senkronizasyon (sipariş sayısı + son tarih), maliyet tanımı, ilk kâr raporu; ilerleme % = gerçek DB durumundan; sahte değer yok |
| 13 | Trendyol API yardım içerikleri | ✅ başarılı | tohum makale `trendyol-api-nasil-alinir` + sihirbaz yardım bölümü |
| 14 | İlk senkronizasyon ilerlemesi gerçek veriyle | ✅ başarılı | `integrations.last_sync_at/last_error` + sipariş sayısı |
| 15 | Başarısız senkronizasyonda anlaşılır çözüm önerileri | ✅ başarılı | `onboarding_advice()`: 401/403 → API yetkisi, 429 → hız sınırı, 404 → satıcı ID, timeout → ağ; testte 3 eşleme |
| 16 | Kullanıcı ilerlemesini görebilir/kaldığı yerden devam eder | ✅ başarılı | adım durumları + adım bazlı "Devam et" bağlantısı; her istekte yeniden hesaplanır |
| 17 | Deneme başlangıç/bitiş açıkça gösterilir | ✅ başarılı | `trial_started_at/trial_ends_at` + kalan gün; ≤2 gün kalınca uyarı + satın alma CTA |
| 18 | Panel sayfalarının gerçek HTTP testi (oturumlu) | 🔶 kısmi | `/panel/hesabim` → 302 (giriş yönlendirmesi) doğrulandı; oturumlu E2E tarayıcı otomasyonu yapılmadı → bkz. sınırlar |
| 19 | Mobil/tablet/masaüstü görünüm | 🔶 kısmi | tek CSS tabanı (`app.css`), viewport meta var; gerçek cihaz/emülasyon denetimi bu aşamada yapılmadı (Aşama 6) |

**Test sonucu:** `php server/php/tests/experience.test.php` → ✔ **71 kontrol** (izole DB; canlı veri dokunulmadı).
**Tam suite:** 33 dosya / 1.498 kontrol / 0 hata.

---

## 2. KVKK / veri politikası özeti (uygulama düzeyi)

- **Rıza ayrımı:** zorunlu metinler (gizlilik, KVKK, kullanım, abonelik sözleşmesi) kayıt/checkout'ta sürümlü kaydedilir; **pazarlama izni ayrı, varsayılan kapalı** ve geri alınabilir.
- **Erişim/aktarım:** `/panel/verilerim` tam JSON dışa aktarım (kendi verisi; başkasının verisi testle kanıtlandı).
- **Silme:** talep → otomatik yenileme durdurulur → 14 gün bekleme (iptal edilebilir) → anonimleştirme + API anahtar imhası + oturum iptali.
- **Yasal saklama:** sipariş/ödeme/fatura kayıtları anonim biçimde korunur (KVKK m.5/2-ç vergi/muhasebe yükümlülüğü temeli; kesin saklama süreleri uzman onaylı metinde kesinleşir).
- **Yedekler:** eski yedek kopyalarında anonimleştirme öncesi veri rotasyonuna kadar kalabilir — **kayıt dışı kopya riski belgelendi** (bkz. `DISASTER_RECOVERY.md`, Aşama 4).
- **Uzman onayı:** tüm hukuki metinler `reviewed=0` (taslak) olarak yayınlandı; public sayfalarda taslak banner görünür. **Bu metinler hukuki danışmanlık değildir; lansman öncesi avukat onayı zorunludur (lansman engeli).**

---

## 3. Sınırlar / test edilmedi / harici bağımlılık

| Madde | Durum |
|---|---|
| Hukuki metinlerin avukat onayı | ⏳ harici bağımlılık (lansman engeli) |
| Gerçek SMTP ile destek bildirimi teslimi | ⏳ harici bağımlılık (SMTP yapılandırı; teslim kanıtı yok) |
| Oturumlu panel sayfalarının tarayıcı otomasyonu (E2E) | ⏳ Aşama 6 kapsamı |
| Gerçek mobil cihaz/emülasyon görünüm denetimi | ⏳ Aşama 6 kapsamı |
| Hepsiburada mağaza onboarding'i | ⏳ bilinen kapsam dışı (HB ertelendi) |

---

## 4. Notlar

- GET istekleriyle veri mutasyonu yok; tüm silme/rıza işlemleri POST + CSRF ile korunur (`/panel/hesabim`, `/panel/destek`).
- Sihirbaz ilerlemesi yalnızca gerçek DB durumundan türetilir; sahte/varsayılan metrik üretilmez.
- Public sayfalarda oturum gerekmez; panel sayfaları `app_require_user()` (e-posta doğrulaması + epoch + bakım modu) kapısıyla korunur.
