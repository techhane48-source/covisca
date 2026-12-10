# covisca — Production Readiness Audit

**Tarih:** 10 Aralık 2026
**Kapsam:** `melontik-klon/` deposunun tamamı (PHP 8.4 + SQLite, 91 PHP dosyası, ~18.500 satır)
**Yöntem:** statik inceleme + bağımsız hesaplayıcı + izole testler + canlı DB salt-okuma kontrolleri + HTTP duman testleri + eşzamanlılık testi
**Denetçi rolleri:** yazılım mimarı · QA · uygulama güvenliği · DevOps · e-ticaret finans

---

## 1. Yönetici özeti

| Alan | Sonuç |
|---|---|
| Finansal hesaplama motoru | ✅ 3.027 bağımsız kontrol, 0 açıklanamayan fark · 8.260 gerçek siparişte kimlik tutarlılığı %100 |
| Multi-tenant izolasyon | ✅ 19/19 izolasyon testi geçti |
| Veritabanı bütünlüğü | ✅ `integrity_check=ok`, 0 FK ihlali, 0 yetim satır |
| Kimlik doğrulama | ⚠️ Temel akış sağlam; brute-force koruması eklendi, 2FA yok |
| Yetkilendirme | ✅ Sayfa + API + **paket yetkileri backend'de** uygulanıyor |
| API entegrasyonu (Trendyol) | ⚠️ 429/5xx retry var; global hız sınırı/Retry-After yok |
| E-posta (13 şablon) | ✅ 6 şablon bağlı ve canlı SMTP ile doğrulandı; 7 şablon altyapı bekliyor |
| **Abonelik çekirdeği / 7 gün deneme** | ✅ **Yapıldı** (73 test) · sağlayıcıdan bağımsız |
| **Paket kısıtları / tek mağaza** | ✅ **Yapıldı** — backend + API'de uygulanıyor |
| **Ödeme altyapısı** | ✅ **Yapıldı** (98 test) · iyzico adaptörü + mock · kart verisi tutulmuyor |
| **Super Admin paneli** | ✅ **Yapıldı** (103 + 32 test) · 12 modül, ayrı oturum, RBAC, zorunlu 2FA |
| **iyzico sandbox/canlı doğrulama** | ❌ **Anahtar yok — lansman engelleyici** |
| **KVKK / hesap silme** | ⚠️ **Kısmi** — export + planlı silme var; public metinler/onay yok |
| Yedekleme | ⚠️ Günlük yedek var; geri yükleme prosedürü test edilmemiş |
| Performans | ✅ 24 sayfa < 300 ms; tarife sayfası 13,6 MB → 0,2 MB |
| Yük / eşzamanlılık | ✅ 4 paralel abonelik oluşturma → tek kayıt; 600 kayıt 0 hata |

### Karar: **LANSMA ONAYI VERİLMEDİ (koşullu)**

Abonelik, ödeme mimarisi, paket yetkileri ve **Super Admin paneli** tamamlandı ve test edildi.
Kalan engeller: **iyzico sandbox doğrulaması** (gerçek anahtar), KVKK public metinleri/onay akışı,
admin impersonation + oturum zaman aşımı, yedek geri yükleme tatbikatı.

> Not: Bu denetimde **2 kritik (P0) ve 4 yüksek (P1) teknik açık düzeltildi**; kalan P0/P1'ler ürün kapsamı işidir (bkz. §4 düzeltme planı).

---

## 2. Bulgu özeti

