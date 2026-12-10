# covisca — Kurucu Yönetim Araçları Denetimi (Aşama 5)

**Tarih:** 10 Aralık 2026
**Kapsam:** feature flags, beta grupları, kurucu dashboard genişletmesi, aksiyon merkezi, davranış ölçümü (veri minimizasyonu), geri bildirim merkezi, changelog/duyuru + e-posta, manuel demo/özel fiyat, destek süreçleri
**Yöntem:** izole DB birim testi (`tests/founder.test.php`, 53 kontrol) + kaynak sözleşme kontrolleri
**Güvenlik:** Tüm kurucu işlemleri `system.view` (görüntüleme) + `system.manage` + CSRF + **reauth** + `admin_audit` hash zinciri ile korunur.

---

## 1. Teslim edilenler ve kanıt

| # | Özellik | Durum | Kanıt |
|---|---|---|---|
| 1 | Sistem bazlı feature flag | ✅ başarılı | `feature_flags` tablosu; `feature_enabled()`; test: kapalı→açık, geçersiz anahtar red |
| 2 | Plan bazlı flag | ✅ başarılı | `plan_features.enabled` çözümlemesi (test: plan deny → kapalı); yönetim: `/admin/paketler` |
| 3 | Müşteri bazlı flag (allow/deny) | ✅ başarılı | `customer_flags`; test: allow sistem kapalılığı aşar, deny sistem açıklığını kapatır |
| 4 | Beta kullanıcı grupları | ✅ başarılı | `beta_members`; beta-kitle flag yalnız üyelere açık (test: üyesiz red, üye açık, çıkarma) |
| 5 | Sorunlu özelliği tam kapatmadan devre dışı bırakma | ✅ başarılı | `/panel/canli-performans` ve `/panel/buybox` route'ları flag kapısıyla sarıldı; kapalıysa "Geçici olarak kapalı" placeholder |
| 6 | Kurucu dashboard: bugün gelir / yeni üye / yeni abonelik / kayıp | ✅ başarılı | `founder_today_metrics()` (payments/users/subscription_events gerçek sorgular); dashboard KPI + `/admin/kurucu` |
| 7 | Aksiyon merkezi | ✅ başarılı | `founder_action_center()`: başarısız ödeme (7g), yaklaşan yenileme (7g), deneme biten (≤48 sa), bağlantı sorunları; admin dashboard + `/admin/kurucu` bağlantılı |
| 8 | Müşteri davranışı ölçümü (veri minimizasyonu) | ✅ başarılı | yalnız mevcut kayıtlardan: bugün giriş sayısı (`last_login_at`), en aktif 10 müşteri (sipariş sayısı); izleme yok, sahte değer yok |
| 9 | Müşteri başına işlem/kapasite ölçümü | ✅ başarılı | `customer_usage_summary()`: sipariş/sipariş satırı/ürün/ticket/gönderilen e-posta sayıları; disk ölçümü Hostinger'e ait (belgelendi) |
| 10 | Geri bildirim merkezi | ✅ başarılı | `feedback_items`; müşteri formu `/panel/destek`; admin listesi + işaretle/yeniden aç (`/admin/kurucu`); yeni kayıt → admin bildirimi (dedupe'li) |
| 11 | Changelog / duyurular panelde | ✅ başarılı | müşteri dashboard "Duyurular" kartı (`announcements_for` hedefleme: all/trial/paid) |
| 12 | İzinli kullanıcılara duyuru e-postası | 🔶 kısmi | `announcement_email_send()`: yalnız `marketing_consent=1` + doğrulanmış hesaplar; `emailed_at` tek kayıt; **SMTP yoksa hata döner (başarılı sayılmaz)** — gerçek teslim ⏳ harici bağımlılık |
| 13 | Manuel demo aboneliği | ✅ başarılı | `admin_manual_trial()`: deneme ömrü kilidini (store_trials) kurucu yetkisiyle aşar; 1–90 gün sınırı; olay kaydı + audit; test: kilitli mağazada başarılı, sınırlar red |
| 14 | Özel anlaşmalı fiyat | ✅ başarılı (önceden vardı) | `admin_customer_price_set` + `/admin/musteri` custom_price (ödeme testinde kanıtlandı) |
| 15 | Müşteri destek süreçleri | ✅ başarılı | Aşama 3'ten: müşteri/admin destek akışı + bildirim; Aşama 5: admin dashboard aksiyon satırları |
| 16 | RBAC/CSRF/reauth/audit | ✅ başarılı | kaynak sözleşme testi: `admin_require('system.view')` + `system.manage` + CSRF + reauth + ≥6 `admin_audit` çağrısı; rota `/admin/kurucu` |

**Test sonucu:** `php server/php/tests/founder.test.php` → ✔ **53 kontrol**.
**Tam suite:** 35 dosya / 1.602 kontrol / 0 hata.

---

## 2. Flag etkinlik önceliği

```
müşteri bayrağı (customer_flags: allow|deny)
  → plan bayrağı (plan_features.enabled)
    → sistem bayrağı (feature_flags; audience=beta ise beta üyeliği gerekir)
      → varsayılan: AÇIK
```

Örnek kullanım: `feature.buybox`, `feature.live_performance` kapalıysa yalnız bu araçlar
"Geçici olarak kapalı" der; diğer tüm panel çalışır (tam kapatma gerekmez).

---

## 3. Ölçülemeyen / ölçülmeyen metrikler (sahte veri üretilmedi)

| Metrik | Durum |
|---|---|
| Ürün/sayfa etkileşimi (tıklama, kalma süresi) | ❌ ölçülmüyor — izleme kodu yok (veri minimizasyonu); talep olursa ayrı rıza + KVKK değerlendirmesi gerekir |
| Sunucu kaynak kullanımı müşteri bazında | ❌ paylaşımlı SQLite/PHP mimarisinde müşteri bazlı CPU/RAM ölçümü yok; yalnız satır sayıları raporlanır |
| Churn nedeni dağılımı | ❌ iptal nedeni alanı bulunmuyor; iptal akışına neden seçimi eklenmeden ölçülemez |
| Pazarlama dönüşümü | ❌ kaynak/UTM izleme yok |

Bu maddeler "test edilmedi" olarak raporlanır; sahte değer üretilmez.

---

## 4. Sınırlar / harici bağımlılık

| Madde | Durum |
|---|---|
| Duyuru e-postasının gerçek teslimi | ⏳ harici bağımlılık (SMTP yapılandırı; Hostinger teslim kanıtı gerekir) |
| Demo aboneliğinin gerçek ödeme sağlayıcısına etkisi | ⏳ iyzico anahtarı bekliyor (manuel demo sağlayıcı tarafı abonelik OLUŞTURMAZ — bilinçli tasarım) |
| Panel sayfalarının oturumlu E2E testi | ⏳ Aşama 6 |

---

## 5. Notlar

- `/admin/kurucu` görüntüleme `system.view`, mutasyon `system.manage` + reauth gerektirir; 4 rolün pozitif/negatif izin matrisi Aşama 1 testlerinde sabit (super_admin dışındaki rollerin `system.manage` izni yok → mutasyon 403).
- Tüm kurucu mutasyonları `admin_audit` hash zincirine yazılır (append-only; `audit.php verify` ile doğrulanır).
- Duyuru e-postası yalnız pazarlama izni verenlere; izin yoksa/SMTP yoksa gönderim yapılmaz ve başarılı sayılmaz.
