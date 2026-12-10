# covisca — Finansal Doğruluk Raporu

**Tarih:** 10 Aralık 2026
**Amaç:** Kâr motorunun matematiksel doğruluğunu, motorun kendi fonksiyonlarından **bağımsız** bir hesaplayıcıyla doğrulamak.
**Kural:** Beklenen değerler mevcut koddan türetilmedi; ayrı bir bağımsız uygulama ile hesaplandı.

---

## 1. Doğrulanan model

```
Komisyon   = round2(satış × oran / 100)
Satış KDV  = satış × KDV / (100 + KDV)
Alış KDV   = maliyet × alışKDV / (100 + alışKDV)
Kom. KDV   = komisyon × 20 / 120
Satır KDV  = round2(Satış KDV − Alış KDV − Kom. KDV)
Stopaj     = round2(%1 × satış / (1 + KDV/100))
Sipariş KDV= round2(max(0, Σ satır KDV − kargoKDV − hizmetKDV − ödemeKDV))
Kâr        = round2(satış − maliyet − ekstra − komisyon − kargo − hizmet
                    − ödeme − uluslararası − net KDV − stopaj − sipariş gideri)
```

**Sabitler:** Trendyol hizmet bedeli 13,19 ₺; "Bugün Kargoda" 5,99 ₺; mikro ihracat %6 uluslararası
bedel ve %0 satış KDV; HB ödeme bedeli %0,8 + KDV; KDV tabanı 0 kuralı (`floor0`) varsayılan.

---

## 2. Bağımsız doğrulama sonuçları

| Test grubu | Kontrol | Sonuç |
|---|---|---|
| Tek satır parametre taraması (8 fiyat × 5 maliyet × 6 oran × 4 KDV = **960 kombinasyon**) | komisyon, net KDV, stopaj | ✅ |
| Sipariş düzeyi (3 satır × 4 kargo × 5 seçenek) | komisyon, KDV, stopaj, hizmet, kâr, kimlik | ✅ |
| Mikro ihracat | kâr, hizmet=0, %6 bedel | ✅ |
| KDV tabanı 0 / negatif mod | floor0 ve `negative` | ✅ |
| Yuvarlama (yarım kuruş) | 4 vaka | ✅ |
| Fiyat çözücü (hedef kâr) | 4 hedef × (üst sınır + en küçük kuruş) | ✅ |
| Marj çözücü | %5/15/25/40 | ✅ |
| Hizmet bedeli kuralları | TY 13,19 · bugün 5,99 · HB 0 · HB ödeme %0,8 | ✅ |
| Boş/eksik/negatif veri | NaN/çökme yok | ✅ |
| **Toplam** | **3.027 kontrol** | **3.026 geçti, 1 fark** |

### Tek fark (P3-1)

```
calc_round2(-1.005) = -1.01     (mutlak değer üzerinden yuvarlama)
calc_order_round2(-1.005) = -1.00  (JS Math.round uyumlu)
```

**Etki:** Yalnız `calc_format()` ile **gösterimde** 1 kuruş. Sipariş kârı `calc_order_round2`
kullandığı için kayıtlı finansal veri etkilenmiyor.

**Kanıt:** bağımsız beklenti (`floor(x*100+0.5)/100`, JS uyumlu) ile 960 satır kombinasyonunun
tamamı eşleşti; fark yalnız bu yardımcı fonksiyon karşılaştırmasında çıktı.

---

## 3. Gerçek veri üzerinde tutarlılık

Canlı veritabanı, **salt okuma**:

| Kontrol | Sonuç |
|---|---|
| Sipariş sayısı | 16.731 (maliyeti tam: 8.260) |
| Kâr kimliği tutmayan sipariş | **0** (maks sapma 0,0049 ₺ — kayan nokta gürültüsü) |
| Tek satırlı siparişte satış uyuşmazlığı | 0 |
| Tek satırlı siparişte maliyet uyuşmazlığı | 0 |
| Negatif net KDV | 0 |
| Negatif stopaj | 0 |
| Marj tutarsızlığı (> 0,02 puan) | 0 |

> Maliyeti eksik 8.471 sipariş kural gereği kâr=0 ve tutarlılık kontrolünden çıkarıldı
> (maliyet = yalnız bilinen satırların toplamı).