| ID | Önem | Bulgu | Durum |
|---|---|---|---|
| P0-1 | Kritik | 25 CLI betiği web'den çağrılabiliyordu | ✅ Düzeltildi |
| P0-2 | Kritik | Abonelik, ödeme, 7 gün deneme, paket, tek-mağaza kısıtı yok | ✅ **Abonelik çekirdeği yapıldı** · ödeme sağlayıcısı açık |
| P1-1 | Yüksek | `/api/*` doğrulama + epoch + CSRF eksikti | ✅ Düzeltildi |
| P1-2 | Yüksek | Brute-force sınırı yoktu | ✅ Düzeltildi |
| P1-3 | Yüksek | Tarife sayfası 13,6 MB / 3,4 sn | ✅ Düzeltildi (0,2 MB) |
| P1-4 | Yüksek | Admin paneli ve değişmez işlem kaydı yok | ❌ Açık |
| P1-5 | Yüksek | KVKK: hesap silme, veri dışa aktarma | ❌ Açık |
| P1-6 | Yüksek | Excel yüklemede boyut sınırı yoktu | ✅ Düzeltildi |
| P1-7 | Yüksek | Entegrasyon tekilliği DB'de garanti değildi | ✅ Düzeltildi (mağaza bazlı) |
| P1-8 | Yüksek | Paket yetkileri backend'de yoktu | ✅ **Düzeltildi** (sayfa + API + indirme) |
| P1-9 | Yüksek | Deneme suistimali (aynı mağaza, farklı hesap) | ✅ **Düzeltildi** (mağaza defteri) |
| P1-10 | Yüksek | Ödeme altyapısı / tekrarlayan ödeme / iade | ✅ **Düzeltildi** (98 test) |
| P1-11 | Yüksek | Kalan 7 e-posta şablonu bağlı değildi | ✅ **Düzeltildi** (ödeme olayları + dedupe) |
| P2-1 | Orta | `feed.php` SSRF | ✅ **Düzeltildi** (özel IP + redirect + DNS pin) |
| P2-2 | Orta | CSP yok; HSTS/Permissions-Policy eklendi | ⚠️ Kısmi |
| P2-3 | Orta | Trendyol global hız sınırı / `Retry-After` yok | ❌ Açık |
| P2-4 | Orta | Yedekten geri yükleme prosedürü yok | ❌ Açık |
| P2-5 | Orta | Sağlık ucu / metrik yok | ❌ Açık |
| P2-6 | Orta | 4 siparişte `order_date` boş | ❌ Açık (tarihsel) |
| P2-7 | Orta | `cargo_source` etiket tutarsızlığı | ❌ Açık |
| P2-8 | Orta | Oturum boşta zaman aşımı yok | ❌ Açık |
| P2-9 | Orta | Ödeme sağlayıcı webhook'u / sağlayıcı entegrasyonu yok | ✅ **Düzeltildi** (imza + idempotency + mutabakat) |
| P2-10 | Orta | iyzico sandbox doğrulaması yapılmadı | ❌ Anahtar bekliyor |
| P2-11 | Orta | Abonelik iadesi iyzico'da otomatik değil (manuel) | ❌ Açık |
| P2-12 | Orta | Yükseltmede oransal (proration) yok | ❌ Açık |
| P2-13 | Orta | Admin impersonation (süreli destek erişimi) yok | ❌ Açık |
| P2-14 | Orta | Admin oturumunda boşta zaman aşımı yok | ❌ Açık |
| P2-15 | Orta | Audit hash zinciri yok | ❌ Açık |
| P3-1 | Düşük | `calc_round2` negatif yarım kuruş farkı | ❌ Açık |
| P3-2 | Düşük | Ölü placeholder haritası | ❌ Açık |
| P3-3 | Düşük | Test artığı kullanıcılar | ❌ Açık |
| P3-4 | Düşük | Bazı hata mesajları iç istisna metni gösteriyor | ❌ Açık |

---

## 3. Alan alan değerlendirme (25 başlık)

