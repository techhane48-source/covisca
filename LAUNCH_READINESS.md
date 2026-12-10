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
| Kimlik doğrulama | ⚠️ Temel akış sağlam; **brute-force koruması eklendi**, 2FA yok |
| Yetkilendirme | ✅ Sayfa katmanı doğrulandı; **API katmanı bu denetimde sıkılaştırıldı** |
| API entegrasyonu (Trendyol) | ⚠️ 429/5xx retry var; global hız sınırı/Retry-After yok |
| E-posta (13 şablon) | ✅ 6 şablon bağlı ve canlı SMTP ile doğrulandı; 7 şablon altyapı bekliyor |
| **Abonelik / ödeme / 7 gün deneme** | ❌ **YOK — lansman engelleyici** |
| **Paket kısıtları / tek mağaza** | ❌ **YOK — lansman engelleyici** |
| **Admin paneli / işlem kaydı** | ❌ **YOK — lansman engelleyici** |
| **KVKK / hesap silme** | ❌ **YOK — lansman engelleyici** |
| Yedekleme | ⚠️ Günlük yedek var; geri yükleme prosedürü test edilmemiş |
| Performans | ✅ 24 sayfa < 300 ms; **1 sayfa 13,6 MB → 0,2 MB'a indirildi** |
| Yük / eşzamanlılık | ⚠️ 4 eşzamanlı yazar, 600 kayıt, 0 hata (küçük ölçek) |

### Karar: **LANSMA ONAYI VERİLMEDİ**

Gerekçe: **ticari modelin çekirdeği (abonelik, ödeme, 7 gün deneme, paket kısıtı, tek mağaza) kod tabanında hiç yok.** Kâr motoru ve veri izolasyonu lansman kalitesinde; ancak ücretlendirme ve hesap yaşam döngüsü olmadan ticari SaaS olarak yayına alınamaz.

> Not: Bu denetimde **2 kritik (P0) ve 4 yüksek (P1) teknik açık düzeltildi**; kalan P0/P1'ler ürün kapsamı işidir (bkz. §4 düzeltme planı).

---

## 2. Bulgu özeti

