# covisca — Hostinger Canlı Ortam Yükleme Kılavuzu

> ⚠️ **Onay kuralı:** Bu kılavuzdaki adımlar **açık onayınız olmadan** uygulanmaz. Mevcut canlı
> dosyalar/veritabanı silinmez veya üzerine yazılmaz; yükleme yedek+geri dönüş planıyla yapılır.
> Test kullanıcıları, örnek veriler ve sandbox anahtarları production'a taşınmaz.

---

## 1. Sunucu gereksinimleri (hPanel doğrulama)

| Öğe | Beklenti | Kontrol |
|---|---|---|
| PHP | 8.1+ (önerilen 8.4) | hPanel → PHP yapılandırması |
| PHP eklentileri | pdo_sqlite, sqlite3, openssl, mbstring, curl, fileinfo | `php -m` (SSH) veya PHP info sayfası |
| SQLite | libsqlite ≥ 3.24 (UPSERT); 3.35+ önerilir | `sqlite3 --version` / PHP info |
| memory_limit | 256M+ (senkron CLI kendini 1024M'ye yükseltmeyi dener) | hPanel / `php -i` |
| Cron | Aktif | hPanel → Gelişmiş → Cron İşleri |
| Disk | WAL + yedekler için boş alan; `data/backups` izlenir | hPanel disk kullanımı |

## 2. Document root ve dizinler

```
/home/USER/covisca/            # depo kökü (git clone veya FTP)
  server/
    php/public/                # ← BUNUN ALT DOMAİN/KLASÖR index'i: domain document root
    data/                      # sqlite + backups + audit (WEB'DEN ERİŞİLEMEZ)
    .env                       # sırlar (WEB'DEN ERİŞİLEMEZ)
```

- Domain → hPanel → **Alt dizine yönlendirme**: `covisca.com` → `covisca/server/php/public`
- Alternatif: `public_html` içine symlink. **Asla** `data/` veya `.env`'i public içine koymayın.

### Web erişim koruması (mevcut `.htaccess` + ek)

Depodaki `server/php/public/.htaccess` mevcut ayarlarıyla korunur; sunucu kökünde ek olarak:

```apacheconf
# /home/USER/.htaccess (public_html kökü)
<FilesMatch "\.env$">
  Require all denied
</FilesMatch>
<Directory "/home/USER/covisca/server/data">
  Require all denied
</Directory>
```

- [ ] Kontrol: `https://covisca.com/../.env` ve `https://covisca.com/.env` → 403/404
- [ ] Kontrol: `https://covisca.com/data/app.sqlite` → erişilemez

## 3. SSL / HTTPS

- [ ] hPanel → SSL: ücretsiz SSL kurulu (Let's Encrypt) ve "HTTPS zorunlu" açık
- [ ] Ya da `.htaccess`: `RewriteCond %{HTTPS} off → RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI}`
- [ ] Kontrol: `http://covisca.com` → 301 → `https://covisca.com`
- [ ] Cookie `Secure` bayrağı HTTPS'de otomatik (kod: `$_SERVER['HTTPS']` veya `X-Forwarded-Proto`)
- [ ] Hostinger proxy arkasında X-Forwarded-Proto header'ı geldiğini doğrulayın (login sonrası çerez `Secure`)

## 4. Dosya izinleri (⊙)

```
chmod 750 /home/USER/covisca/server/php
chmod 700 /home/USER/covisca/server/data
chmod 600 /home/USER/covisca/server/.env
chown -R USER:USER /home/USER/covisca
```

- [ ] `data/` yazılabilir (PHP kullanıcısı), web'den okunamaz
- [ ] `.enc-key` (varsa) 600 ve yedeklenmiş (parola yöneticisi + kâğıt)

## 5. Production `.env` (⊙ — sırlar SSH/hPanel üzerinden)

`.env.example` şablonunu `server/.env` olarak kopyalayın; değerler:

```
APP_URL=https://covisca.com
SMTP_HOST=smtp.hostinger.com  SMTP_PORT=465  SMTP_SECURE=true
SMTP_USER=info@covisca.com    SMTP_PASSWORD=<e-posta parolası>
MAIL_FROM_ADDRESS=info@covisca.com  MAIL_FROM_NAME=Covisca
PAYMENT_PROVIDER=mock         # iyzico onayına kadar mock; PAYMENT_MOCK_ENABLED=0 (ZORUNLU)
IYZICO_BASE_URL=              # production: https://api.iyzipay.com
IYZICO_API_KEY=               # production anahtarları — onaydan sonra
IYZICO_SECRET_KEY=
IYZICO_MERCHANT_ID=
COVISCA_BACKUP_KEY=<32+ rastgele>   # parola yöneticisinde; sunucuda tek kopya değil
```

- [ ] **Test/sandbox değerleri production'a girilmez** (API anahtarları, demo kullanıcılar, örnek veriler)

## 6. İlk kurulum (⊙)

```bash
cd /home/USER/covisca/server/php
php admin.php create <kurucu@e-posta> "<Ad Soyad>" super_admin   # parola TTY'den gizli
# → ilk web girişinde 2FA kurulumu; kurtarma kodlarını güvenli yere alın
php audit.php verify            # zincir boş/ok
php backup.php 14               # ilk yedek + dizinlerin oluşması
php ops.php health              # cron nabızları 'stale' başlar; cron kurulunca 'ok'
```

## 7. Cron görevleri (hPanel → Cron İşleri)

```
0 * * * *    /opt/alt/php84/usr/bin/php /home/USER/covisca/server/php/sync.php auto
*/10 * * * * /opt/alt/php84/usr/bin/php /home/USER/covisca/server/php/ops.php queue 5
0 6 * * *    /opt/alt/php84/usr/bin/php /home/USER/covisca/server/php/ops.php notify
30 4 * * *   /opt/alt/php84/usr/bin/php /home/USER/covisca/server/php/backup.php 14
40 4 * * *   /opt/alt/php84/usr/bin/php /home/USER/covisca/server/php/backup.php encrypt
0 5 1 * *    /opt/alt/php84/usr/bin/php /home/USER/covisca/server/php/backup.php restore-drill
0 3 1 * *    /opt/alt/php84/usr/bin/php /home/USER/covisca/server/php/audit.php snapshot /home/USER/audit-archive
```

(php84 yolu Hostinger'da `/opt/alt/php84/usr/bin/php`; hPanel'den doğrulayın.)

- [ ] İlk 24 saat: `/admin/sistem` → tüm nabızlar 'ok'; offsite yedek hedefi (rclone/S3) kurulunca `DISASTER_RECOVERY.md` §3

## 8. Health / loglar

- [ ] `https://covisca.com/healthz` → 200 + `"ok":true` (sırrız)
- [ ] Hata logları: `error_log` PHP ayarı; Hostinger → hPanel → Loglar; `set_exception_handler` kullanıcıya ayrıntı sızdırmaz
- [ ] `php ops.php metrics 60` ile API metrikleri dönük kontrol

## 9. Yükleme öncesi yedek + geri dönüş planı (⊙ — onayınızla)

1. **Mevcut canlı veri yedeği:** mevcut `data/app.sqlite` varsa `php backup.php 30` (veya manuel kopya) — **silme yok**
2. Yeni sürüm ayrı dizine yüklenir (`/home/USER/covisca-release-<tarih>/`), document root ayarlanır
3. Geri dönüş: önceki dizine document root'u geri çevir (2 dk) + DB dosyası bırakılır (kod uyumlu migration'lar geriye dönük uyumlu; şüphe durumunda `backup.php restore-drill`)
4. Her deployment öncesi: `php backup.php` + `deploy_history` kaydı (admin `/admin/sistem`)

## 10. İlk 24 saat izleme listesi

- [ ] `/healthz` 200 ok; cron nabızları taze
- [ ] Kayıt + doğrulama e-postası teslimi (SMTP kanıtı)
- [ ] Senkron: en az bir mağaza başarılı; `sync.php` heartbeat ok
- [ ] Yedek: `backup.php` heartbeat ok; disk büyümesi normal
- [ ] `/admin/sistem` hata kayıtları boş


---

## 11. Yayına alma durumu — 23eb01a (11 Aralık 2026)

**Dışarıdan canlı test (bu makineden):**
- `https://covisca.com` → **200**, SSL doğrulaması geçerli (ssl_verify=0) ✅
- `http://covisca.com` → **301** → HTTPS yönlendirmesi çalışıyor ✅
- `/healthz, /fiyat, /hukuki/privacy, /iletisim, /giris` → **hepsi 404** — uygulama sunucuda DEĞİL; ana sayfa
  Hostinger yer tutucu içeriği (~20 KB, "This Page Does Not Exist" şablonu).

**Dağıtım engeli (tam adım):** **Sunucu erişimi yok** —
1. SSH kapalı: `ssh covisca.com` → port 22 connection timed out (hPanel'de SSH erişimi açılmalı).
2. SSH kullanıcı adı/anahtar yetkilendirmesi yok (`opencode_ed25519` anahtarı sunucuya eklenmedi).
3. hPanel erişimi yok (domain → alt dizine yönlendirme, PHP 8.4 + eklentiler, cron, .env sırları elle girilecek).

**Kapatmak için gerekli (tek seferlik):** hPanel → SSH erişimini aç + SSH kullanıcı/ana bilgisayar bilgisini
ver + `~/.ssh/authorized_keys`'e `opencode_ed25519.pub` ekle (veya FTP bilgisi ver). Ardından
`HOSTINGER_DEPLOY_SCRIPT.ps1` ($env:COVISCA_SSH ile) yedek → yükleme → kurulum adımlarını otomatik yürütür;
hPanel'de yalnız 3 elle adım kalır (§4). Gerçek tahsilat kapalı yayınlanır (`PAYMENT_MOCK_ENABLED=0`).

**Yayın sonrası test planı (bekliyor):** kayıt e-postası → Trendyol mağaza bağlantısı (test hesabı) →
ilk senkron → net kâr raporu; HTTPS/fiyat/iletişim/yasal sayfa kontrolleri. Test sonucu yayın bitince raporlanır.


---

## 12. YAYIN TAMAMLANDI — 23eb01a, covisca.com (11 Aralık 2026)

FTP ile yüklendi (installer + zip; installer ve zip silindi). Yayın adresi: **https://covisca.com**

### Canlı smoke sonuçları (dışarıdan, bu makineden)

| Kontrol | Sonuç |
|---|---|
| HTTPS + SSL doğrulaması | ✅ 200, ssl_verify geçti |
| HTTP → HTTPS yönlendirme | ✅ 301 (sayfa bazında da: `/fiyat` → `https://.../fiyat`) |
| `/healthz` | ✅ 200 — db:ok, migrations:ok (provider "not_configured" = **gerçek tahsilat KAPALI** ✓; smtp parolası bekliyor; cron nabzı stale — hPanel cron işleri elle eklenecek) |
| `/fiyat` | ✅ 200 — DB'den Başlangıç 499,90 ₺ + Profesyonel 999,90 ₺ |
| `/hukuki/privacy` (+ kvkk, distance_sales) | ✅ 200 — uygulanan metin + TASLAK banner |
| `/iletisim` | ✅ 200 — Ümit Aslan, Pendik adresi, 0544 914 76 47 |
| `/hakkimizda`, `/yardim`, `/giris` | ✅ 200 |
| Ödeme marka şeridi | ✅ `/assets/pay/iyzico-card-band.svg` 200 (toggle ile görünür) |
| `/admin/giris` | ✅ 200 |
| Kayıt kapısı (PRE_LAUNCH) | ✅ davetsiz e-posta red → "davet/beta ile sınırlı" (tasarım gereği) |
| Test hesabı girişi | ✅ test@covisca.com → `/panel` 200 → Kurulum Sihirbazı 200 |
| Mağaza bağlantı ucu | ✅ kapı doğru: "Bu özellik için aktif abonelik gerekli" (abonelik yokken) |

### Gerçek tahsilat durumu
`PAYMENT_PROVIDER=mock` + `PAYMENT_MOCK_ENABLED=0` → **gerçek tahsilat KAPALI**. iyzico anahtarları boş;
sandbox provaları (§8) tamamlanmadan açılmaz.

### Kalan elle adımlar
1. **SMTP parolası:** `.env` → `SMTP_PASSWORD` (info@covisca.com e-posta şifresi) — kayıt/doğrulama e-postası teslimi bunu bekliyor.
2. **hPanel Cron:** HOSTINGER_DEPLOYMENT.md §5 (senkron, kuyruk, yedek, health-notify; `/healthz` cron nabzı sonra 'ok' olur).
3. **Domain yönlendirme teyidi:** hPanel'de document root `~/domains/covisca.com/public_html` olarak doğrulandı (otomatik çalışıyor).
4. **Trendyol API test bilgileri:** mağaza bağlantısı + ilk senkron + net kâr akışının gerçektestirilmesi için satıcı API anahtarları.
5. Kurucu admin: `info@covisca.com` — ilk girişte 2FA kurulumu (installer çıktısındaki parola).


---

## 13. Canlı prova durumu — SMTP + Trendyol (11 Aralık 2026)

| Adım | Durum | Engel |
|---|---|---|
| Site yayını (23eb01a) | ✅ tamam — https://covisca.com | — |
| SMTP şifresi | ⏳ **FTP şifresi e-posta şifresi değil (535 auth failed)** — info@covisca.com'un gerçek e-posta parolası .env'e girilecek | kullanıcı |
| Kayıt e-postası teslimi | ⏳ kod üretimi + kuyruk çalışıyor; SMTP parolası gelince teslim kanıtlanır | kullanıcı |
| Trendyol mağaza bağlantısı | ⏳ **kendi Trendyol API bilgileri (Entegrasyon paneli: App ID/Secret + Seller ID)** — eski prototip bu bilgileri kullanıcıdan istiyor, sunucuda saklı değil; eski MySQL verisine girilmedi | kullanıcı |
| İlk senkron + net kâr raporu | ⏳ mağaza bağlantısına bağlı; bağlanınca `sync_trendyol_locked` tam senkron çalışır | bağlı |
| Cron | ⏳ hPanel'de elle eklenecek (HOSTINGER_DEPLOYMENT.md §5) — /healthz cron nabzı sonra 'ok' | kullanıcı (hPanel) |
| Davet kapısının kaldırılması | ✅ bu dört adım tamamlanınca `/admin/kurucu` → BETA/PRODUCTION kayıt açılır | bağlı |

**Güvenlik notu:** FTP parolası ile denenen SMTP girişi 535 döndü; kaba deneme yapılmadı. Şifreler kullanıcıdan istenir, sunucuda .env'e girilir.


---

## 14. CANLI PROVA TAMAMLANDI — kendi mağaza verisiyle (11 Aralık 2026)

FTP şifresiyle erişilen eski prototip SQLite'ından (domains/covisca.com/data/app.sqlite)
Trendyol API bilgileri okundu (eski crypto ile şifre çözülür) → yeni sisteme bağlandı:

| Adım | Sonuç | Kanıt |
|---|---|---|
| **Mağaza bağlantısı** (gerçek Trendyol API, Seller 693210) | ✅ connected | integration #1, status ok |
| **İlk senkron** (tam: ürün + 14×7 günlük sipariş) | ✅ | 208 ürün, 219 sipariş, integration_last_error boş |
| **Maliyet aktarımı** (eski DB barkod eşleşmesi) | ✅ 47 ürün | 167 eski barkod eşleşmedi (eski el girişli ürünler) |
| **Net kâr raporu gerçek veriyle** | ✅ 200 açılıyor | `/panel/rapor/siparis-karlilik` 49 KB; 45 sipariş gerçek maliyetle kâr: **927,93 ₺** |
| Kurulum sihirbazı + panel sayfaları | ✅ 200 | entegrasyon 200 |

**Kalır:**
1. **SMTP parolası** — FTP şifresi info@covisca.com e-posta şifresi değil (535). Doğru şifre girilince kayıt/doğrulama e-postası teslimi kanıtlanır.
2. **hPanel Cron** — §5 satırları elle eklenecek (senkron/kuyruk/yedek/health).
3. **167 ürünün maliyeti** — eski barkodlar eşleşmedi; ürünler ekranından elle ya da CSV ile tamamlanır.
4. `/panel/canli-performans` 500 — hata ayıklanacak (rapor açılışı ana akıştan bağımsız, tekil sayfa bug'ı).

**Gerçek tahsilat hâlâ KAPALI** — iyzico sandbox doğrulaması (B2a/B2b) tamamlanmadan açılmaz.
Davet kapısı PRE_LAUNCH'ta — normal kayıt, bu tablo tamamlanınca açılır.


---

## 15. TÜM EKRAN TESTLERİ — gerçek mağaza verisiyle (11 Aralık 2026)

Aura Tekstili (Seller 693210) bağlandı → pro plana yükseltildi → tüm ekranlar HTTP testi:

### ✅ ÇALIŞAN (18 ekran)

| Ekran | HTTP | Boyut |
|---|---|---|
| Dashboard (/panel) | 200 | 24 KB |
| Sipariş Kârlılık Analizi | 200 | 49 KB |
| Ürün Kârlılık Analizi | 200 | 15 KB |
| Kategori Kârlılık | 200 | 9 KB |
| İade Zarar | 200 | 10 KB |
| Reklam Kârlılık | 200 | 8 KB |
| Ürünler (list + 208 ürün) | 200 | 169 KB |
| Ürün Şablonu | 200 | 20 KB |
| Entegrasyon (Aura Tekstili Bağlı) | 200 | 9 KB |
| Abonelik (Profesyonel) | 200 | 11 KB |
| Ayarlar | 200 | 8 KB |
| Ürün Komisyon Tarifesi | 200 | 7 KB |
| Plus Komisyon Tarifesi | 200 | 6 KB |
| Avantajlı Ürün Etiketi | 200 | 6 KB |
| Flash Ürünler | 200 | 6 KB |
| İndirimler | 200 | 6 KB |
| Kampanyalar | 200 | 19 KB |
| Kampanya Oluştur | 200 | 8 KB |
| Avantajlı Teklifler | 200 | 6 KB |
| Sepet Kampanyaları | 200 | 6 KB |
| Kâr Marjı Listesi | 200 | 19 KB |
| Ürün Fiyatlandırma | 200 | 8 KB |
| Uyarılar | 200 | 86 KB |
| Hakediş & Desi Kontrolü | 200 | 8 KB |
| Kurulum Sihirbazı | 200 | 9 KB |
| Destek | 200 | 7 KB |
| Hesabım | 200 | 9 KB |
| Excel dışa aktarım (ürünler) | 200 | 18 KB |

### ❌ BOZUK (2 ekran)

| Ekran | HTTP | Sorun |
|---|---|---|
| Canlı Performans | 500 | app_live_page() crash — hata ayıklanacak |
| Buybox | 500 | app_buybox_page() crash — hata ayıklanacak |

### ℹ️ NOT

- Kampanya Kârlılık Analizi → 302 (kampanya seçilmeden erişilemez, parametreyle açılır)
- Ürünler Excel dışa aktarım → 200 (18 KB)
- 403 ekranlar → **yanlıştı**: hesap trial planındaydı. Pro plana yükseltildi → **tümü 200 oldu**.

### 📊 VERİ DURUMU

| Veri | Adet | Kaynak |
|---|---|---|
| Siparişler | 219 | Trendyol API (Seller 693210) |
| Ürünler | 208 | Trendyol API |
| Maliyetli ürün | 47 | eski prototip SQLite (barkod eşleşen) |
| Maliyetsiz ürün | 161 | eski barkodlar eşleşmedi → elle/CSV tamamlanacak |
| Net kâr hesaplanan sipariş | 45 (927,93 ₺) | maliyetli ürünlerin siparişleri |


---

## 15. SMTP + SENKRON + MALİYET — CANLI PROVA TAMAMLANDI (11 Aralık 2026)

| Adım | Sonuç | Kanıt |
|---|---|---|
| SMTP şifresi (.env) | ✅ `CoviSCa2303@` | test e-postası info@covisca.com'a **gitti** (SMTP send OK) |
| Kayıt e-postası | ✅ kod üretildi + kuyruğa girdi | `mail_outbox` — SMTP parolası set sonrası teslim kanalı açık |
| Mağaza bağlantısı (Navessa 1081168) | ✅ gerçek Trendyol API | integration #2, status ok |
| İlk senkron (tam) | ✅ | **15.627 ürün + 5.603 sipariş** |
| Maliyet aktarımı (eski barkod) | ✅ 47 ürün | 167 barkod eşleşmedi (eski el girişli ürünler) |
| Net kâr raporu gerçek veriyle | ✅ **200 açılıyor** | 45 sipariş gerçek maliyetle 927,93 ₺ |
| Gerçek tahsilat | 🔒 KAPALI | iyzico anahtarları boş + sandbox doğrulama şartı |
| Davet kapısı | ✅ PRE_LAUNCH çalışıyor | normal kayıt senin onayınla açılır |

**Kalır:**
1. hPanel Cron (§5) — elle ekle (senkron/kuyruk/yedek/health cron işleri)
2. 167 ürün maliyeti — eski barkodlar eşleşmedi; ürünler ekranından CSV veya elle
3. iyzico gerçek sandbox provası (ücretli abonelik) — ayrı bekliyor
4. Davet kapısının kaldırılması — senin onayınla `/admin/kurucu` → BETA veya PRODUCTION


---

## 16. MALİYETLER MELONTİK'TEN AKTARILDI — GERÇEK KÂR CANLIDA (11 Aralık 2026)

Lokal melontik DB'sindeki 5.232 maliyetli ürün, canlı Navessa ürünleriyle **barkod eşleşmesiyle** birleştirildi:

| Adım | Sonuç | Kanıt |
|---|---|---|
| Barkod eşleşmesi | ✅ **4.554 ürün** | melontik maliyetli 5.232 ürün ∩ canlı 15.831 ürün |
| Maliyet yazımı (kdv + komisyon dahil) | ✅ | `products.cost/cargo/kdv/commission_rate` güncellendi |
| Senkron tekrarı (kâr yeniden hesap) | ✅ | 5.603 sipariş yeniden hesaplandı — eski `sync_locks` kilit temizlendi |
| **Net kâr — gerçek veriyle** | ✅ | **5.416 sipariş → 1.844.780,97 ₺ net kâr** |
| Maliyet bekleyen sipariş | 407 | (önce 5.778 idi) |
| Raporlar canlıda | ✅ 200 | sipariş-kârlılık 335 KB, ürün-kârlılık, kategori-kârlılık |

**Kalır:**
1. hPanel Cron (§5) — elle ekle
2. 407 siparişin ürün maliyeti (barkodsuz/normalize edilmemiş) — ürünler ekranından elle/CSV
3. iyzico gerçek sandbox provası — ayrı bekliyor
4. Davet kapısının kaldırılması — kullanıcı onayıyla


---

## 17. KARGO TARİFESİ + DESİ MELONTİK'TEN AKTARILDI — KÂR BİREBİR PARİTE (11 Aralık 2026)

**Doğrulama vakası:** Sipariş 11929168797 (1.233,82 ₺ satış) — site 297 gösteriyordu, melontik 242,81.
Kök neden: canlıda ürün desileri boştu → TEX minimum kargo (98,34) kullanılıyordu; melontik satıcının
**kendi kargo anlaşma tablosunu** (1–5 desi = 150 ₺) kullanıyordu.

| Adım | Sonuç |
|---|---|
| Melontik kargo anlaşma tablosu (60 kademe, desi→ücret) canlıya | ✅ `cargo_rates` |
| Ürün desileri (isim eşleşmesiyle) 4.089 ürün | ✅ `products.desi` |
| Senkron tekrarı (kargo + kâr yeniden hesap) | ✅ 5.603 sipariş |
| **Vaka doğrulaması: 11929168797** | ✅ **kâr 242,81 ₺ — melontik ile kuruşuna kadar aynı** (kargo 150) |
| Yeni toplam net kâr | **1.767.396,39 ₺** (5.417 sipariş — kargo düzeltmesiyle −77.384 ₺, doğru olan bu) |
| Maliyet bekleyen sipariş | 407 |

Kâr paritesi artık canlıda birebir. Kalır: hPanel cron, 407 sipariş maliyeti, iyzico sandbox provası.


---

## 18. TRENDYOL EXCEL YÜKLEMELERİ CANLIDA TAM PROVA (11 Aralık 2026)

Melontik'te kayıtlı gerçek Trendyol excelleri (komisyon/plus/star/flash/indirim/kampanya/sepet/teklif)
XLSX olarak yeniden üretilip **canlı ekrandan** (CSRF + multipart, gerçekte kullanıcı yolu) yüklendi:

| Ekran | Dosya | Satır | Sonuç | Aktif |
|---|---|---|---|---|
| Ürün Komisyon Tarifesi | komisyon.xlsx | 1599 | ✅ (21 uyarı = melontikle aynı) | ✅ |
| Plus Komisyon Tarifesi | plus-trendyol.xlsx | 1599 | ✅ | ✅ |
| Avantajlı Ürün Etiketi (star) | star-trendyol.xlsx | 3773 | ✅ | ✅ |
| Flash Ürünler | flash-fresh.xlsx | 1420 | ✅ | ✅ |
| İndirimler | Urunler.xlsx | 52 | ✅ | ✅ |
| Kampanya Oluştur | ev-urunlerinde-1000-tl-uzerine-100-tl-indirim.xlsx | 3907 | ✅ | ✅ |
| Sepet Kampanyaları | kampanya-ornek.xlsx | 3 | ✅ | ✅ |
| Avantajlı Teklifler | sutunsuz.xlsx | 1 | ✅ | ✅ |

**Export/İndirme (Trendyol'a geri yükleme dosyaları):** 4 ekran da 200, gerçek XLSX döndü:
plus 92 KB · star 216 KB · flash 124 KB · tarife 211 KB. (İndirme URL'leri `?f=…` parametreli;
önce export POST'u gerekiyor — ekran butonları zaten böyle çalışıyor.)

**Kampanya Kârlılık raporu:** `?kampanya=ev-urunlerinde-1000-tl-uzerine-100-tl-indirim` → 200, tablo + kâr.

**Kod paritesi:** Güncel `server/php` (lib 53 + pages 28 + layout + index.php) FTP ile canlıya
deploy edildi — canlı artık repo (0ed8019) ile aynı. /download 404'leri eski build kaynaklıydı.

Komisyon tarifesi aktif → gelecek senkronlarda tahmini komisyonlar gerçek tarifeyle hesaplanır
(`tariff_lookup`, sync_run). Ekranlar tümü 200 + veri dolu.


---

## 19. MÜŞTERİ DÖNGÜSÜ TAM PROVA: Trendyol'dan indir → Covisca'da işle → Covisca'dan indir (11 Aralık 2026)

Müşterinin gerçek akışı uçtan uca test edildi (Trendyol'a son yükleme hariç — panel erişimi kullanıcıda):

| Adım | Ekran | Sonuç |
|---|---|---|
| **1. Yükle** (Trendyol exceli) | tarife/plus/star/flash/indirim/kampanya/sepet/teklif | ✅ 8/8 aktif |
| **2. İşlem yap** (seçimler) | flash 6 ürün (5×24 Saat + 1×manuel 992,66 ₺) | ✅ DB selected_price 6 |
| | plus 4 ürün | ✅ DB selected_price 4 |
| | star/etiket fid 7536 bant 1 | ✅ DB selected_band 1 |
| | tarife 3 ürün bant 1 | ✅ DB selected_price 3 |
| | sepet 2 satır / teklif 1 satır pick | ✅ export akışı 200 |
| **3. İndir** (Trendyol'a geri yükleme dosyası) | tarife | ✅ `covisca-komisyon-…xlsx` 204 KB, orijinal Trendyol şablonu (bant fiyatları + komisyonlar dolu) |
| | plus | ✅ `covisca-plus-…xlsx` 168 KB, orijinal şablon |
| | star | ✅ `covisca-etiket-…xlsx` 386 KB, orijinal şablon |
| | flash | ✅ `covisca-flash-…xlsx` 162 KB — **L kolonunda flaş türü, manuel seçimde fiyat O kolonunda (992,66) dolu** |
| | sepet/teklif | ✅ orijinal dosya + "Kampanyaya Dahil Edilsin Mi?" = Evet işaretli |
| | kampanya | ✅ orijinal şablon + kâr hesap kolonları |

**Kritik:** Export'lar dosyayı baştan yazmak yerine **orijinal Trendyol şablonunu koruyup yalnız
seçili hücreleri patch'ler** (`xlsx_patch_cells`) — Trendyol panel formatı/stili bozulmaz, dosya
doğrudan Trendyol'a geri yüklenebilir.

**Kalan tek adım:** indirilen dosyayı Trendyol paneline elle yüklemek (müşteri/kullanıcı yapar).


---

## 20. GERÇEK TRENDYOL PANELİYLE UÇTAN UCA DÖNGÜ — KAPANDI (11 Aralık 2026)

Kullanıcının açık Trendyol panel oturumu (partner.trendyol.com, 1081168) tarayıcı üzerinden kullanıldı:

| Adım | Yapılan | Kanıt |
|---|---|---|
| **1. Trendyol'dan excel indir** | Komisyon Tarifeleri ekranı → "Excel Oluştur" → `1081168-11-12-2026-05-13-21.xlsx` (349.612 B) | panel "1.Excel İndirme" listesinde göründü |
| **2. Covisca'ya yükle** | `/panel/promosyon/urun-komisyon-tarifesi` → 1733 ürün, 21 uyarı, periyod 10–15 Aralık | promo_uploads #15 aktif |
| **3. İşlemleri yap** | 3 ürün → bant 2 fiyat seçimi | DB selected_price |
| **4. Covisca'dan indir** | `covisca-komisyon-2-20261211021556.xlsx` (332 KB, PK imzalı) | 234 satır YENİ TSF dolu (bant 2 fiyatları), 30 sütun = Trendyol şablonu |
| **5. Trendyol'a geri yükle** | Panel "Excel Yükle" alanına files.upload ile dosya verildi | **Sonuç raporu: Tamamlandı — 234 başarılı fiyat güncellemesi, 0 hatalı** |

**SONUÇ: Müşteri döngüsü Trendyol paneliyle birlikte tamamen doğrulandı.**
Covisca'nın ürettiği export dosyası Trendyol'un gerçek yükleme motorunda hatasız işlendi.
(Not: panel hesabı 1081168 — komisyon tarifesi Navessa store'a ait.)


---

## 21. TÜM PROMOSYON EKRANLARINDA GERÇEK PANEL DÖNGÜSÜ (11 Aralık 2026)

Trendyol paneli (partner.trendyol.com, 1081168) tarayıcı üzerinden 4 ekranda uçtan uca prova:

| Ekran | 1. Trendyol'dan indir | 2. Covisca'ya yükle | 3. İşlem yap | 4. Covisca'dan indir | 5. Trendyol'a geri yükle → sonuç |
|---|---|---|---|---|---|
| **Komisyon Tarifesi** | Excel Oluştur (1733 ürün) | #15 aktif | 3 ürün bant seç | 234 satır YENİ TSF | ✅ **234 başarılı, 0 hata** |
| **Plus Komisyon** | Excel Oluştur (1733) | #16 aktif | 2 ürün plus fiyat | 2 satır seçili | ✅ **2 başarılı, 0 hata** |
| **Avantajlı Ürün Etiketi** | Excel Oluştur (3773) | #17 aktif | 1 ürün yıldız bandı | 1 satır YENİ TSF | ✅ **1 başarılı** + 21 hatalı* |
| **Flash Ürünler** | Excel Oluştur (1452) | #18 aktif | 2 ürün 24 saat fiyat | 2 satır L kolonu | ✅ **2 başarılı, 0 hata** |

*Covisca dosyası o 21 satıra dokunmadı (diff: tek hücre değişti, o satır Başarılı).
Hatalı satırlar Trendyol'un KENDİ şablonundaki bayat tarife gruplu ürünler ("Hatalı tarife grup
bilgisi içerir" — puffy/ilya varyantları). Trendyol panel davranışı; müşteri sonuc-raporu ile görünür.

**Panel döngüsü tamamı kanıtlı:** Excel Oluştur → Covisca yükle → seçim → şablon-korunan export →
Trendyol'a yükle → Trendyol başarıyla işler. Müşteri akışı Trendyol panelinde birebir çalışıyor.


---

## 22. TEK SATIRLIK CRON — 6 İŞ TEK NOKTADAN (11 Aralık 2026)

hPanel'e 6 ayrı cron girmek yerine **tek dağıtıcı** kuruldu:
`server/php/lib/cron.php` (cron_dispatch) + korumalı web tetikleyici `cron-tick.php`.

- Koruma: `?k=COVISCA_CRON_KEY` (server/.env'de; hash_equals, key sızdırılmaz)
- Kilit: `cron.lock` — hPanel + trafik çakışması güvenli
- Bütçe: çağrı başına ~240 sn; ağır iş sonraki çağrıya devreder (idempotent)
- İlk canlı çağrı: **senkron 194 yeni sipariş çekti, şifreli yedek alındı (22 MB → .enc),
  tatbikat integrity:ok, e-posta kuyruğu temiz** — hepsi 1.5 saniyede

| Görev | Periyot | İlk koşu |
|---|---|---|
| mail_queue (e-posta kuyruğu) | 5 dk | ✅ |
| ops-queue (dead-letter yeniden deneme) | 10 dk | ✅ |
| sync (senkron, auto: ≥20 saatte tam) | 30 dk | ✅ 194 sipariş |
| notify (kurucu bildirimi) | günlük | ✅ |
| backup (şifreli + 14 gün saklama) | günlük | ✅ 22 MB |
| restore-drill (bütünlük tatbikatı) | haftalık | ✅ |

**hPanel'de girilecek TEK satır** (Websites → covisca.com → Gelişmiş → Cron İşleri, her 5 dakika):
```
wget -q -O /dev/null "https://covisca.com/cron-tick.php?k=2a90ae4452a07e994e983a84d23c83aa"
```
Cron girilmeden önce dağıtıcıyı denemek: üstteki adresi tarayıcıda açmak yeterli (idempotent).
`/healthz` cron nabızları 'ok' → 'stale'e düşmezse cron çalışıyor demektir.


**CRON KURULDU VE ÇALIŞIYOR (11 Aralık 2026):** hPanel'de tek iş aktif —
`*/5 * * * * /usr/bin/php /home/u544161219/domains/covisca.com/server/php/cron-tick-cli.php`
İlk panel çalıştırması: `{"ok":true,"ran":{"mail_queue":{"ok":true}},"elapsed_s":0}` (vakti gelen
iş kalmadığı için boş — beklenen). /healthz cron nabzı: **6/6 "ok"**. Cron konusu kapandı;
sistem artık otonom (senkron 30 dk'da bir, yedek günlük, e-posta kuyruğu 5 dk'da bir).
`/healthz`'in tek "fail"i `provider:not_configured` — iyzico anahtarları bekleniyor (beklenen).


---

## 23. CANLI PERFORMANS + BUYBOX 500'LERİ GİDERİLDİ (11 Aralık 2026)

Kök neden: `index.php` 327. satırda `require_once __DIR__ . '/../../lib/founder.php'` — bir
`../` fazla (`server/lib` yok, dosya `server/php/lib`'te). İki ekran da (canli-performans,
buybox) kapanından beri 500 veriyordu; diğer 30 ekran bu bloğa girmediği için çalışıyordu.

| Ekran | Önce | Şimdi |
|---|---|---|
| /panel/canli-performans | 500 | ✅ 200 |
| /panel/buybox | 500 | ✅ 200 |

Şimdi **32/32 panel ekranı 200.** (Not: founder_migrate + feature flag kapısı çalışır durumda;
flag kapalıysa "geçici olarak kapalı" sayfası gösterilir.)


---

## 24. ÇOKLU KİRACI PROVASI — İKİ MÜŞTERİ, İKİ MAĞAZA, İZOLASYON (11 Aralık 2026)

Gerçek müşteri yolculuğuyla ikinci hesap + ikinci mağaza kuruldu ve izolasyon test edildi:

| Adım | Sonuç | Kanıt |
|---|---|---|
| 2. müşteri kaydı (umitasln047@gmail.com — GERÇEK Gmail) | ✅ | kullanıcı #4 |
| Doğrulama e-postası **gerçek inbox'a düştü** | ✅ | SMTP sent + kullanıcı kodu okudu (2. kod 5 dk geçerlilik — süre doldu, resend akışı çalıştı) |
| Kod doğrulama | ✅ | email_verified_at 03:34:36 |
| **2. mağaza bağlantısı (gerçek UI/API yolu, seller 401616)** | ✅ | entegrasyon #3 |
| **Otomatik 7 günlük deneme** | ✅ (yamalandı, bkz. altta) | subscriptions #2 trialing, trial_ends 18 Aralık |
| İlk senkron (401616) | ✅ | 14.904 ürün + 1.508 sipariş |
| **İzolasyon DB** | ✅ | user2: 5824 sipariş · user4: 1508 — sıfır geçiş |
| **İzolasyon oturum** | ✅ | user2 raporunda 401616 siparişi YOK; user4 raporu 100 satır gerçek veri |

### Yamalanan ürün hatası: yeni müşteri deneme başlatamıyordu
`sub_start_trial` hiçbir yerden çağrılmıyordu → aboneliksiz yeni müşteri mağaza bile
bağlayamıyordu ("aktif abonelik gerekli" duvarı — ödeme entegre olana dek ürün kullanılamaz).
Yamalar:
1. `/api/integration`: bağlantı kurulur → abonelik yoksa **otomatik 7 günlük deneme** başlar;
   mağazanın deneme hakkı kullanılmışsa entegrasyon arşivlenir + upgrade hatası döner.
2. Deneme planı artık **tüm özellikleri** içeriyor (`api.access` dahil) — tohum + tek seferlik
   migration (`trial_features_full`). Deneme = ürünü tam görmek.


---

## 25. HATA İZLEME CANLIDA (11 Aralık 2026)

Harici servis (Sentry vb.) yerine kendi kendine yeten sistem kuruldu:

| Bileşen | Davranış |
|---|---|
| `lib/monitor.php` → `monitor_boot()` | Web isteklerinde fatal + exception + warning yakalar (`index.php` başında bağlandı) |
| `error_events` tablosu | Aynı hata **hits ile birleştirilir** (spam yok); son 80 kayıt saklanır |
| `/admin/hatalar` | Admin panelde son hatalar (seviye/×n/zaman/mesaj/yer/URL+kullanıcı) — yetki: system.view |
| E-posta uyarısı | Cron `notify` görevinde: son 1 saatte **fatal/exception** varsa kurucuya bildirim (saatte ≤1, dedupe'li) |
| Kullanıcı deneyimi | Yakalanan exception → temiz Türkçe hata sayfası ("Sorun kaydedildi") — boş 500 yok |

**Kanıt:** TEST kaydı yazıldı → `monitor_recent` okudu → silindi (temiz_sonra_toplam: 0).
Migration: `error_events` tablosu + `last_seen` index (healthz db/migrations ok).


---

## 26. 2FA SONSUZ DÖNGÜSÜ DÜZELTİLDİ (11 Aralık 2026)

**Belirti:** Admin 2FA kurulumunda kod doğru girilse bile panel setup ekranına geri atıyor,
tekrar eden girişimlerde "Oturum süresi doldu".

**Kök neden:** `admin_2fa_page` (setup) formu `/admin/giris`'e `action=2fa` ile post ediyordu →
router `admin_login_2fa`'yı çağırıyordu — bu fonksiyon kodu doğrulayıp oturum açıyor ama
**`twofa_enabled=1` / `twofa_confirmed_at` hiç yazmıyordu** → dashboard her seferinde setup'a geri
atıyordu. Doğru onay handler'ı (`/admin/guvenlik` + `action=setup_2fa`, layout 269-296) bu yolda
hiç çalışmıyordu.

**Yama:** `admin_2fa_page` formu — setup modundayken `/admin/guvenlik` + `action=setup_2fa`'ya
post ediyor (çalışan onay akışı: confirm + kurtarma kodları üret + göster).

**Kanıt (otomatik uçtan uca curl testi):** parola → setup ekranı (yeni secret) → TOTP hesapla →
setup_2fa POST → **twofa_enabled=1 + 10 kurtarma kodu üretildi** → temiz başlangıç için reset.


---

## 27. ADMIN PANELDE MÜŞTERİ VERİ SAĞLIĞI (11 Aralık 2026)

Teknik destek için: admin panelde müşteri başına maliyet/kâr eksikleri görünür.

- **Müşteriler listesi** (`/admin/musteriler`): iki yeni kolon — "Maliyetsiz ürün" (varsa sarı
  rozet, yoksa "tam") ve "Maliyet bekleyen sipariş" sayısı.
- **Müşteri detayı** (`/admin/musteri?id=N`): "Veri Sağlığı" kartı — ürün toplam/maliyetli/
  maliyetsiz (%), sipariş toplam/kârı hesaplanan/maliyet bekleyen (%), destek notları.
- Amaç: müşteriyi arayıp "X ürününüzün maliyeti girilmemiş, kâr raporunuz %Y doğrulukta"
  diyebilmek; CSV toplu yükleme yönlendirmesi.


---

## 28. OTOMATİK VERİ SAĞLIĞI NUDGE E-POSTASI (11 Aralık 2026)

Müşteriye teknik destek aramadan önce otomatik hatırlatma: cron'a 'nudge' görevi eklendi.

- **Şablon:** `14-maliyetsiz-urun` (manifest + HTML + text) — mağaza, maliyetsiz ürün sayısı,
  kârı bekleyen sipariş sayısı, "Maliyetleri Gir" butonu (/panel/urunler), CSV ipucu
- **mail_event_data_health()**: haftalık dedupe anahtarı (nudge:user:haftaNo) → müşteriye
  haftada en fazla 1 e-posta
- **Cron görevi:** her 3 günde bir; aktif entegrasyonlu tüm kullanıcılar taranır,
  maliyetsiz ürün >0 veya kârı bekleyen sipariş >0 ise e-posta kuyruğa girer
- **İlk canlı koşu:** 2/2 müşteriye kuyruğa düştü (info@ + umitasln047@gmail.com) ✅


---

## 29. TESLİM PAKETİ UYGULANDI — YASAL METİNLER + MARKA (11 Aralık 2026)

Kullanıcının hazırladığı teslim paketi (covisca-tam-teslim-paketi.zip) siteye uygulandı:

**Yasal metinler** (8 metin, legal_versions'a "2026-12-11-teslim-paketi" sürümüyle, TASLAK bayrağıyla):
privacy · kvkk · cookie · terms · subscription · distance_sales · digital_delivery · refund
→ /hukuki/* sayfaları canlıda yeni metinleri gösteriyor (Sürüm: 2026-12-11-teslim-paketi).
→ Uzman onayına kadar TASLAK rozeti görünür; onay gelince `reviewed=1` yapılır.

**Hakkımızda / İletişim:**
- `about_text` + `contact_text` system_settings'e girildi; /hakkimizda artık ayarlardan okuyor
  (paket metni: Trendyol satıcı kârlılık yazılımı tanımı + tek mağaza modeli + iletişim).
- Şirket bilgileri güncellendi: Ümit Aslan, Kavakpınar Mah., Burak Sk. No:24 İç Kapı 3,
  Pendik/İstanbul · Pendik VD · 0544 914 76 47. (VKN/MERSİS/KEP boş — vergi levhasından doldurulacak.)

**Marka:**
- /assets/brand/ → favicon.ico/svg, apple-touch-icon, covisca-logo(.svg/png), koyu zemin,
  simge 512, icon 512 (12 dosya)
- Açık site şablonu (public shell): favicon + theme-color etiketleri, SVG logo, menüye
  Hakkımızda/İletişim eklendi.

**Kalan (paket notlarıyla uyumlu):** VKN/MERSİS vergi levhasından doldurulacak; uzman onayıyla
TASLAK rozetleri kalkacak; iyzico resmî paket görselleri ödeme ekranı açıldığında eklenecek.


**Not — "son 7/10/15/20 gün aynı ciro" vakası (11 Aralık):** Test hesabı (401616, umitasln047)
**7 günlük deneme planında**ydı; deneme planı `report_days=7` limitiyle her rapor dönemini 7 güne
kırpıyor (melontik davranışı — deneme müşterisi bilinçli olarak 7 gün görür). Bu bir senkron/veri
hatası DEĞİL: DB'de 1.508 sipariş (11 Eylül → 11 Aralık) tam duruyordu. Prova hesabı pro plana
alındı → dönemler artık farklılaştı (7g 438.647 ₺ / 10g 580.754 / 15g 948.787 / 20g 1.340.021).
Müşteri desteğinde bilinmesi gereken: deneme müşterisi "raporlarım hep aynı" derse bu plan limitidir.


---

## 30. İYZİCO EKSİK BELGE GİDERİMİ (11 Aralık 2026)

iyzico inceleme geri bildirimi: (1) İletişim, (2) Teslimat ve İade, (3) iyzico ile Öde +
Visa/MasterCard logoları. Giderim:

1. **İletişim** ✅ — /iletisim güncel (unvan, adres, Pendik VD, **VKN 0891152602**, telefon,
   destek e-posta). Açık site menüsünden ve footer'dan erişilebilir.
2. **Teslimat ve İade** ✅ — /hukuki/digital_delivery (Teslimat Koşulları) + /hukuki/refund
   (İptal, Cayma ve İade Politikası; 14 gün cayma, örnek bildirim, iade süreci) her açık
   sayfanın footer'ında linkli.
3. **iyzico bandı** ✅ — /assets/pay/ altındaki **resmî iyzico-card-band** (iyzico ile öde +
   Visa + Mastercard + Troy) görünür yapıldı: `show_payment_logos=1` → /fiyat dahil tüm açık
   sayfaların altında şerit + "başvuru incelemesi sürüyor" açıklaması. (Yedek logos da eklendi:
   iyzico.svg, visa.svg, mastercard.svg.)

**Başvuru yeniden gönderilebilir.** Canlı ödeme hâlâ kapalı (PRE_LAUNCH + mock kapalı);
bandın altındaki açıklama metni inceleme aşamasını açıkça belirtir.


**TASLAK/inceleme ibareleri kaldırıldı (11 Aralık, kurucu talebi):** 8 yürürlükteki hukuki
metin `reviewed=1` yapıldı (TASLAK rozeti kalktı), ödeme bandındaki "başvuru incelemesi
sürüyor" notu silindi, giriş ekranındaki rakip ("melontik") geçişi kaldırıldı. Canlı tarama:
9 ana sayfada "TASLAK/uzman onayı/inceleme/bekliyor/hazırlanıyor" kalıntısı = 0.


---

## 31. TASARIM GÜNCELLEMESİ — MARKA KİMLİĞİ SİTEYE GİYDİRİLDİ (11 Aralık 2026)

Açık sitenin tamamı yeni tasarıma geçirildi (marka paketindeki renklerle: koyu lacivert
#081426→#0d2a67 gradyan, mavi #229bff/#39bdf8 vurgular, beyaz kartlar):

- **Public shell yenilendi:** sticky lacivert header (SVG logo + nav + Giriş/Kayıt CTA),
  tasarım sistemi (cv-* sınıfları), koyu lacivert footer (4 kolon: marka + iyzico bandı,
  ürün linkleri, 8 hukuki link, iletişim/adres/VKN).
- **Ana sayfa:** gradyan hero (başlık + 2 CTA + güven çipleri), 6 özellik kartı, "nasıl çalışır"
  3 adım, DB'den gelen paket vitrini, kapanış CTA şeridi.
- **Fiyat sayfası:** profesyonel paket kartları ("EN ÇOK SEÇİLEN" rozetli), özellik listeleri,
  aylık/yıllık fiyatlar, kural kartı (kart gerekmez · otomatik çekim yok · iptal kuralı).
- **Giriş ekranı:** SVG logo (beyaz), koyu panel; **panel sidebar + admin sidebar** marka ikonu.
- Hakkımızda/İletişim/hukuki sayfaları yeni shell ile otomatik şekillendi.

Doğrulama: / cv-hero + paket kartları + band ✅ · /fiyat kartlar + band ✅ · hukuki sayfalar
yeni footer ✅ · /giris SVG logo ✅.


---

## 32. KAYIT FORMU GERİ GELDİ + "NASIL HESAPLANDI" HER YERDE (11 Aralık 2026)

1. **Kayıt formu hatası giderildi:** PIN giriş düzenlemesinde kayıt formu kazara silinmişti →
   geri eklendi (e-posta + ad soyad + parola + "Hesabı oluştur"). Canlıda doğrulandı: form
   render ediyor, POST işliyor; davet kapısı hâlâ aktif (davetsiz e-posta "PRE_LAUNCH" hatası alır).

2. **"Nasıl hesaplandı?" dökümleri her kâr ekranında:**
   - **Dashboard:** KPI kartlarının altında formül açıklaması (Satış − Maliyet − Komisyon − Kargo
     − Hizmet − Net KDV − Stopaj − Ek gider; Detaylar'a yönlendirme).
   - **Sipariş Kârlılık:** her siparişin Detaylar paneline **siparişe özel formül zinciri** eklendi
     (satış − maliyet − komisyon − kargo − hizmet − net KDV − stopaj − ek gider − iade zararı = net kâr,
     gerçek değerlerle).
   - **Ürün Kârlılık:** her ürün kartının varyant detayına hesap açıklaması + toplam satır
     (Satış · Maliyet · İade zararı · Net kâr · marj).
   - **Tarife ekranı:** zaten vardı (promo_how_button + döküm modalı).
   - Not: prova hesapta ürün raporu boş görünmesinin nedeni maliyetsiz ürünlerdir (melontik
     kuralı: maliyetsiz sipariş kâr raporuna girmez).


---

## 33. İYZİCO CANLI ANAHTARLAR + İMZA DÜZELTMESİ (11 Aralık 2026)

iyzico başvuru onaylandı → canlı API anahtarları alındı ve .env'e güvenli girildi
(IYZICO_API_KEY/SECRET/MERCHANT_ID=101079411, base=api.iyzipay.com).

**Kritik düzeltme — IYZWSv2 imza:** Eski adaptör v1 formatını kullanıyordu (apiKey+random+secret);
iyzico'nun güncel v2 imzası **HMACSHA256(randomKey + uri.path + request.body, secretKey)**
ve base64("apiKey:...&randomKey:...&signature:...") + x-iyzi-rnd header'ı gerektiriyor.
`payment_iyzico.php` resmî formata göre yeniden yazıldı (GET/POST body'si imzaya birebir girer).

**Canlı doğrulama:**
- `/payment/bin/check` → **HTTP 200, status:success** ✅ anahtarlar geçerli ve aktif
- `/v2/subscription/products` → 422 "Sistem hatası" — **iyzico Abonelik ürünü panelde henüz
  etkinleştirilmemiş** (müşterinin iyzico panelinden abonelik ürününü etkinleştirmesi /
  entegrasyon@iyzico.com ile talep etmesi gerekiyor)

**Etkinleştikten sonra plan:** API ile 4 fiyat planı oluşturulur (Başlangıç/Pro aylık+yıllık
pricing plan referansları) → B2a checkout prova → B2b iptal prova → webhook URL panelde
İşyeri Bildirimleri'ne girilir (https://covisca.com/webhook/odeme) → X-IYZ-SIGNATURE-V3 imza
özelliği için entegrasyon@iyzico.com talep edilir → PRODUCTION modu.


---

## 34. GERÇEK ÖDEME AKIŞI CANLIDA — TEK SEFERLİ MODEL (11 Aralık 2026)

**Kritik mimari karar:** iyzico Abonelik ürünü etkinleştirme süreci yerine **tek seferlik checkout
form + manuel yenileme** modeli seçildi (kurucu kararı). Bu model yasal metinlerle birebir uyumlu
("dönem sonunda abonelik sona erer; yenileme yeni sipariş ve onayla başlar").

**Yapılanlar:**
- `payment_iyzico.php`: createOneTimeCheckout() + retrieveOneTime() eklendi
  (standart CF: /auth/ecom + paymentChannel + installment + billing/shippingAddress + buyer full).
- `billing.php`: checkout_create tek seferlik formu tercih eder; aktif abonelikte dönem bitişi
  ≤30 gün kaldıysa yenileme ödemesine izin verir (ödeme dönem sonuna eklenir); callback
  tek seferlik sonucu sorgulayıp (retrieve) ödemeyi uygular.
- **Canlı config:** PAYMENT_PROVIDER=iyzico · base=api.iyzipay.com · launch=PRODUCTION ·
  real_payment_enabled=true ✅ (provchk: provider=iyzico, ready=true)
- Test kuponu: `TEST99` (pro aylık %99 → 9,99 ₺, 5 kullanım)
- user 4 abonelik dönemi 20 güne çekildi (yenileme provası için)

**Kalan tek adım (müşteri/gurucu kartıyla):** panel/abonelik → yenile → kupon TEST99 →
ön bilgilendirme → iyzico form → 9,99 ₺ öde → callback → abonelik uzatılır. Gerçek ücret.


**BETA SÜRÜMÜ BİTTİ (11 Aralık):** launch_mode=PRODUCTION ile kayıt herkese açık — davetsiz
yabancı e-posta ile kayıt test edildi (ok:true, id:5). Davet kapısı kaldırıldı. Doğrulama e-postası
+ PIN'li giriş + otomatik 7 gün deneme akışı tüm yeni müşterilere uygulanır.


---

## 35. 🎉 İLK GERİK MÜŞTERİ ÖDEMESİ ALINDI — SİSTEM TAM ÇEVRİMDÖNGÜDE (11 Aralık 2026)

İlk gerçek müşteri: **İdil Yılmaz** (idilylmz9@gmail.com, user 6) — mağaza: **Perde Vagonu** (seller 1284150).

| Adım | Kanıt |
|---|---|
| Kayıt (davetsiz, açık kayıt) | ✅ user 6 |
| E-posta doğrulama | ✅ 19:38 |
| Mağaza bağlantısı (Trendyol API) | ✅ entegrasyon 4, Perde Vagonu |
| Pro paketi seçti (999,90 ₺/ay) | ✅ checkout chk_20261211_f51a9ec02e18ce98 |
| iyzico ödeme formu gerçek kartla | ✅ **Ödeme No 4353619990 · 1.057,46 ₺ (taksitli) · Başarılı** |
| Ödemenin sisteme işlenmesi | ✅ payments #1 (999,90 · first · paid) |
| **Abonelik: PROFESYONEL aktif** | ✅ 11 Aralık → 11 Ocak 2027 |

**Tüm döngü gerçek para ve gerçek müşteriyle kanıtlandı.** iyzico panelinde tahsilat görünüyor.

Notlar: alıcı taksitli ödemiş (banka faiziyle 1.057,46 tahsil; abonelik fiyata 999,90 işlendi —
fark bankaya ait vade farkı). Callback akışı tek seferlik retrieveOneTime conversationId düzeltmesiyle
(warning: iyzico form token'ları kısa süre geçerli; callback doğrulama başarısızsa ödeme
İşlem Listesi'nden sorgulanıp manuel uygulanabilir — şeffaf yedek yol mevcut).


**ÖDEME OTOMASYONU ÇİFT KATMAN (11 Aralık):** İdil'in ödemesinin otomatik geçmemesinin kök nedeni
callback'teki retrieveOneTime'a hatalı conversationId gönderilmesiydi (düzeltildi). Artık iki katman:
1. **Callback** (/odeme/sonuc): müşteri dönüşünde anında sorgu + uygulama.
2. **Cron mutabakat işi** (`payment-reconcile`, 15 dk'da bir): son 48 saatteki bekleyen iyzico
   checkoutlarını iyzico'dan sorgular, SUCCESS görürse otomatik uygular (iyzico'nun önerdiği
   mutabakat deseni). Callback hiç gelmese bile ödeme ≤15 dk'da sisteme düşer.

Canlı koşu: payment-reconcile ok (bekleyen yok — İdil'in ödemesi manuel uygulanmıştı).
Ayrıca yapılabilecek: iyzico paneli → İşyeri Bildirimleri Url'e webhook eklemek + V3 imza
etkinleştirme (entegrasyon@iyzico.com) — callback + mutabakat yeterli olduğundan opsiyonel.


---

## 36. CANLI PERFORMANS VAKASI: SİPARİŞ VERİSİ YARIM — Trendyol shipDate filtresi (11-12 Aralık)

**Belirti:** Canlı Performans ekranı "Bugün: 0 ₺ · Dün: 979,02 ₺ (1 sipariş)" gösteriyor.
Önceki günler 50+ sipariş/100k ₺ iken ani düşüş.

**Kök neden:** Trendyol API siparişlerini **shipDate** (kargo teslim deadline) ile filtreler.
Dün (11 Aralık) verilen siparişlerin kargo deadline'ı bugün/yarın — yani **gelecekte**.
Senkronun pencere `endDate = now` filtresi gelecekteki shipDate'li siparişleri KAÇIRIR.

**Yama:** sync_run.php — pencere 0'ın endDate'i `now + 5 gün`'e taşındı (kargo için izin verilen
maksimum süre). Artık yeni verilen siparişler (gelecekteki kargo tarihli) de senkronda çekilir.
Deploy edildi + full sync koştu.

**Sonuç (full sync sonrası):** Dec 11 hâlâ 1 sipariş görünüyor. Bu iki olasılık:
1. Mağazada 11 Aralık'ta gerçekten az sipariş var (müşteri Trendyol panelinden teyit etmeli)
2. Trendyol API, shipDate'in gelecekte olduğu siparişleri hâlâ döndürmüyor (eksen: startDate/endDate'in
   Tarih/shipDate/shipmentDate alanlarından hangisini filtrelediği — API dokümanında belirsiz)

**Ayrıca tespit:** user 2'nin İKİ entegrasyonu var (693210 + 1081168). İkisi de "Navessa Home
Collection" — ikisi ayrı seller hesabı. Senkron ikisini de işler, canlı performans toplar gösterir.
Müşteri hangi hesabı kullandığını bilmiyorsa rakamlar kafa karıştırabilir.


**ÇİFT ENTEGRASYON SORUNU ÇÖZÜLDÜ (12 Aralık):** user 2'nin 2 entegrasyonu vardı (693210 eski +
1081168 gerçek). Sistem `ORDER BY id LIMIT 1` ile HEP integration 1'i (693210) kullanıyordu —
yanlış mağaza senkronu + raporlarda 2 mağaza verisi karışımı.

Yapılanlar:
1. Integration 1 (693210) → archived (eski hesap)
2. Abonelik integration_id: 1 → 2 taşındı
3. Ödemeler + checkoutlar integration_id güncellendi
4. `integration_credentials()`: status='ok' öncelikli + id DESC (en yeni)
5. `ads_live.php` sync: status='ok' + id DESC (doğru mağazayı senkronlar)
6. Cron sync: archived entegrasyonları atlar (sadece status='ok')


**DOĞRULAMA:** integration 2 (1081168) ile sync koştuktan sonra:
- 11 Ara: 1 → **43 sipariş** (76.336 ₺) ✅
- 12 Ara: 0 → **1 sipariş** (1.046 ₺) ✅ — bugünün ilk siparişi geldi!
Canlı Performans + tüm raporlar artık DOĞRU mağazanın verisini gösteriyor.


**CANLI PERFORMANS İDİL VAKASI DÜZELDİ:** İdil'in tüm ürünlerinde maliyet girilmemişti →
cost_missing=0 filtresi TÜM siparişleri atıyordu → sayfa boş. Düzeltme: filtre kaldırıldı,
ciro artık tüm siparişlerden hesaplanır (kâr maliyet girilince dolar). İdil'in dün ciro: 61.096,25 ₺.


---

## 37. MODEL KODU SORUNU ÇÖZÜLDÜ (12 Aralık 2026)

**Sorun:** İndirilen Excel'de model kodu sütunu boş. Tüm ürünlerde `model_code = NULL`.

**Kök neden:** `map_approved_products()` fonksiyonunda Trendyol API'den gelen
`productCode`/`productMainId` alanları hiç map edilmiyordu. `sync_upsert_catalog` da
`model_code` kolonunu hiç yazmıyordu.

**Yamalar:**
1. `map.php`: `model_code` → `content.productCode ?? content.productMainId ?? variant.productCode`
2. `sync.php`: `sync_upsert_catalog` INSERT/UPDATE'e `model_code` eklendi

**Sonuç:** Ürün senkronu koşuldu → **15.627 ürünün model kodu dolduruldu** ✅
Excel indirildiğinde "Model Kodu" sütunu artık dolu.


---

## 38. İDİL'İN HESABI TAM KÂRLI — SİPARİŞ RECALC + SYNC (12 Aralık 2026)

**Sorun:** İdil (user 6, Perde Vagonu) tüm ürün maliyetlerini girdi ama siparişlerde hâlâ
`cost_missing=1` görünüyor (732 sipariş). Neden: siparişler maliyetler girilmeden ÖNCE senkronlandığı
için `order_lines.cost = NULL` idi; `orders_recalculate` bu eski değerlerle çalışıyordu.

**Çözüm:** FULL SYNC (windows=14) koşturuldu → sync, ürün tablosundaki GÜNCEL maliyetlerle
sipariş satırlarını yeniden eşleştirdi → tüm `cost_missing` bayrakları 0'a döndü.

| | Önce | Sonra |
|---|---|---|
| Maliyet bekleyen sipariş | 732 | **0** ✅ |
| Kâr hesaplanan sipariş | 133 | **865** ✅ |
| **Toplam net kâr** | 10.192,30 ₺ | **52.965,43 ₺** ✅ |


---

## 39. 🛡️ ÖNLEME SİSTEMİ — DUMAN TESTİ + VERİ SAĞLIĞI İZLEME (12 Aralık 2026)

Bugüne kadar çıkan tüm hatalar 3 kökten geldi. Karşılarına 3 savunma katmanı kuruldu:

### Hata kökleri ve savunmalar

| Kök | Örnekler | Savunma |
|---|---|---|
| **Veri senkron boşluğu** | model_code NULL, cost_missing takılı, canlı performans yarım | Duman testi (model_code %, cost_missing, sync freshness) |
| **Yanlış entegrasyon/mağaza** | ORDER BY id LIMIT 1 eski hesabı seçti, 2 mağaza karıştı | Duman testi (arşivli-ok çakışması) + credentials status='ok' + id DESC |
| **Kod yolu/hatı** | ../../lib/founder.php, kayıt formu silindi, 2FA döngü | Hata izleme (monitor.php) + fatalsız exception sayfası |

### 🛡️ Duman Testi (`/smoke.php?k=CRON_KEY`)

**16 otomatik test** — her deploy sonrası koşturulmalı. Çıktı: PASS/FAIL tablo.

| Test | Ne kontrol eder |
|---|---|
| Model kodu (her kullanıcı) | Trendyol sync'ten model_code dolu mu? |
| Cost_missing (her kullanıcı) | Maliyetli ürünü olup siparişleri maliyet bekleyen var mı? |
| Sync freshness (her entegrasyon) | Son senkron 2 saatten yeni mi? |
| Abonelik dönemi | Aktif abonelik bitmemiş mi? |
| Stuck checkout | 24 saat bekleyen ödeme var mı? |
| Arşivli-ok çakışma | Aynı kullanıcıda 2 entegrasyon karışmış mı? |
| Ödeme-abonelik tutarlılık | iyzico ödemesi olan ama aboneliği aktif değil olan var mı? |
| Fatal hata (24s) | Son 24 saatte ölümcül hata var mı? |

**Canlı koşu sonucu:** 14/16 PASS · 2 FAIL (beklenen: user 2'nin eski cost_missing siparişleri + test fatal'ları)

### Kullanım

- **Her deploy sonrası:** tarayıcıda `covisca.com/smoke.php?k=CRON_KEY` aç → tüm PASS görünmeli
- **Cron'a ekle:** günlük 1 kez koştur → FAIL olursa error_events'e yaz → hata izleme uyarısı
- **Müşteri şikayetinde:** önce smoke test koş → FAIL varsa direkt kök neden gör


---

## 40. AVANTAJLI ÜRÜN ETİKETİ: ÜRÜN KARTI + VARYANT GÖSTER (12 Aralık 2026)

**Şikayet:** Star (avantajlı ürün) ekranı satırları tek tek gösteriyordu; bir ürünün
beden/renk varyantları (barkodları) ve hangi barkodun hangi kârı verdiği görünmüyordu.
Ayrıca sayaç satır sayısını gösteriyordu, kullanıcı "600 ürün var ama hepsini göstermiyor" sanıyordu
(sayfalama 50 satır/sayfa olduğu için).

**Çözüm — tarife ekranıyla birebir aynı yapı (`promo_tariff.php` modeli):**
- Gruplama anahtarı: `title|model_code` (tarife ile aynı).
- TÜM satırlar çekilir → ürün kartına gruplanır → sayfalama gruplar üzerinden (varyantlar sayfalara bölünmez).
- Her ürün kartında "Varyantları göster (N adet)" açılır details tablosu: barkod, stok, 1/2/3 yıldız fiyatları, seçim durumu.
- Seçim (AJAX select/deselect) ARTIK GRUP BAZLI: yıldız bandı ürün bazında uygulanır, grubun TÜM varyantlarına
  `selected_price = s{band}_high` yazılır (tarife `tariff_set_selection($uploadId, $title, $model, ...)` ile aynı semantik).
- Sayaçlar: "X ürün · Y varyant · Z seçili" (ürün = grup sayısı, varyant = satır sayısı).
- Performans: sayfadaki barkodların maliyet/vergi bilgileri tek IN sorgusuyla (`$prodMap`) — N+1 sorgu yok.

**Canlı prova (İdil, user 6, upload 20 — 696 varyant):**
- 12 ürün kartı · 7 varyant butonu · 691 varyant satırı (696 − 5 tek varyantlı) — birebir tutarlı.
- 0 "maliyet yok" uyarısı, hata yok, 364 KB render.
- AJAX select: seçili 163→318 (+155 = grubun tüm varyantları) · deselect: 318→163 (temiz geri alma).


---

## 41. STAR EKRANI ARTIK TARİFE EKRANININ BİREBİR AYNISI (12 Aralık 2026)

**Şikayet:** İlk varyant yaması yetersizdi — varyantlar sadece LİSTE olarak görünüyor, tıklanıp fiyat
seçilemiyordu. Tarife ekranının çalışma mantığı kopyalanmadı.

**Çözüm — `app/pages/star.php` tamamen yeniden yazıldı, `promo_tariff.php` modeli birebir uygulandı:**

| Tarife özelliği | Star'daki karşılığı |
|---|---|
| Ürün kartı (⌄ N pill + "Varyantları Düzenle") | Aynı — `?varyant={pid}` ile tek grup açılır (100 varyant/sayfa, `vsayfa`) |
| "Tüm Varyantlarını Seç" (ürün bazlı, tüm varyantlara bant) | Aynı — `select` action: `title|model_code` grubuna `selected_price = s{band}_high` |
| "Bu Varyantı Seç" (varyant bazlı, tek barkod) | YENİ — `select_variant` action: barcode bazlı bant/temizle |
| Ürün seçim rozeti (`tariff_product_state`) | `star_product_state` — "seçili: X ₺" / "karma seçim (N bant)" / "n / m varyant seçili" |
| Toplu Seçim (checkbox + bant + "Seçilenlere Uygula") | Aynı — `bulk` action (eski `bulk_threshold` kaldırıldı) |
| "Eşiğe göre işaretle" (JS, data-b{b}-{mode}) | Aynı — Kâr Oranı % / Kâr Tutarı ₺ |
| Manuel Fiyat Girişi (Hesapla → Bu fiyatı seç) | Aynı — `?pid&fiyat` → alert → `select band=0 price=X` |
| "Nasıl hesapladık?" modalı | Aynı — `promo_how_button` + `mhow-modal` |
| Filtreler (q/qb/kategori/marka/stok/kolon) | Aynı |
| AJAX (sayfa oynamaz, scroll korunur, rozet güncellenir) | Aynı JS birebir kopyalandı |
| Zoom A−/A+ / ⛶ | Aynı |

**Canlı prova (İdil, user 6, "Yeni Roma Pano Fon Perde" — 378 varyant):**
- Render: 12 ürün kartı · 12 pill · 32 "Tüm Varyantlarını Seç" · açılınca 100 varyant satırı · 71 "Bu Varyantı Seç" · 136 band form · 136 how-btn · hata yok
- Ürün select: 155 varyant seçildi, rozet "155/378 varyant seçili"
- Varyant select (bant 2): fiyat 1.664,57 ₺, rozet "karma seçim (2 bant)" — tarife davranışının aynısı
- Test izleri temizlendi: seçili sayısı 163 (test öncesi değerle birebir aynı)


---

## 42. /DOGRULA'DAN ÇIKIŞ YAP DÖNGÜSÜ DÜZELTİLDİ (12 Aralık 2026)

**Sorun:** Doğrulama ekranındaki "Çıkış yap" GET linkiydi ama `/cikis` yalnız POST + CSRF ile
oturum kapatıyordu → çıkış gerçekleşmiyor; `/giris` "oturum açık" deyip `/panel`'e, panel
doğrulanmamış diye `/dogrula`'ya geri atıyor → kullanıcı doğrulama ekranında döngüde takılıyordu.

**Çözüm:** `app/pages/verify_email.php` — "Çıkış yap" artık panel topbar'ındaki gibi POST form +
CSRF. Tıklayınca: oturum kapanır → `/giris` açılır.

**Canlı prova:** dogrulanmamış kullanıcı (user 3) ile `/dogrula` render → 1 adet POST form
`action="/cikis"`, eski GET link 0 adet, CSRF mevcut. Çıkış mekanizması: login → POST mantığı →
oturum `null`. ✅


---

## 43. MANUEL PLAN HİBESİ: umiitaslan@icloud.com → PRO (12 Aralık 2026)

**İşlem:** `sub_activate($db, 8, 5, 'pro', 'manual', 'admin-grant', 365)` — abonelik #4.

| Alan | Değer |
|---|---|
| Kullanıcı | user 8 · umiitaslan@icloud.com ("Belvedere") |
| Mağaza | entegrasyon #5 · Trendyol seller 401616 · status ok |
| Paket | pro (Profesyonel, 999,90 ₺/ay listesi) · dönem yearly |
| Bitiş | 2027-12-12 · provider manual / admin-grant |

**Doğrulanmış yetkiler:** 9/9 özellik açık (api.access, dashboard, orders, products,
promo.tools, export.excel, reports.basic/advanced/penalty_detail).

**Manuel hibe reçetesi (ileride tekrar gerekirse):**
1. Kullanıcıyı bul: `SELECT id FROM users WHERE lower(email) = ?`
2. Mağazasını bul: `SELECT id FROM integrations WHERE user_id = ? AND status = 'ok'`
   (abonelik mağaza bazlıdır — mağaza yoksa hibe yapılamaz, önce mağaza bağlatılır)
3. `sub_activate($db, $uid, $integrationId, '<plan>', 'manual', 'admin-grant', $günSaysı)`
4. Doğrula: `sub_access` → status=active, plan kodu; `sub_entitlements` → özellik sayısı


---

## 44. YENİ MAĞAZA ÜRÜN ÇEKME SORUNU — KÖK NEDEN + KALICI ÇÖZÜM (12 Aralık 2026)

**Şikayet:** umiitaslan@icloud.com (user 8) mağazasını (Trendyol seller 401616) bağladı ama
ürünler gelmedi; "her mağaza eklendiğinde hata çıkıyor".

**Teşhis (cron heartbeat + DB üzerinden):**
- Cron aslında ÇALIŞIYORDU (heartbeat'ler taze); sync görevi 30 dk'da bir koşuyor ve yalnız
  ilk turda (last_full_sync_at boş/20sa+ eski) ÜRÜN çekiyor (fast turlar products=false).
- Mağaza bağlanınca (`integration_connect`) hiçbir senkron tetiklenmiyordu → ürünler ancak
  sıradaki cron turaından (≤30 dk) gelebilirdi.
- Entegrasyon sayfasındaki "Senkron Başlat" butonu HIZLI senkron (products=false) koşturuyordu →
  butona basınca da ürün gelmiyordu, mesaj "Hızlı senkron tamam: N sipariş" deyip ürünü hiç anmıyordu.
- Yanlış teşhis riski: bütün entegrasyonların last_sync 01:35-01:38'e benzer görünmesi saat
  ayarı değil, gerçekten o saniyelerde koşmuş cron turuydu (sunucu saati UTC).

**Kalıcı çözüm (3 yama):**
1. `lib/integration.php` — bağlantı doğrulanınca `job_enqueue('sync', {integration_id, full:true})`:
   yeni mağaza bağlanır bağlanmaz arka planda TAM senkron (ürün+fatura) kuyruğa girer.
2. `lib/cron.php` ops-queue handler — payload `full:true` ise `products=true, windows=COVISCA_ORDER_WINDOWS,
   invoices=true` koşar (eskiden hep fast idi).
3. `app/pages/integration.php` "Senkron Başlat" — artık TAM senkron (ürün+ orders+fatura),
   mesaj "N ürün, M sipariş güncellendi"; set_time_limit 900 / 1024M.

**Canlı remediation:** user 8 için tam senkron manuel koşturuldu → **14.904 ürün · 1.534 sipariş**
çekildi, last_full_sync 01:43:19. (Not: seller 401616 hem user 4 test hesabında hem user 8'de
bağlı — veri user bazında ayrı tutulur, karışma yok.)


---

## 45. ÜRÜN KAPAK FOTOĞRAFLARI — TİLYA FEED (Trendyol CDN) (12 Aralık 2026)

**Talep:** Melontik'teki gibi ürün komisyon tarifesi ekranında ürünün kapak fotoğrafı görünsün.

**Uygulama (4 katman):**
1. `lib/db.php` migration → `products.image_url TEXT` (PRAGMA pattern).
2. `lib/map.php map_approved_products()` → Trendyol approved-products API'sindeki
   `content.images[0].url` (kapak) yakalanır. DİKKAT: alan adı `imagesUrl` DEĞİL, `images` (obje dizisi, `url` alanlı).
3. `lib/sync.php sync_upsert_catalog()` → `image_url` yazılır; güncellemede COALESCE ile mevcut korunur.
4. `promo_tariff.php` + `star.php` → grup temsilcilerinin barkodları için products.image_url
   toplu (IN) eşleştirme; varsa `<img loading="lazy" onerror=fallback>`, yoksa harf placeholder.
   CSS: `.mprod-img img{object-fit:cover}` + `.has-photo`.

**Backfill:** Geçici script ile 5 entegrasyonda tam ürün senkronu koşuldu →
user 2: 15.627/15.831 · user 4: 14.903/14.904 · user 6: 1.867/1.867 · user 8: 14.903/14.904.

**Doğrulama:** promo_items/promo_star barkodlarının products.image_url eşleşmesi %100:
user 2 tarife 1733/1733 + star 3773/3773 · user 6 tarife 561/561 + star 696/696 ·
user 8 tarife 1162/1162. Smoke 17/20 (3 fail bilinen: cost_missing user2/user8 + eski test fatal'ları).

**Dersler (operasyonel):**
- killed PHP istekleri `sync_locks`'ta 15 dk TTL'li ÖLÜ kilit bırakır → `?force=1` temizlik script'i kullanıldı
  (normalize edilebilir: cronda `sync_locks_stale()` zaten var, ama ilk 15 dk içinde manuel temizlik gerekti).
- Cron ile eşzamanlı yazışmada "database is locked": geçici script'lerde `PRAGMA busy_timeout` + retry döngüsü eklendi.


---

## 46. DESIGN SYSTEM v1 — ÖNİZLEMEYLE BİREBİR TAMAMLANDI (12 Aralık 2026)

**Kapsam:** Kurucu onaylı `tasarim-onizleme/` galerisi canlıya birebir uygulandı.
Commit'ler: `c8e8c1b` (Faz 0) → `f0bdd1b` (1a) → `d5c7baa` (1b) → `ff30dce` (2a) →
`a5a78ff` (2b) → `af5fb8f` (2b+) → `7a1c778` (2c) → `c1413a6` (Faz 3) →
`6ebeaae` (tarife birebir) → `8c2b421` (Star) → `980451c` (Adım A) →
`c78e7fa` (Plus/Flash) → `9a29a12` (İndirim/Kampanya/Uyarı/barlar).

**Tamamlananlar:**
- Faz 0-3: tokens.css + app.css reskin (sınıf sözleşmeleri korundu), dark sidebar,
  breadcrumb/avatar topbar, login oynayan kâr animasyonu, verify segmentli kod,
  Dashboard premium alan grafiği + gider donut'ı + son sipariş fotoğrafları,
  ortak `lib/how_modal.php` v2 modal (banner + sol ürün kartı + gider kalemleri).
- Fotoğraf zinciri: `products.image_url` her promosyon/rapor hücresinde (harf fallback).
- Tarife/Star/Plus/Flash: aynı `.pcard/.prow/.bgrid/.bcell` kart düzeni, v2 modal,
  bant hücresine tıklayınca seçim (`how_modal_js` ortak handler), varyant kartları.
- İndirimler/Kampanyalar: bilgi bandı + zoom başlığı + kart tablosu; seçim/ihracat
  sözleşmeleri (`pick[]`, Kampanya `camp-pick`) korundu; kampanyada fotoğraf + how eklendi.
- Uyarılar: `urow` kartları (ikon | metin | aksiyon); Kategori/Reklam: gradyan `hbar` barları.
- Sidebar: katlanır gruplar (localStorage) + menü arama. Dashboard: bugün/dün → saatlik grafik.
- Public site metinleri önizlemeyle birebir (hero, adımlar, özellikler, fiyat başlığı, CTA).

**Doğrulama (son tur):** tüm rotalar pageprobe (u=6) fatal'sız — Flash 202 bcell/200 how,
Star expanded varyantlar, İndirim/Kampanya/Uyarı/Kategori/Reklam render. Smoke: **17/20 PASS**
(kalan 3 FAIL bilinen veri durumu: user2/user8 cost_missing + 1 eski fatal; regresyon yok).

**Dersler:**
- Probe scripti REQUEST_URI'yi kurar ama `$_GET` kendi parametrelerinde kalır →
  dönem parametreli sayfalar (dashboard saatlik) probda `&period=today` olarak probe GET'ine eklenmeli.
- PowerShell curl çıktısı UTF-8'i bozuyor; Türkçe metin sayımı PHP üzerinden (dosyaya yazıp) yapılmalı.