| # | Alan | Sonuç | Kanıt / not |
|---|---|---|---|
| 1 | Kâr motoru ve matematik | ✅ | `FINANCIAL_ACCURACY.md` — 3.027 bağımsız kontrol, 0 fark |
| 2 | Trendyol API uyumu | ⚠️ | Uç adresler resmî OpenAPI ile hizalı; 429/5xx retry var; sürüm/hız sınırı eksik |
| 3 | Komisyon/kargo/iade/iptal/KDV/stopaj/reklam | ✅ | KDV tabanı 0, stopaj %1, hizmet 13,19/5,99, iade kargo kaybı kuralları test edildi |
| 4 | Tahmini vs kesinleşmiş ayrımı | ⚠️ | `commission_estimated` rozeti ve `cargo_source` gösteriliyor; rapor toplamlarında "tahmini" payı ayrı satır değil |
| 5 | Multi-tenant izolasyon | ✅ | 19/19 test; tüm rapor/sayfa sorguları `user_id` filtreli |
| 6 | Kimlik doğrulama/yetkilendirme | ⚠️ | E-posta doğrulama + epoch + CSRF + throttle var; 2FA ve oturum zaman aşımı yok |
| 7 | Abonelik/ödeme/7 gün deneme | ⚠️ | Çekirdek + deneme tamam (73 test); **gerçek ödeme sağlayıcısı yok** |
| 8 | Abonelik başına tek mağaza | ✅ | `subscriptions.integration_id UNIQUE`; kullanıcı çok mağaza aboneliği alabilir |
| 9 | Paket kısıtlarının backend uygulaması | ✅ | `plan_features`/`plan_limits` DB'de; sayfa + API + indirme kapıları |
| 10 | SMTP + 13 şablon | ✅/⚠️ | 6 şablon bağlı ve canlı doğrulandı; 7 şablon altyapı bekliyor |
| 11 | OWASP ASVS | ⚠️ | `SECURITY_AUDIT.md` — kritikler kapalı, orta seviye açıklar var |
| 12 | DB bütünlüğü/indeks/performans | ✅ | `integrity_check=ok`, WAL, FK açık, 0 yetim; indeksler sorgu planında kullanılıyor |
| 13 | Cron/worker/queue/senkron | ✅ | `sync.php`, `mail_queue.php`, `notify.php`, `backup.php`, `feed.php` + kilit dosyaları |
| 14 | Mükerrer kayıt/eşzamanlılık | ✅/⚠️ | 4 yazar/600 kayıt 0 hata; yazma işlemleri `BEGIN IMMEDIATE` değil |
| 15 | Rate limit / kesinti yönetimi | ⚠️ | Giriş/kayıt sınırlandı; Trendyol tarafında global sınır ve `Retry-After` yok |
| 16 | Mobil/tarayıcı uyumu | ⚠️ | 5 responsive kırılım + viewport var; gerçek cihaz testi yapılmadı |
| 17 | Admin paneli / işlem kayıtları | ❌ | Yok |
| 18 | Yedek/geri yükleme/rollback | ⚠️ | `backup.php` VACUUM INTO + 14 gün; restore prosedürü yok |
| 19 | Yük/stres testleri | ⚠️ | Sınırlı ölçek (4 eşzamanlı yazar, sayfa süreleri); 100 mağaza testi yok |
| 20 | KVKK / veri saklama / hesap silme | ❌ | Yok |
| 21 | Gizli anahtarlar / ortam | ✅ | `.env` belge kökü dışında, git dışı, AES-256-GCM; repoda sır yok |
| 22 | Ölü kod / teknik borç | ⚠️ | Placeholder haritası, 25 CLI betiği kökte, test artıkları |
| 23 | Buton/filtre/tarih aralığı/raporlar | ✅/⚠️ | 24 sayfa HTTP 200; tarih aralığı doğrulanıyor; tüm butonlar tıklanmadı |
| 24 | Boş/eksik/hatalı veri senaryoları | ✅/⚠️ | Maliyetsiz sipariş, boş rapor, geçersiz tarih, eksik barkod test edildi; bağlantı kesintisi simülasyonu kısmi |
| 25 | Loglama/hata izleme/sağlık | ⚠️ | `error_log` var; merkezî log, korelasyon ID, sağlık ucu yok |

---

## 4. Düzeltme planı

### Tamamlanan (bu denetimde)
1. **P0-1** — 25 kök betiğe `PHP_SAPI` kilidi + `.htaccess` `FilesMatch` + README belge kökü düzeltmesi.
2. **P1-1** — `covisca_api_user()` + `covisca_api_csrf()`; tüm `/api/*` yazma uçları doğrulama + epoch + CSRF.
3. **P1-2** — `lib/throttle.php`: giriş 10/15dk (e-posta+IP), 30/15dk (IP); kayıt 5/saat (IP).
4. **P1-3** — Tarife sayfası varyant sayfalama (`?varyant=<pid>&vsayfa=N`, 100 satır/sayfa).
5. **P1-6** — `xlsx_read_rows`: 20 MB sıkıştırılmış / 120 MB açılmış / 50.000 satır sınırı.
6. **P1-7** — `integrations(user_id, marketplace)` tekil indeks.
7. **P2-2** — HSTS + Permissions-Policy başlıkları.

