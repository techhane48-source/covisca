# covisca — Super Admin Endpoint Matrisi

**Tarih:** 10 Aralık 2026  
**Kapsam:** `server/php/app/admin/*`, `server/php/public/index.php` admin yönlendirmesi, `server/php/admin.php` CLI  
**Yöntem:** Kaynak envanteri + statik kontrol + izole RBAC/oturum testleri (`admin_security.test.php`)  
**Sınır:** Canlı üretim WAF/pentest yapılmadı; HTTP testleri yerel/izole ortamda çalıştırıldı.

---

## 1. Ortak güvenlik kapıları

| Kapı | Uygulama | Kanıt |
|---|---|---|
| Ayrı kimlik | `covisca_admin` çerezi + `admin_users` tablosu | `admin.test.php` müşteri oturumu izolasyonu |
| Kimlik doğrulama | Parola + zorunlu TOTP 2FA | `admin.test.php`, `admin_security.test.php` |
| Oturum zaman aşımı | 15 dk idle + 8 saat mutlak, her istekte `admin_session_touch()` | `admin.test.php` (idle/mutlak), kaynak kontrolü |
| Eşzamanlı oturum | `admin_sessions`, en fazla 5 aktif; liste/sonlandırma | `admin.test.php` |
| RBAC | `admin_require($db, $perm)` / `admin_can()` | 4 rol pozitif/negatif matrisi |
| CSRF | Tüm POST gövdelerinde `admin_csrf_valid()` | `admin_security.test.php` statik kontrol |
| Reauth | Kritik mutasyonlarda `admin_reauth_require()` / `admin_reauth_ok()` | Aşağıdaki matris |
| Audit | `admin_audit()` hash zinciri + append-only trigger + dış log | `admin.test.php`, `audit.php verify` |
| GET güvenliği | GET yalnızca okuma/indirme; GET ile INSERT/UPDATE/DELETE yok | `admin_security.test.php` statik kontrol |

> Not: `/admin/cikis` GET ile oturumu sonlandırır. Bu bir **veri mutasyonu değildir**; yalnızca oturum durumunu değiştirir ve CSRF riski taşımaz. İstenirse POST’a taşınabilir.

---

## 2. Rotalar ve gereksinimler

| Rota | Metot | RBAC izni | CSRF | Reauth | Audit | Not |
|---|---|---|---|---|---|---|
| `/admin/giris` | GET | — (public) | — | — | login denemeleri güvenlik olayı | 2FA adımı aynı rotada |
| `/admin/giris` | POST | — (public) | ✅ | — | `admin.login`, başarısız giriş olayı | Rate limit + 2FA throttle |
| `/admin/cikis` | GET | — (oturum) | — | — | — | Oturum iptali (`admin_sessions`) |
| `/admin` | GET | `dashboard.view` | — | — | — | Dashboard |
| `/admin/guvenlik` | GET | `dashboard.view` (+ `audit.view` audit bölümü için) | — | — | Audit doğrulama görünümü | Oturum listesi her admin’e; audit bütünlüğü yalnız `audit.view` |
| `/admin/guvenlik` | POST | `dashboard.view` | ✅ | reauth kendi parolası | `admin.reauth`, `admin.session_revoke*` | 2FA setup/revoke |
| `/admin/musteriler` | GET | `customers.view` | — | — | — | Arama/filtre |
| `/admin/musteri` | GET | `customers.view` | — | — | `customer.export` (export) | JSON export yalnızca okuma |
| `/admin/musteri` | POST | `customers.view` | ✅ | ✅ kritik aksiyonlar | `customer.extend_*`, `customer.suspend`, `customer.delete_scheduled` | `terminate_sessions` dahil |
| `/admin/paketler` | GET | `plans.view` | — | — | — | Plan listesi |
| `/admin/paketler` | POST | `plans.manage` | ✅ | ✅ | `plan.*`, `admin_audit` | Fiyat/özellik/limit/ref/toggle/create |
| `/admin/kampanyalar` | GET | `coupons.view` | — | — | — | Kupon listesi |
| `/admin/kampanyalar` | POST | `coupons.manage` | ✅ | ✅ | `coupon.*` | Kaydet/toggle/referral |
| `/admin/finans` | GET | `finance.view` | — | — | `finance.export` | CSV export yalnızca okuma |
| `/admin/finans` | POST | `finance.manage` | ✅ | ✅ | `billing_audit`, `finance.*` | Gider/komisyon/iade/mutabakat |
| `/admin/eposta` | GET | `email.view` | — | — | — | Şablon/kuyruk |
| `/admin/eposta` | POST | `email.manage` | ✅ | ✅ | `email.*` | SMTP/test/kuyruk/retry |
| `/admin/entegrasyon` | GET | `integrations.view` | — | — | — | Mağaza durumu |
| `/admin/entegrasyon` | POST | `integrations.sync` | ✅ | ✅ | `integration.sync` | Senkron tetikleme |
| `/admin/sistem` | GET | `system.view` | — | — | — | Heartbeat/yedek |
| `/admin/sistem` | POST | `system.manage` | ✅ | ✅ | `system.maintenance`, `system.deploy` | Bakım/deploy |
| `/admin/crm` | GET | `crm.view` | — | — | — | Segmentler |
| `/admin/destek` | GET | `support.view` | — | — | — | Talep listesi |
| `/admin/destek` | POST | `support.manage` | ✅ | — | `support.*` | Destek yanıtı finansal değil; reauth zorunlu değil |
| `/admin/kurucu` | GET | `system.view` | — | — | `founder.*`, `flag`, `feedback`, `manual_demo` | Aşama 5 kurucu merkezi |
| `/admin/kurucu` | POST | `system.manage` | ✅ | ✅ reauth | aynı | Feature flag/beta/geri bildirim/manuel demo/duyuru e-postası |
| `/admin/personel` | GET | `staff.manage` | — | — | — | Yönetici listesi |
| `/admin/personel` | POST | `staff.manage` | ✅ | ✅ | `staff.*`, `admin.created`, `admin.twofa_reset` | Rol/pasif/parola/2FA |
| `/admin/site` | GET | `site.manage` | — | — | — | Duyuru/yardım/hukuki |
| `/admin/site` | POST | `site.manage` | ✅ | ✅ | `site.*` | Ayarlar/duyuru/yardım/hukuki |