| ID | Önem | Bulgu | Durum |
|---|---|---|---|
| P0-1 | Kritik | 25 CLI betiği (`apply-costs.php`, `sync.php`, `notify.php` …) web'den çağrılabiliyordu; maliyet değiştirme/senkron tetikleme mümkündü | ✅ Düzeltildi |
| P0-2 | Kritik | Abonelik, ödeme, 7 gün deneme, paket, tek-mağaza kısıtı yok | ❌ Açık (kapsam) |
| P1-1 | Yüksek | `/api/*` uçları e-posta doğrulaması + oturum epoch + CSRF kontrolü yapmıyordu | ✅ Düzeltildi |
| P1-2 | Yüksek | Giriş/kayıt için brute-force sınırı yoktu | ✅ Düzeltildi |
| P1-3 | Yüksek | Ürün Komisyon Tarifesi sayfası 13,6 MB / 3,4 sn (mobilde kullanılamaz) | ✅ Düzeltildi (0,2 MB / 159 ms) |
| P1-4 | Yüksek | Admin paneli ve değişmez işlem kaydı (audit log) yok | ❌ Açık |
| P1-5 | Yüksek | KVKK: hesap silme, veri dışa aktarma, saklama süresi politikası yok | ❌ Açık |
| P1-6 | Yüksek | Excel yüklemede boyut/açılım sınırı yoktu (bellek tükenmesi) | ✅ Düzeltildi |
| P1-7 | Yüksek | `integrations` için (user, marketplace) tekillik DB'de garanti değildi | ✅ Düzeltildi |
| P2-1 | Orta | `feed.php` kullanıcı URL'ini sunucudan çekiyor (SSRF — iç ağ erişimi) | ❌ Açık |
| P2-2 | Orta | CSP yok; HSTS/Permissions-Policy eklendi | ⚠️ Kısmi |
| P2-3 | Orta | Trendyol istemcisinde global hız sınırı ve `Retry-After` desteği yok | ❌ Açık |
| P2-4 | Orta | Yedekten geri yükleme prosedürü yok/test edilmemiş; yedekler tek sunucuda | ❌ Açık |
| P2-5 | Orta | Sağlık kontrolü (`/healthz`) ve metrik yok | ❌ Açık |
| P2-6 | Orta | 4 siparişte `order_date = NULL` (tarih aralığı raporlarında görünmez) | ❌ Açık (tarihsel) |
| P2-7 | Orta | `cargo_source` etiketleri tutarsız (`tarife` / `desi tarifesi`) | ❌ Açık |
| P2-8 | Orta | Oturumda boşta kalma süresi / eşzamanlı oturum limiti yok | ❌ Açık |
| P3-1 | Düşük | `calc_round2` ile `calc_order_round2` negatif yarım kuruşta farklı sonuç veriyor | ❌ Açık (1 kuruş, yalnız gösterim) |
| P3-2 | Düşük | Ölü kod: `covisca_placeholder_for` haritası | ❌ Açık |
| P3-3 | Düşük | Canlı DB'de test artığı kullanıcılar (`smoke@covisca.com`, uid 1/12) | ❌ Açık |
| P3-4 | Düşük | Bazı hata mesajları iç istisna metnini kullanıcıya gösteriyor | ❌ Açık |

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
| 7 | Abonelik/ödeme/7 gün deneme | ❌ | Kodda hiç yok |
| 8 | Abonelik başına tek mağaza | ❌ | DB'de tekillik var, iş kuralı yok |
| 9 | Paket kısıtlarının backend uygulaması | ❌ | Plan/limit kavramı yok |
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
1. **Abonelik çekirdeği** (P0-2): `plans`, `subscriptions`, `invoices`, `payment_events` tabloları; 7 gün deneme; plan limitleri; tek mağaza kuralı; iptal/yenileme.
2. **Ödeme sağlayıcı** (P0-2): iyzico veya PayTR; imzalı webhook, idempotency, mutabakat.
3. **Paket kısıtlarının backend'i** (P0-2): ürün/sipariş sayısı, kullanıcı sayısı, mağaza sayısı, rapor erişimi.
4. **Admin paneli + audit log** (P1-4): kullanıcı/abonelik/ödeme görünümü, işlem geçmişi.
5. **KVKK** (P1-5): hesap silme (30 gün gecikmeli), veri dışa aktarma, aydınlatma metinleri, saklama süresi.
6. **7 şablonun bağlanması** (05–09, 12, 13): abonelik olayları hazır olunca.
7. **Geri yükleme tatbikatı** (P2-4): yedekten restore + doğrulama prosedürü.
8. **SSRF koruması** (P2-1): besleme URL'inde özel IP aralığı engeli.
9. **Sağlık ucu + log** (P2-5/25): `/healthz` (DB + son senkron + kuyruk) ve yapılandırılmış log.
10. **Yük testi** (19): 100 mağaza × 15.000 ürün sentetik veri ile senkron ve rapor süreleri.

---

## 5. Lansman kapısı (gate)

Aşağıdakiler tamamlanmadan üretim trafiği açılmamalı:

- [ ] Abonelik + ödeme + 7 gün deneme canlıda çalışıyor
- [ ] Paket limitleri backend'de uygulanıyor ve test edilmiş
- [ ] Tek mağaza kuralı hem iş kuralı hem DB'de
- [ ] Admin paneli ve audit log
- [ ] KVKK metinleri + hesap silme + veri dışa aktarma
- [ ] Yedekten geri yükleme tatbikatı yapıldı
- [ ] DKIM/SPF/DMARC doğrulandı (✅ yapıldı: `dkim=pass`, `spf=pass`, `dmarc=pass`)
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