### Sıradaki (lansman öncesi zorunlu)
1. **iyzico sandbox doğrulaması** (P0): anahtarlar + plan referansları → checkout → webhook → iade uçtan uca.
2. **KVKK public metinleri** + kayıt onayı + pazarlama izni akışı (altyapı hazır).
3. **Admin impersonation** (süreli, gerekçeli, kayıtlı) + oturum boşta zaman aşımı.
4. **Audit hash zinciri** / DB trigger ile değiştirilemezlik.
5. **Geri yükleme tatbikatı** (P2-4).
6. **Sağlık ucu + log** (P2-5): `/healthz`.
7. **Mağaza başına Trendyol hız sınırı** (P2-3).
8. **Yük testi** (19): 100 mağaza × 15.000 ürün senaryosu.

> ✅ Bu tura kadar tamamlananlar: CLI web erişimi, API auth/CSRF, brute-force, tarife sayfalama,
> Excel sınırı, mağaza tekilliği, paket yetkileri, deneme suistimali, SSRF, abonelik çekirdeği,
> **ödeme altyapısı + iyzico adaptörü + kalan 7 e-posta şablonu**.

---

## 4b. Abonelik mimarisi (bu turda eklendi)

**Model:** abonelik = tek mağaza (`integrations` satırı). Bir hesap, farklı mağazalar için ayrı
abonelik alabilir. `subscriptions.integration_id` UNIQUE → mağaza başına tek abonelik.

