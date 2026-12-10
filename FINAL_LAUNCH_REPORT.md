# covisca — FINAL LANSMAN RAPORU (Aşama 6)

**Tarih:** 10 Aralık 2026
**Kapsam:** tüm aşamaların kapanış denetimi — tam suite, gerçek HTTP admin denetimi, E2E müşteri akışı, yük testi, veri bütünlüğü, gizli bilgi/bağımlılık taraması, mobil görünüm sözleşmesi
**Karar:** ⛔ **Lansman onayı VERİLMEDİ** — aşağıdaki lansman engelleri kapanmadan ticari kullanıma açılmaz.

---

## 1. Tam suite (yeniden çalıştırıldı)

**36 dosya / 1.638 kontrol / 0 hata** ✅

Komut: `Get-ChildItem -Filter "*.test.php" server/php/tests | % { php $_.FullName }`
Aşama bazlı ek kontroller: admin 166, admin_security 79, experience 71, resilience 49, founder 53, final 36, payment 141 (mock).

Bağımsız finans doğrulama (`audit-financial.php` / `audit-tenant.php`) bu depoda bulunmuyor —
geçici betiklerdi; kalıcı equivalent `engine.test.php` (49 altın kontrol) + `finance.test.php` + `reports.test.php` ile yeniden çalıştırıldı (0 hata).

---

## 2. Admin endpoint'lerinin GERÇEK HTTP denetimi (4 rol)

`php server/php/audit-final-http.php` — izole temp veri dizini + gerçek `php -S` sunucusu + curl.
**Sonuç: ✔ 20/20 kontrol** (aşağıdaki tüm satırlar) (aşağıdaki tüm satırlar).

| Denetim | Sonuç |
|---|---|
| 4 rol × gerçek giriş (parola + 2FA adımı) | ✅ super, tech, cs, sales |
| Rota × rol matrisi: **14 rota × 4 rol = 56 HTTP istek** | ✅ **56/56** (izinli → 200, izinsiz → 403) |
| RBAC negatif POST (cs → personel oluşturma) | ✅ HTTP 403 |
| Reauth yokken kritik POST (bakım modu) | ✅ 302 → yeniden doğrulama (engellendi) |
| Reauth confirm → yetkili mutasyon (flag) | ✅ kabul + audit |
| Müşteri oturumu → `/admin*` | ✅ 302 (girişe yönlendirme; izolasyon) |
| Müşteri → `/panel/hesabim` | ✅ 200 |
| Public `/fiyat`, `/yardim`, `/hukuki/privacy` | ✅ 200 |
| `/healthz` | ✅ 200 JSON; sırrız/yolsuz |

**Bulgular ve giderilen hatalar (bu denetimin çıkışı):**

1. **GERÇEK BUG (giderildi):** `/admin/destek` tüm rollerde HTTP 500 — `pages_ops.php` içindeki
   Aşama 4 kart eklemesi `admin_layout_end();` satırını HTML moduna düşürmüş, `admin_support_page`
   tanımsız kalıyordu. Düzeltildi; HTTP 200 doğrulandı. *Not: `php -l` bu sınıf hatayı yakalamaz;
   gerçek HTTP denetimi yakaladı.*
2. TOTP replay koruması aynı 30 sn penceresinde ikinci girişi doğru biçimde reddediyor —
   beklenen güvenlik davranışı; denetim betiği tek kullanımlık kurtarma koduyla akıyor.
3. `ADMIN_MAX_SESSIONS=5`: 6. eşzamanlı oturum eskileri geçersiz kılıyor — beklenen davranış.

---

## 3. Müşteri uçtan uca akışı (fonksiyon düzeyi, izole DB)

`php server/php/tests/final.test.php` → ✔ **36 kontrol** ✅

Kayıt → e-posta doğrulama kodu üretimi/doğrulama → mağaza bağlantısı (tester enjeksiyonlu, ağ yok) →
ürün senkronu → maliyet tanımlama → ikinci senkron ile kâr hesabı → onboarding %100 → fatura profili →
checkout (kuponlu) → mock ödeme → abonelik aktif → **iptal (dönem sonunda)** → destek talebi →
geri bildirim. Menü bağlantı sözleşmesi (panel + admin, 0 kopuk), responsive sözleşme
(≥4 media query, viewport, mobil nav toggle), 404 sayfası.