---

## 3. Rol / izin matrisi (özet)

| İzin | super_admin | tech_support | customer_support | sales |
|---|---|---|---|---|
| `dashboard.view` | ✅ | ✅ | ✅ | ✅ |
| `customers.view/manage` | ✅ | — | ✅ | — (view var) |
| `plans.view` | ✅ | — | — | ✅ |
| `plans.manage` | ✅ | — | — | — |
| `coupons.view/manage` | ✅ | — | — | ✅ |
| `finance.view` | ✅ | — | — | ✅ |
| `finance.manage` | ✅ | — | — | — |
| `email.view/manage` | ✅ | ✅ | view | — |
| `integrations.view/sync` | ✅ | ✅ | — | — |
| `system.view/manage` | ✅ | ✅ | — | — |
| `support.view/manage` | ✅ | ✅ | ✅ | view |
| `staff.manage` | ✅ | — | — | — |
| `site.manage` | ✅ | — | — | — |
| `audit.view` | ✅ | ✅ | — | — |

Kanıt: `admin_security.test.php` (4 rol × pozitif/negatif), `admin.test.php` (RBAC + endpoint davranışı).

---

## 4. Bilinen sınırlar / açık noktalar

1. **Gerçek HTTP rol testleri:** Bu matris fonksiyon/izin düzeyinde ve sayfa kaynağı düzeyinde doğrulandı. Ayrı bir tarayıcı otomasyonu veya harici HTTP fuzzing yapılmadı.
2. **`/admin/destek` reauth:** Destek yanıtı finansal/hesap silme değildir; RBAC + CSRF yeterli kabul edildi. İstenirse reauth eklenebilir.
3. **GET export:** Export GET ile çalışır ve `admin_audit`’e **yalnızca audit kaydı** yazar; iş verisi değiştirmez.
4. **Audit dış log:** Aynı sunucudaki `data/audit/admin-audit.log` tek başına yeterli değildir; `audit.php snapshot` + offsite kopya gerekir (bkz. `SECURITY_AUDIT.md`).
5. **CLI:** `admin.php` ve `audit.php` yalnızca CLI’dan çalışır; web’den erişim 403.

---

## 5. Aşama 1 kapanış kontrolü

| Kontrol | Durum |
|---|---|
| Tüm admin GET/POST envanteri | ✅ |
| Her endpoint’te kimlik + RBAC | ✅ |
| POST’larda CSRF | ✅ |
| Kritik mutasyonlarda reauth | ✅ |
| GET ile veri mutasyonu yok | ✅ |
| 4 rol pozitif/negatif | ✅ (fonksiyon düzeyi) |
| Müşteri oturumu izolasyonu | ✅ |
| Oturum zaman aşımı tüm endpointlerde | ✅ (`admin_require` → `admin_current` → `admin_session_touch`) |
| Hostinger Linux CLI parola gizleme | ✅ (kod) — canlı Hostinger’da çalıştırma **harici bağımlılık** |
| Gerçek SMTP bildirim teslimi | ⏳ yapılandırma/anahtar bekliyor |


---

## 6. Aşama 6: GERÇEK HTTP kanıtı

`php server/php/audit-final-http.php` (izole temp veri dizini + gerçek php -S + curl):
14 rota × 4 rol = **56/56** gerçek HTTP isteği (izinli → 200, izinsiz → 403);
RBAC negatif POST → 403; reauth yokken kritik POST → 302; reauth confirm → mutasyon kabul + audit;
müşteri oturumu → `/admin*` 302 (izolasyon); public + `/healthz` 200.
Bu kanıt §2-3'teki statik/fonksiyon düzeyi kontrolün üstüne GEÇER; "gerçek HTTP rol testleri" sınırlaması
bu aşamayla birlikte fonksiyon+HTTP düzeyine yükseldi (tarayıcı otomasyonu hâlâ yok).