### Daha önce yapılan melontik mutabakatı (bu turda yeniden çalıştırılmadı)

- Ekim 2026: 1.611 sipariş → 1.433'ü kuruşu kuruşuna; kalanı ±0,02 yuvarlama.
- 1.283 siparişlik tur: satış +0,13 ₺, kâr +1,61 ₺ toplam fark, 1 sipariş.
- Hakediş: Ağustos–Aralık 2026, 0 uyarı.

**Sınır:** melontik canlı API'sine bu denetimde erişilmedi; bu satırlar önceki doğrulama turunun
kanıtıdır, bu raporun bağımsız testi değildir.

---

## 4. İş kuralı kontrolleri

| Kural | Test | Sonuç |
|---|---|---|
| İade edilen satır satış/maliyet/komisyondan tamamen düşülür, kargo + hizmet kalır | `order.test.php` + motor | ✅ |
| Kargo baremi iade öncesi satışa göre belirlenir | `cargo.test.php` | ✅ |
| `cargoDeci = 0` geçerli desi | `cargo.test.php` | ✅ |
| Bölünmüş siparişte desi ×2 (sipariş düzeyi) | `order.test.php` | ✅ |
| İade kargo kaybı = siparişin toplam kargosu | `order.test.php` | ✅ |
| Maliyeti eksik sipariş kâr 0, maliyet bilinen satırlar | `cost_missing.test.php` | ✅ |
| Komisyon tahmini işareti (`commission_estimated`) | `orders.php:205`, `dashboard.php:217` | ✅ |
| Kargo kaynağı (`fatura` / tahmin) gösterimi | `orders.php:215` | ✅ |
| Ekstra gider sipariş anında dondurulur (`extra_history`) | `extra_expense.test.php` | ✅ |
| Kâr marjı listesinde kargo/hizmet farkı (5,99 / 13,19) | `pricing.test.php` | ✅ |
| Kampanya kârı: komisyon indirim öncesi fiyattan | `discounts` + testler | ✅ |

---

## 5. Bulgular

### P3-1 — İki yuvarlama yardımcısı negatif yarım kuruşta ayrışıyor (açık)

- **Dosya:** `server/php/lib/engine.php:20` (`calc_round2`) vs `server/php/lib/order.php:22` (`calc_order_round2`)
- **Beklenen:** İki yardımcı aynı tie-breaking'i kullanmalı.
- **Gerçek:** −1,005 → −1,01 vs −1,00.
- **Etki:** Gösterim (1 kuruş); kayıtlı kâr etkilenmiyor.
- **Öneri:** `calc_round2`'yi `calc_order_round2` ile aynı yap ve altın testleri güncelle.

### P2-6 — `order_date` boş 4 sipariş (açık)

Bu siparişler dönem raporlarına girmiyor; "tüm zamanlar" toplamı ile dönem toplamı arasında
fark yaratabilir. Hepsi iptal, tutar etkisi düşük.

### P2-7 — `cargo_source` etiketleri (açık)

`tarife` (4 kayıt) ile `desi tarifesi` (4.620 kayıt) aynı kavramı iki etiketle temsil ediyor;
kargo kaynağı kırılım raporunu bölüyor.

---

## 6. Sonuç

- Kâr motoru **matematiksel olarak doğru**; bağımsız hesaplayıcıyla 3.027 kontrolde eşleşiyor.
- Kayıtlı 8.260 maliyeti tam siparişte kâr = bileşenlerinin toplamı; sapma yok.
- Abonelik/paket kapıları **yalnızca erişimi** kısıtlar; hiçbir finansal formül, yuvarlama veya
  rapor toplamı değiştirilmedi. Yetki kapıları eklendikten sonra 1.041 kontrolün tamamı yeşil.
- Ödeme katmanı kâr motorunu **hiç değiştirmez**: abonelik tutarları ayrı tablolarda, kuruş
  yuvarlaması `round(...,2)`; ticari kâr hesabına girmez. Toplam suite 1.139 kontrol.
- Bilinen tek fark, negatif yarım kuruşta **gösterim** düzeyinde 1 kuruşluk tutarsızlık (P3).
- Finansal açıdan **kritik hata bulunmadı**; lansman engeli finans değil, iyzico sandbox doğrulaması,
  admin paneli ve KVKK kapsamıdır.