**Kesiştirilmiş işlem bütünlüğü:** senkron → ödeme → mutabakat → senkron → idempotent ödeme sıralı
kesiştirme; çift sipariş yok, tek ödeme, tek kupon kullanımı, mutabakat 0 uyumsuzluk, yetim satır yok,
faturasız ödeme yok, admin audit zinciri korunur. *Not: gerçek eşzamanlılık HTTP düzeyindeki
yük testiyle ayrıca ölçüldü (aşağıda); SQLite tek-yazıcı modeli zaten BEGIN IMMEDIATE ile serileştirir.*

---

## 4. Kontrollü yük testi (GERÇEK HTTP, izole ortam)

`php server/php/audit-load.php [10|50|100|250] 3` — salt okuma uçlar (`/healthz`, `/fiyat`, `/giris`),
N eşzamanlı istemci × 3 tur.

| Eşzamanlılık | İstek | Süre | RPS | HTTP hatası |
|---|---|---|---|---|
| 10 | 90 | 3.1 s | 19.5 | 0 |
| 50 | 150 | 5.3 s | 28.6 | 0 |
| 100 | 100 | 7.8 s | 12.8 | 0 |
| 250 | 250 | 9.8 s | 25.6 | 0 |

**Dürüst sınır:** Bu ölçüm yerel makinede PHP built-in sunucuya karşıdır; **Hostinger üretim
kapasitesini temsil etmez**. Üretim kapasitesi Hostinger paket limitleri doğrulanmadan garanti edilmez
(harici bağımlılık). Raporlama + ödeme + senkronizasyonun aynı anda çalışması senaryosu veri
bütünlüğü testiyle (§3, D bloğu) kesiştirilmiş biçimde kapsandı; üretimde canlı eşzamanlı ölçüm Aşama 6
sonrası deployment'ta yapılacaktır.

---

## 5. Ödeme denetimi (mock vs gerçek ayrımı — Aşama 2'den)

| Sınıf | Durum |
|---|---|
| Mock motor senaryoları (141 kontrol) | ✅ başarılı — **gerçek sağlayıcı testi DEĞİLDİR** |
| Gerçek iyzico sandbox (checkout→webhook→iade) | ⏳ **harici bağımlılık** (anahtar + plan ref yok) |
| Sağlayıcı ekstre mutabakatı | ⏳ harici bağımlılık |

---

## 6. Gizli bilgi / güvenlik açığı / bağımlılık taraması

| Tarama | Sonuç |
|---|---|
| Kaynakta gömülü secret kalıbı (`password|secret|api_key… = "≥12 karakter"`), test dosyaları dışında | ✅ **0 eşleşme** |
| Bağımlılık manifesti (composer.json/package.json) | ✅ yok — üçüncü parti PHP/JS paketi kullanılmıyor (PDO, openssl, curl, mbstring = PHP çekirdeği) |
| Kart verisi kolonu | ✅ payments tablosunda `card/cvv` yok (payment.test) |
| .env | Git dışı, belge kökü dışında (Aşama 1 denetimi) |
| Audit append-only + hash zinciri | ✅ HTTP işlemleri dahil `admin_audit_verify` geçti |

---

## 7. Mobil / tablet / masaüstü

- Tek CSS tabanı (`app.css`) + responsive sözleşme testi (media query sayısı, viewport, mobil nav toggle) ✅
- Menülerin/butonların/filtrelerin/formların tanımlı rotalarla eşleşmesi ✅ (B bloğu + Aşama 1 endpoint matrisi)
- **Gerçek mobil cihaz veya tarayıcı emülasyonu denetimi: ❌ test edilmedi.** Emülasyon çıktısı gerçek
  cihaz testi olarak sunulmaz; üretimde gerçek cihaz turu yapılmalıdır (lansman engeli değil, kalan kalem).