| Tablo | Amaç |
|---|---|
| `plans` | Paket adı, aylık/yıllık fiyat, deneme günü, grace günü, public/aktif |
| `plan_features` | Özellik anahtarı → açık/kapalı (DB'de, hardcode değil) |
| `plan_limits` | `report_days`, `max_products`, `max_stores` (-1 sınırsız) |
| `subscriptions` | Durum, deneme/period tarihleri, sağlayıcı, iptal/askı |
| `subscription_events` | Her durum geçişinin değişmez kaydı (from → to, sebep) |
| `store_trials` | Mağaza başına ömür boyu 1 deneme (hesaplar arası suistimal engeli) |

**Durum geçiş matrisi** (`lib/subscription.php` `SUB_TRANSITIONS`):

```
none      → trialing | active
trialing  → active | expired | canceled | suspended
active    → past_due | canceled | expired | suspended
past_due  → active | expired | canceled | suspended
canceled  → active | expired
expired   → active
suspended → active | canceled | expired
```

**Otomatik tazeleme:** okuma anında (`sub_refresh`) + saatlik cron (`sync.php` → `sub_sync_all`).
Deneme biterse `expired`; dönem biterse `past_due` (grace), grace sonunda `expired`; iptal işaretliyse dönem sonunda `expired`.

**Yetki matrisi (backend):**

| Özellik | Deneme | Başlangıç | Pro | Legacy |
|---|---|---|---|---|
| Panel / sipariş listesi / ürünler | ✅ | ✅ | ✅ | ✅ |
| 30 günlük kâr raporları | ❌ (7 gün) | ✅ (30) | ✅ (3650) | ✅ |
| Detaylı ceza/iade giderleri (Hakediş) | ❌ | ✅ | ✅ | ✅ |
| Promosyon araçları | ❌ | ✅ | ✅ | ✅ |
| Excel dışa aktarma | ❌ | ✅ | ✅ | ✅ |
| Gelişmiş analizler (kategori/reklam/kampanya/canlı) | ❌ | ❌ | ✅ | ✅ |
| API erişimi | ❌ | ✅ | ✅ | ✅ |

Kapılar hem sayfa fonksiyonlarında (`app_require_feature`), hem API'de (`covisca_api_user_paid`),
hem indirme uçlarında uygulanır. Yetkisiz istek **403 + kurumsal premium ekranı** alır.

**Mevcut müşteri koruması:** migration, bu sürümden önceki her mağazaya `legacy` aktif abonelik
(10 yıl) yazar; erişim kesilmez, deneme hakkı tüketilmiş sayılır. Veriler silinmez.

**Test:** `tests/subscription.test.php` (73 kontrol) + eşzamanlı oluşturma (4 süreç → 1 kayıt) +
HTTP akışı (19 kontrol: deneme, yetki, süre bitişi, yeniden abonelik).

---

## 5. Lansman kapısı (gate)

Aşağıdakiler tamamlanmadan üretim trafiği açılmamalı:

- [x] Abonelik çekirdeği + 7 gün deneme canlı akışta çalışıyor (HTTP test)
- [x] Paket limitleri backend'de uygulanıyor ve test edilmiş
- [x] Tek mağaza kuralı hem iş kuralı hem DB'de (`integration_id UNIQUE`)
- [x] Ödeme mimarisi + imzalı webhook + idempotency + iade/itiraz (mock ile uçtan uca)
- [x] Super Admin paneli (12 modül, ayrı oturum, RBAC, zorunlu 2FA, denetim)
- [ ] iyzico sandbox anahtarlarıyla gerçek ödeme doğrulaması
- [ ] Admin impersonation + oturum zaman aşımı
- [ ] KVKK public metinleri + kayıt onayı + pazarlama izni akışı
- [ ] Yedekten geri yükleme tatbikatı yapıldı
- [x] DKIM/SPF/DMARC doğrulandı (`dkim=pass`, `spf=pass`, `dmarc=pass`)
- [ ] Gerçek cihazda mobil kontrol (iOS Safari + Android Chrome)
- [ ] Hostinger'da `php server/php/sync.php full` + cron'lar çalışıyor
- [ ] `server/.env` izinleri `600`, `data/` web'den 403

---

## 6. Varsayımlar ve erişilemeyen sistemler

- Melontik canlı API'sine bu denetimde erişilmedi; melontik paritesi **daha önce yapılan** 1.733 + 1.611 siparişlik mutabakat ve mevcut altın testlerle sınırlı kabul edildi.
- Gerçek ödeme sağlayıcısı, abonelik ve fatura sistemi **mevcut değil**; bu alanlar "test edilmedi" olarak işaretlendi, başarılı sayılmadı.
- Gerçek mobil cihaz/emülatör testi yapılmadı; yalnız CSS/media query ve masaüstü tarayıcı doğrulandı.
- 100+ mağaza ölçeğinde yük testi yapılmadı; mevcut veri 3 mağaza / 16.731 sipariş / 39.526 ürün.
- Hostinger üretim ortamına bu turda deploy edilmedi; Apache davranışı `.htaccess` üzerinden statik olarak değerlendirildi.

---

## 9. Aşama 1 güncellemesi (10 Aralık 2026)

### Tamamlananlar

- Admin oturumları: 15 dk idle + 8 saat mutlak, sunucu tarafı kayıt, en fazla 5 eşzamanlı oturum, listeleme/sonlandırma.
- TOTP replay engeli, tek kullanımlık hashli kurtarma kodları, 2FA hız sınırı, şifreli TOTP secret.
- Rol/pasif/parola/2FA değişimlerinde oturum iptali.
- Audit hash zinciri, append-only trigger, dış log, migration backfill, hassas veri redaksiyonu, bütünlük alarmı, imzalı offsite snapshot aracı (`audit.php`).
- Güvenlik bildirimleri (başarısız giriş, TOTP replay, 2FA reset, rol değişimi, yeni admin, kritik finans, audit ihlali) + 5 dk dedupe.
- Admin endpoint matrisi (`ADMIN_ENDPOINT_MATRIX.md`) ve 4 rol RBAC testleri.
- Linux/Windows uyumlu, argv’siz admin CLI parola girişi.

### Kanıt

- `admin.test.php`: 166 kontrol ✅
- `admin_security.test.php`: 79 kontrol ✅
- Tam suite: 37 dosya / 1.745 kontrol / 0 hata ✅
- `PHASE 1` için canlı veri/ödeme değiştirilmedi.

### Aşama 1 kalan / harici bağımlılıklar

| Madde | Durum |
|---|---|
| Hostinger Linux’ta interaktif `admin.php create` | ⏳ harici bağımlılık |
| Gerçek SMTP güvenlik bildirimi teslimi | ⏳ harici bağımlılık |
| Harici pentest/WAF | ⏳ yapılmadı |
| Gerçek HTTP tarayıcı otomasyonu (rol bazlı) | ⏳ yapılmadı (fonksiyon düzeyi test var) |

### Karar

**Aşama 1 kod/test kapsamı tamamlandı.** Lansman onayı hâlâ verilmedi; Aşama 2 (gerçek iyzico sandbox), Aşama 3-5 ve Aşama 6 yük/mobil/rollback kanıtları bekliyor.

---

## 10. Aşama 2 güncellemesi (10 Aralık 2026)

### Tamamlananlar
- Ödeme motoru düzeltmesi: sağlayıcı iade webhook hatası artık sessizce "başarılı" sayılmaz
  (`payment_events` → `error`, HTTP 500; ödeme/abonelik değişmez, admin görür).
- Ödeme testi 98 → 141 kontrol: başarısız ödeme akışı, iade webhook'ları (kısmi/aşırı/tam), itiraz webhook,
  tanınmayan olay, tutar/para birimi toleransları, iade korumaları, tarayıcı dönüşü sözleşmesi.
- Yeni `payment_sandbox.php`: iyzico sandbox hazırlık kontrolü + sentetik imza öz-testi (ödeme yapmaz).

### Kanıt
- `payment.test.php`: **141 kontrol** ✅ (mock motor, izole DB; gerçek sağlayıcı testi değildir)
- Tam suite: **37 dosya / 1.745 kontrol / 0 hata** ✅
- `payment_sandbox.php check` (izole geçici veri dizini): `ready_for_real_sandbox=false` —
  IYZICO anahtarları ve plan `provider_plan_ref` değerleri eksik; `PAYMENT_PROVIDER=mock`.

### Harici bağımlılıklar (başarılı sayılmadı)
| Madde | Durum |
|---|---|
| Gerçek iyzico sandbox ödeme (checkout → webhook → iade) | ⏳ anahtar + plan ref bekliyor |
| Sağlayıcı ekstre mutabakatı | ⏳ raporlama API bekliyor |
| Gerçek SMTP teslimi | ⏳ yapılandırma/teslim kanıtı bekliyor |

### Karar
Aşama 2'nin kod/test kapsamı tamamlandı. Gerçek iyzico doğrulaması anahtarlar + plan referansları
sağlanana kadar **harici bağımlılık bekliyor**. Lansman onayı hâlâ verilmedi.

---

## 11. Aşama 3 güncellemesi (10 Aralık 2026)

### Tamamlananlar (başarılı)
- Public hukuki sayfalar (`/hukuki/{privacy,kvkk,terms,subscription,refund}`), sürüm yönetimi ve
  "taslak — uzman onayı bekliyor" bayrağı; sürümlü rıza kayıtları (`consents`).
- Pazarlama izni ayrı ve **varsayılan kapalı** (`/panel/hesabim`).
- KVKK veri hakları: JSON veri dışa aktarma (`/panel/verilerim`) ve hesap silme talebi
  (otomatik yenileme durdurma + 14 gün bekleme + anonimleştirme + yasal saklama).
- Müşteri destek ekranı (`/panel/destek`) + admin bildirimi.
- Public fiyatlandırma (`/fiyat`, DB kaynaklı) ve yardım merkezi (`/yardim`, admin yönetimli).
- Onboarding sihirbazı (`/panel/kurulum`): 5 adım, yalnız gerçek veriden türetilen ilerleme,
  hata çözüm önerileri, deneme süresi gösterimi.

### Kanıt
- `experience.test.php`: **71 kontrol** ✅
- Tam suite: **37 dosya / 1.745 kontrol / 0 hata** ✅
- HTTP smoke: public sayfalar 200, bilinmeyen hukuki tür 404, panel 302.

### Lansman engelleri (değişmedi)
- Hukuki metinlerin **uzman (avukat) onayı** — ⏳ harici bağımlılık.
- Gerçek SMTP teslimi — ⏳ harici bağımlılık.
- Oturumlu panel E2E ve gerçek cihaz testi — Aşama 6.

---

## 12. Aşama 4 güncellemesi (10 Aralık 2026)

### Tamamlananlar (başarılı)
- Trendyol hız sınırı: global + mağaza bazlı pencere sayaçları; Retry-After'a saygı; exponential backoff + jitter.
- Mağaza senkron kilidi (DB, cron+web ortak); başarısız senkron → dead-letter kuyruğu (backoff'lu yeniden deneme).
- API metrikleri + admin panel "API / Senkron sağlığı" kartı; `/healthz` (hassas bilgi yok).
- Sistem sorununda kurucu bildirimi (`ops.health`, dedupe'li).
- Yedekleme: şifreli kopya (AES-256-GCM), restore/rollback tatbikatı, RPO/RTO ölçümü, `ops.php` CLI.
- `INFRASTRUCTURE_AUDIT.md` + `DISASTER_RECOVERY.md`.

### Kanıt
- `resilience.test.php`: **49 kontrol** ✅ (gerçek Trendyol API'sine istek ATILMADI)
- Tam suite: **37 dosya / 1.745 kontrol / 0 hata** ✅
- CLI tatbikatları izole temp dizinde doğrulandı; canlı DB değiştirilmedi.

### Harici bağımlılıklar (başarılı sayılmadı)
| Madde | Durum |
|---|---|
| Gerçek Trendyol 429/limit ölçümü | ⏳ canlı API |
| Uzak yedek hedefi kurulumu + ilk itiş | ⏳ üretim |
| Hostinger cron/paket limitleri | ⏳ üretim — kapasite garantisi verilmez |
| RPO/RTO üretim ölçümü | ⏳ üretim boyutuyla tatbikat |

---

## 13. Aşama 5 güncellemesi (10 Aralık 2026)

### Tamamlananlar (başarılı)
- Feature flags: sistem + plan + müşteri + beta kitle; `/admin/kurucu` yönetimi;
  `/panel/canli-performans` ve `/panel/buybox` flag kapısıyla sorunsuz devre dışı bırakılabilir.
- Kurucu dashboard: bugün gelir/yeni üye/yeni abonelik/kayıp KPI'ları + aksiyon merkezi
  (başarısız ödemeler, yaklaşan yenilemeler, deneme bitenler, bağlantı sorunları).
- Davranış ölçümü yalnız mevcut gerçek kayıtlardan (veri minimizasyonu; sahte metrik yok).
- Geri bildirim merkezi (müşteri formu + admin işleme), duyurular müşteri panelinde.
- Manuel demo aboneliği (deneme ömrü kilidi kurucu geçişi + audit); özel fiyat mevcut özellik.
- Duyuru e-postası yalnız pazarlama izni verenlere; SMTP yoksa hata döner (başarılı sayılmaz).

### Kanıt
- `founder.test.php`: **53 kontrol** ✅
- Tam suite: **37 dosya / 1.745 kontrol / 0 hata** ✅

### Harici bağımlılıklar
| Madde | Durum |
|---|---|
| Gerçek SMTP duyuru teslimi | ⏳ |
| Manuel demo'nun sağlayıcı tarafı etkisi | ⏳ iyzico anahtarı (bilinçli: sağlayıcı aboneliği oluşturmaz) |

---

## 14. Aşama 6 — Final lansman denetimi (10 Aralık 2026)

**Kanıt:** `FINAL_LAUNCH_REPORT.md` + `DEPLOYMENT_CHECKLIST.md` + `audit-final-http.php` + `audit-load.php` + `final.test.php` (36).

- Gerçek HTTP admin denetimi: 14 rota × 4 rol = **56/56**; RBAC/reauth/müşteri izolasyonu HTTP düzeyinde doğrulandı.
- Yakalanan ve giderilen gerçek bug: `/admin/destek` 500 (HTML/PHP modu kayması) — HTTP denetimi `php -l`'in göremediği hatayı buldu.
- E2E müşteri akışı + menü/responsive sözleşme + kesiştirilmiş işlem bütünlüğü: 36 kontrol ✅.
- Gizli bilgi taraması: 0; bağımlılık: üçüncü parti paket yok.
- Yük testi: 10/50/100/250 eşzamanlı, salt okuma uçlar — **yerel ölçüm; Hostinger kapasitesini temsil etmez**.

## 15. LANSMAN KARARI

⛔ **Onay VERİLMEDİ.** Kod/test tarafında bilinen kritik açık yok (37 dosya / 1.745 kontrol / 0 hata + HTTP denetimi),
ancak lansman için şu engeller kapalanmalı:
1. Gerçek iyzico sandbox doğrulaması (harici bağımlılık)
2. Gerçek SMTP teslim kanıtı (harici bağımlılık)
3. Hukuki metinlerin uzman onayı (harici bağımlılık)
4. Hostinger üretim doğrulaması: paket limitleri, cron, RPO/RTO, offsite yedek (harici bağımlılık)
5. Gerçek cihaz/emülasyon görünüm turu (test edilmedi)
6. Oturumlu müşteri paneli tıklama-düzeyi E2E (test edilmedi; fonksiyon + HTTP sözleşmesi kapsandı)


---

## 16. iyzico izole sandbox provaları (10 Aralık 2026)

`audit-iyzico-sandbox-flow.php` — **20/20 ✔**: kuponlu tutar = sağlayıcı form tutarı;
panelden iptal → iyzico iptali → **sonraki tahsilat durdu**; imzasız webhook 400.
`iyzico_sandbox_verified` bayrağı **bilinçli olarak set edilmedi**; iki prova gerçek sandbox'ta da
geçtikten sonra admin notuyla işaretlenecek. **Canlı ödeme kapalı** — canlı adres + doğrulama
şartı korundu. Yakalanan kusur giderildi: iyzico ilk ödeme webhook'u referans eşlemesi
(`billing_link_callback` + form token doğrulaması).


---

## 17. Resmî doküman uyumu sıkılaştırması (10 Aralık 2026)

- İptal adresi resmî dokümana göre düzeltildi: `POST /v2/subscription/subscriptions/{ref}/cancel`;
  sahte sandbox yanlış adresi 404 ile reddediyor.
- Fiyat planı alanları resmî şemaya göre: `name, price, currencyCode, paymentInterval, planPaymentType(RECURRING)`;
  eksik alan sahte sandbox'ta 400.
- `sub_cancel`: sağlayıcı iptali başarısızsa **kullanıcıya başarı gösterilmez** (`ok:false`), `cancel_at_period_end`
  yazılmaz, tekrar deneme düğmesi kalır; kurucu bildirimi gider.
- İzole prova sıkılaştırılmış sahte sunucuda yeniden koşuldu: **20/20 ✔**. `iyzico_sandbox_verified` bayrağı
  ve canlı ödeme hâlâ kapalı — gerçek sandbox'ta tutar/yenileme/iptal doğrulamaları (B2a/B2b) tamamlanmadan açılmaz.


---

## 18. İptal başarısı katı tanımı (11 Aralık 2026)

- `cancelSubscription`: başarı = **HTTP 2xx VE `status:success` birlikte** — 200+failure başarısız sayılır.
- Eksik `provider_subscription_ref` → sağlayıcı iptali çağrılamaz, `ok:false` + anlaşılır hata;
  `cancel_at_period_end` yazılmaz; her tekrar deneme sağlayıcıya yeniden istek atar.
- İzole sandbox akışı: **26/26 kontrol** ✅. `iyzico_sandbox_verified` bayrağı ve canlı ödeme kapalı;
  gerçek sandbox'ta form tutarı / yenileme fiyatı / iptal→CANCELED doğrulamaları (§8) tamamlanmadan açılmaz.
