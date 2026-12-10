# covisca — Super Admin Paneli Denetimi

**Tarih:** 10 Aralık 2026
**Kapsam:** `/admin` (müşteri panelinden bağımsız), `lib/admin.php`, `app/admin/*`
**Kimlik:** ayrı oturum çerezi (`covisca_admin`), ayrı `admin_users` tablosu, zorunlu TOTP 2FA,
rol bazlı izin, kritik işlemlerde yeniden doğrulama, değişmez denetim kaydı.

---

## 1. Mimari

```
/admin/giris → parola → (2FA yoksa kurulum) → TOTP → oturum
                     │
                     └─ admin_session_start(): session_name('covisca_admin')  ← müşteri oturumundan AYRI
/admin/*  → admin_require(izin) → modül
             ├─ rol/izin: admin_role_permissions
             ├─ 2FA zorunlu (twofa_enabled=1)
             └─ kritik işlem: admin_reauth_require() (10 dk parola penceresi)
```

**Ayrım kanıtı:** admin oturumunda `$_SESSION['user_id']` yoktur; `covisca_current_user()` null döner.
Müşteri oturumu `/admin` için yetki vermez (ayrı çerez adı + ayrı tablo).

---

## 2. Veritabanı (additive, mevcut veri korunur)

| Tablo | Amaç |
|---|---|
| `admin_users` | Yönetici kimliği, rol, 2FA, aktiflik |
| `admin_role_permissions` | Rol → izin (DB'de, kodda sabit değil) |
| `admin_audit` | Her yönetici işlemi (append-only) |
| `support_tickets` / `support_messages` | Destek talepleri + yanıtlar + SLA |
| `announcements` | Duyurular (hedef kitle, yayın) |
| `help_articles` | Yardım merkezi içerikleri |
| `legal_versions` | KVKK/gizlilik/şartlar sürümleri |
| `system_settings` | Bakım modu, site adı, sürüm, e-posta tetikleyicileri |
| `expenses` / `provider_fees` | Giderler ve ödeme komisyonları |
| `cron_heartbeats` | Cron çalışma kayıtları |
| `deploy_history` | Sürüm/deployment geçmişi |
| `account_deletions` | KVKK silme planı (30 gün) |
| `referrals` | Referans kodları |

Ek kolonlar: `subscriptions.cancel_reason`, `users.marketing_consent`.

---

## 3. Modül durumu (kanıtlı)

| # | Modül | Durum | Kanıt |
|---|---|---|---|
| 1 | Dashboard (üye, aktif, deneme, ücretli, mağaza, MRR, ARR, CAC, LTV, churn, dönüşüm, büyüme) | ✅ | Metrik testleri: MRR 600, ARR 7200, CAC 500, churn %33,33, LTV 900 |
| 2 | Müşteri yönetimi (arama/filtre/detay, uzatma, deneme, özel fiyat, askı, oturum sonlandırma, KVKK export/silme) | ✅ | 103 servis + 32 HTTP kontrolü |
| 2b | Müşteri adına süreli destek erişimi (impersonation) | ❌ | **Yok** — gerekçeli/süreli erişim akışı henüz yazılmadı |
| 3 | Paket yönetimi (dinamik paket, fiyat, özellik, limit, sağlayıcı ref, mevcut fiyat koruma) | ✅ | Fiyat değişiminde abone snapshot'ı korunuyor |
| 4 | Kampanya merkezi (kupon yüzde/sabit, tarih, limit, paket; referans kodu) | ✅/⚠️ | Kupon tam; referans ödülünün faturaya otomatik yansıması yok |
| 5 | Finans (gelir, iade, komisyon, gider, vergi öncesi, CSV, mutabakat) | ✅/⚠️ | Yerel mutabakat çalışıyor; iyzico ekstre karşılaştırması anahtar bekliyor |
| 6 | E-posta (13 şablon, önizleme, test, SMTP, kuyruk/retry, tetikleyici) | ✅/⚠️ | Şablon/kuyruk/tetikleyici test edildi; duyuru e-posta gönderimi servis var, buton yok |
| 7 | Trendyol entegrasyon (durum, son senkron, hata, maskeleme, manuel senkron) | ✅/⚠️ | Maskeleme + reauth + audit; mağaza başına API hız metriği yok |
| 8 | Sistem (DB sağlık, cron, kuyruk, hata, yedek listesi, bakım modu, deploy) | ✅/⚠️ | Bakım modu 503 kanıtlandı; geri yükleme UI'da yok (CLI) |
| 9 | CRM (mağazasız, deneme biten, ödemede kalan, hareketsiz, churn) | ✅ | 5 segment test edildi |
| 10 | Destek (talep, yanıt, öncelik, atama, SLA) | ✅/⚠️ | Admin akışı tam; müşteri tarafı destek ekranı yok |
| 11 | Personel (roller, 2FA zorunlu, reauth, denetim) | ✅/⚠️ | RBAC/2FA/reauth testleri; audit DB seviyesinde değişmez değil (hash zinciri yok) |
| 12 | Site (ayarlar, duyuru, yardım, sözleşme sürümleri, fiyat) | ✅/⚠️ | İçerik yönetimi tam; public yardım/fiyat sayfaları DB'den beslenmiyor |

---

## 4. Güvenlik

| Kontrol | Durum |
|---|---|
| Ayrı oturum + ayrı kimlik tablosu | ✅ |
| Zorunlu TOTP 2FA (tüm yöneticiler) | ✅ (RFC 6238 vektörü test edildi) |
| Rol bazlı izin (backend) | ✅ her modül `admin_require(izin)` |
| Kritik işlemde yeniden doğrulama | ✅ iade, fiyat, uzatma, silme, bakım, manuel senkron, personel |
| Denetim kaydı | ✅ `admin_audit` (append-only yazım) |
| Parola politikası | ✅ yönetici min 12 karakter |
| Giriş denemesi sınırı | ✅ ayrı `admin_login` sayacı |
| Hassas veri maskeleme | ✅ satıcı ID ilk 3 hane + `***` |
| Kart bilgisi | ✅ admin tablolarında kart alanı yok |
| Oturum boşta zaman aşımı | ❌ yok |
| Audit değiştirilemezliği (DB) | ⚠️ uygulama düzeyinde; hash zinciri/DB trigger yok |

---

## 5. Test kanıtları

| Test | Sonuç |
|---|---|
| `tests/admin.test.php` | **103 kontrol** (kimlik, 2FA, RBAC, metrik, CRM, KVKK, paket, kupon, finans, destek, site, personel) |
| Admin HTTP akışı | **32/32** (giriş, 2FA kurulumu, 11 modül, müşteri arama/detay/export, reauth, destek, duyuru, bakım, personel, RBAC 403, çıkış) |
| Bakım modu | Müşteri paneli **503** + bakım ekranı; admin girişi **200** |
| Toplam suite | **1.242 kontrol / 31 dosya / 0 hata** |
| Lint | 0 hata · mojibake 0 |

---

## 6. Eksik / test edilmeyen (tamamlanmış sayılmaz)

| # | Eksik | Öncelik |
|---|---|---|
| 1 | Müşteri adına süreli/gerekçeli destek erişimi (impersonation + onay + kayıt) | P1 |
| 2 | Admin oturumunda boşta zaman aşımı / eşzamanlı oturum limiti | P1 |
| 3 | Audit için hash zinciri veya DB trigger ile değiştirilemezlik | P1 |
| 4 | 2FA yedek kurtarma kodları | P2 |
| 5 | Public yardım merkezi / fiyatlandırma sayfası (DB içeriğinden) | P2 |
| 6 | Müşteri tarafı destek talebi ekranı | P2 |
| 7 | Referans ödülünün ödemeye otomatik uygulanması | P2 |
| 8 | Duyuru e-postası gönderim butonu (servis hazır) | P2 |
| 9 | Mağaza başına API hız limiti/429 metrikleri | P2 |
| 10 | Yedekten geri yükleme UI + kayıt tablosu | P2 |
| 11 | iyzico canlı/sandbox doğrulaması (önceki rapor) | P0 |

**Not:** Demo/örnek veri gösterilmez; CAC/LTV gibi metrikler veri yoksa `veri yok` döner.
Gerçek ödeme kayıtları admin panelinden **düzenlenemez**; düzeltmeler iade (audit'li) ile yapılır.

---

## 7. İlk yönetici kurulumu

```bash
php server/php/admin.php create admin@covisca.com "GucluParola-123" "Ad Soyad" super_admin
php server/php/admin.php list
php server/php/admin.php reset2fa 1
php server/php/admin.php purge
```

İlk girişte TOTP kurulumu zorunludur (`/admin/giris` → `/admin/guvenlik?setup=1`).

---

## 8. Aşama 1 — Admin panel sertleştirme kapanışı (10 Aralık 2026)

- **Oturum:** 15 dk idle + 8 saat mutlak; en fazla 5 eşzamanlı oturum; `/admin/guvenlik` üzerinden listeleme ve sonlandırma.
- **Oturum iptali:** rol değişimi, pasifleştirme, parola değişimi ve 2FA sıfırlama mevcut tüm oturumları geçersiz kılar.
- **2FA:** TOTP replay engeli; tek kullanımlık hashli kurtarma kodları; 2FA/kurtarma hız sınırı; secret AES-256-GCM.
- **Audit:** hash zinciri, append-only trigger, dış log, migration backfill, hassas veri redaksiyonu, bütünlük alarmı.
- **CLI:** `admin.php create` parolayı argv’den almaz; Linux/Windows gizli giriş; `admin.php`/`audit.php` web’den 403.
- **Endpoint matrisi:** `ADMIN_ENDPOINT_MATRIX.md` — tüm GET/POST, RBAC, CSRF, reauth, audit gereksinimleri.
- **Rol testleri:** 4 rol (super_admin, tech_support, customer_support, sales) pozitif/negatif izin matrisi.
- **GET güvenliği:** GET ile INSERT/UPDATE/DELETE yok; export’lar yalnızca okuma + audit kaydı.

**Kanıt:** `php server/php/tests/admin.test.php` → 166 kontrol; `php server/php/tests/admin_security.test.php` → 79 kontrol.

**Açık:** Gerçek HTTP tarayıcı otomasyonu ve canlı Hostinger/SMTP doğrulaması yapılmadı.