---

## 8. Lansman engelleri (açık kalanlar — onay için kapanmalı)

| # | Engel | Sınıf |
|---|---|---|
| 1 | Gerçek iyzico sandbox doğrulaması (anahtarlar + `provider_plan_ref`) | harici bağımlılık |
| 2 | Gerçek SMTP teslim kanıtı (güvenlik/duyuru e-postaları) | harici bağımlılık |
| 3 | Hukuki metinlerin uzman (avukat) onayı — tüm metinler TASLAK | harici bağımlılık |
| 4 | Hostinger üretim doğrulaması: PHP/SQLite sürümleri, cron, paket limitleri, RPO/RTO ölçümü, offsite yedek hedefi | harici bağımlılık |
| 5 | Gerçek mobil cihaz/emülasyon görünüm turu | test edilmedi |
| 6 | Oturumlu müşteri paneli tarayıcı E2E otomasyonu (fonksiyon + HTTP sözleşmesi kapsandı; tıklama düzeyi E2E yok) | test edilmedi |

**Kritik güvenlik/finans/ödeme/veri bütünlüğü sorunu kapanmadıkça lansman onayı verilmez.**
1–4 harici bağımlılık; kod tarafında bilinen kritik açık kalmadı (36 dosya / 1.638 kontrol / 0 hata + HTTP denetimi).

---

## 9. Aşama özet tablosu

| Aşama | Kapsam | Kanıt dosyaları | Durum |
|---|---|---|---|
| 1 | Admin güvenliği | `ADMIN_ENDPOINT_MATRIX.md`, `SECURITY_AUDIT.md`, `admin.test`, `admin_security.test` | ✅ kod/test tamam |
| 2 | Ödeme denetimi | `PAYMENT_AUDIT.md`, `PAYMENT_SCENARIO_MATRIX.md`, `payment.test` (141) | ✅ mock; gerçek ⏳ |
| 3 | KVKK / müşteri deneyimi | `CUSTOMER_EXPERIENCE_AUDIT.md`, `experience.test` (71) | ✅ (hukuki metin taslak) |
| 4 | Sunucu dayanıklılığı | `INFRASTRUCTURE_AUDIT.md`, `DISASTER_RECOVERY.md`, `resilience.test` (49) | ✅ kod/test; üretim ⏳ |
| 5 | Kurucu araçları | `FOUNDER_CENTER_AUDIT.md`, `founder.test` (53) | ✅ |
| 6 | Final denetim | bu rapor + `DEPLOYMENT_CHECKLIST.md` + `audit-final-http` + `audit-load` + `final.test` | ✅ kod/test; üretim ⏳ |


---

## 10. iyzico başvuru hazırlığı güncellemesi (aynı gün)

- Yayın modları (PRE_LAUNCH/BETA/PRODUCTION) backend kapılarıyla: kayıt kabulü (davetli), gerçek ödeme
  yalnız PRODUCTION+iyzico, mock yalnız dev; `launch.test.php` 52 kontrol ✅.
- Public: ana sayfa `/`, `/hakkimizda`, `/iletisim` + 3 yeni hukuki sayfa (çerez, mesafeli satış, dijital teslimat) TASLAK.
- Admin `/admin/kurucu`: Lansman ve Ödeme Durumu kartı (mod, üyelik, gerçek ödeme, otomatik yenileme,
  webhook 24s, son başarılı/başarısız ödeme, SMTP, hukuki durum, şirket eksikleri, açık engeller — hepsi gerçek sorgu).
- iyzico inceleme hesabı: sentetik demo mağaza + gerçek motor raporları; izolasyon + revoke testli.
- Raporlar: `IYZICO_APPLICATION_CHECKLIST.md`, `IYZICO_SANDBOX_GUIDE.md`, `HOSTINGER_DEPLOYMENT.md`,
  `PRE_LAUNCH_AUDIT.md`, `GO_LIVE_CHECKLIST.md`.
- Suite: **37 dosya / 1.693 kontrol / 0 hata**.
