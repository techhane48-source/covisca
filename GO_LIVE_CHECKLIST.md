# covisca — GO-LIVE Kontrol Listesi (Gerçek Ödeme / Ticari Lansman)

**Kural:** Bu listede tek bir ❌/⏳ kalem kalırsa ticari lansman ONAY VERİLMEZ. Canlıya geçiş (PRE_LAUNCH
yayını) bu listeden bağımsızdır — ikisi karıştırılmaz.

---

## A. Kod / altyapı (bizden — tamamlandı)

| # | Kalem | Durum | Kanıt |
|---|---|---|---|
| A1 | Tam suite | ✅ | 37 dosya / 1.693 kontrol / 0 hata |
| A2 | Gerçek HTTP admin denetimi (4 rol × 14 rota) | ✅ | `audit-final-http.php` 20/20 |
| A3 | Ödeme motoru (mock): idempotency, iade, itiraz, plan | ✅ | `payment.test.php` 141 |
| A4 | İade webhook hatası giderildi | ✅ | `evt-refund-over` |
| A5 | Ödeme backend kapısı (mod+sağlayıcı) | ✅ | `launch.test.php` |
| A6 | Audit zinciri + append-only | ✅ | `admin.test.php` + HTTP denetim |
| A7 | Yedekleme + restore tatbikatı + RPO/RTO | ✅ (izole) | `resilience.test.php` |
| A8 | KVKK: rıza kaydı, veri dışa aktarım, silme talebi | ✅ | `experience.test.php` |
| A9 | Gizli bilgi taraması / üçüncü parti bağımlılık yok | ✅ | tarama raporu |

## B. iyzico tarafı (sizden — sıralı)

| # | Kalem | Durum |
|---|---|---|
| B1 | Sandbox hesabı + abonelik eklentisi + plan referansları | ⏳ harici (IYZICO_SANDBOX_GUIDE.md §1) |
| B2 | Sandbox uçtan uca prova (18 senaryo) | ⏳ harici (§3) |
| B2a | **Panelden iptal → iyzico sonraki tahsilat durur** (sandbox provası, resmî `subscriptions/{ref}/cancel` adresiyle) — otomatik yenileme bu doğrulanmadan kapalı kalır; iptal sonrası abonelik detayı **CANCELED** doğrulanır | ⏳ harici |
| B2b | Sandbox'ta kuponlu tutar = iyzico form tutarı + **yenileme fiyatı** kontrolü (Abonelik Detayı `price`) | ⏳ harici |
| B3 | Üye iş yeri başvurusu + belge yükleme | ⏳ harici (IYZICO_APPLICATION_CHECKLIST.md §5-7) |
| B4 | Production anahtarları + production plan referansları | ⏳ onay sonrası |
| B5 | Production webhook URL (`/webhook/odeme`) iyzico paneline | ⏳ |

## C. Sitede olması gerekenler (iyzico başvuru şartları)

| # | Kalem | Durum |
|---|---|---|
| C1 | Gizlilik / KVKK / Çerez / Kullanım / Abonelik sözleşmesi | 🔶 TASLAK — uzman onayı ❌ lansman engeli |
| C2 | Mesafeli satış + teslimat + iptal/iade | 🔶 TASLAK — aynı |
| C3 | Şirket unvan/adres/vergi/MERSİS/telefon/e-posta | ❌ **sizden bekleniyor** |
| C4 | Fiyat/hizmet bilgileri | ✅ `/fiyat` (DB) |
| C5 | iyzico + Visa + Mastercard logoları | ⏳ logo paketi sizden; render altyapısı ✅ |
| C6 | SSL/HTTPS | ⏳ Hostinger'da kurulum (HOSTINGER_DEPLOYMENT.md §3) |

## D. Sunucu / operasyon (Hostinger)

| # | Kalem | Durum |
|---|---|---|
| D1 | Deployment (onayınızla) + `.env` production değerleri | ⏳ |
| D2 | Cron görevleri aktif + 24s heartbeat kanıtı | ⏳ |
| D3 | `launch_mode=PRODUCTION` değişikliği (reauth + onay yazısı + audit) | ⏳ deployment sonrası |
| D3a | Sandbox provası 19 (form tutarı = Covisca tutarı) + 20 (iptal→tahsilat durur) admin notuyla onaylanır → ancak sonra `real_payment` açılır | ⏳ |
| D4 | `PAYMENT_MOCK_ENABLED=0` kontrolü | ⏳ |
| D5 | Offsite yedek hedefi (rclone/S3) + ilk itiş kanıtı | ⏳ |
| D6 | `php backup.php restore-drill` üretim DB boyutuyla ölçüm (RPO/RTO) | ⏳ |
| D7 | `ops.php health` exit 0; `/healthz` ok=true | ⏳ |
| D8 | SMTP teslim kanıtı (doğrulama e-postası ekran görüntüsü) | ⏳ |

## E. Lansman sonrası ilk hafta izleme

- [ ] İlk gerçek ödeme: `/admin/finans` + iyzico ekstre birebir eşleşme
- [ ] Ön Bilgilendirme onay kayıtları: `payment_checkouts.pre_billing_json/consent_versions_json` örnek kontrolü
- [ ] Webhook akışı: `payment_events` 24s grafiği; mükerrer engel logu
- [ ] Müşteri destek: ilk SLA ölçümü
- [ ] Hata oranı: `/admin/sistem` hata kayıtları boş; `ops.php metrics`
- [ ] Kasıtlı rollout: BETA listesindeki ilk 5 müşteri → 48h → genel açılış

---

## ONAY ŞABLONU (doldurulacak)

```
Yayın modu PRODUCTION'a geçirilme onayı
Tarih/Saat:
Onaylayan (Super Admin):
Onay metni kutusuna yazılan: PRODUCTION
Audit kaydı: founder.launch_mode (id: ____)
Ön koşul tamamlandı: [B1-B5] [C1-C6] [D1-D8]
İmza/Not:
```
