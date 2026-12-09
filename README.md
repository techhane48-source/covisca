# covisca

Pazaryeri (Trendyol) net kâr analizi — PHP 8.4 + SQLite. Melontik ile **birebir** hesap paritesi hedeflenir.

## Ne yapar

- Trendyol sipariş/iade/kargo faturası senkronu
- Sipariş bazında net kâr: satış − maliyet − ekstra gider − komisyon − kargo − hizmet − net KDV − stopaj − reklam − ceza − diğer
- İade motoru (Trendyol claims), kargo faturası mutabakatı
- Raporlar: sipariş, ürün, kategori, iade zarar, reklam, kampanya kârlılığı
- Promosyon: ürün komisyon tarifesi, Plus, avantajlı ürün etiketi, flash ürünler, indirimler, kampanyalar
- Kendi kampanyanı oluştur: Trendyol çoklu kampanya Excel’i yükle → maksimum fiyat kârlılığı → eşikle seç → aynı formatta Excel indir
- Ürün ayarları (maliyet / KDV / desi / ekstra gider / teslimat tipi), kâr marjı listesi, uyarılar, hakediş & desi kontrolü
- Kâr Marjı Listesi'nden onaylı TSF güncelleme (önce rapor indirme, max 1.000 ürün, stok korunur)
- Promosyon ekranlarında (komisyon/plus/etiket/flash/indirim) kâr eşiğine göre toplu seçim

## Gereksinimler

- PHP 8.4 (pdo_sqlite, curl, zip, mbstring, simplexml)
- SQLite 3

## Yerel çalıştırma

```bash
php -S localhost:8010 -t server/php/public server/php/public/index.php
```

Panel: http://localhost:8010/panel

## Senkron

```bash
php server/php/sync.php auto    # cron: son tam senkron 20 saatten eskiyse tam, değilse artımlı
php server/php/sync.php full    # onaylı ürün kataloğu + 98 gün sipariş + kargo faturası
php server/php/sync.php fast    # yalnız son 7 gün
```

## Doğrulama araçları

Melontik canlı API'siyle karşılaştırma (Bearer token elle verilir):

```bash
php server/php/dogrula-melontik.php "<Bearer ...>" 3
php server/php/dogrula-faturasiz.php "<Bearer ...>" 3
php server/php/dogrula-kategori.php "<Bearer ...>" 3
```

## Testler

```bash
# tests/*.test.php dosyalarının tamamı
Get-ChildItem -File -Filter "*.test.php" server/php/tests | ForEach-Object { php $_.FullName }
```

## Yayına alma (Hostinger / paylaşımlı hosting)

1. **Belge kökü (document root) = `server/php`** olacak şekilde yükle.
   - `server/php/public/index.php` giriş noktasıdır; `.htaccess` yönlendirmeyi yapar.
   - `server/php/.htaccess` → `lib/ app/ tests/ data/` dizinlerini dışarıdan kapatır.
2. **`server/data` yazılabilir** olmalı (SQLite + `.enc-key` + `backups/`). İzin: `0750` (dosyalar `0640`).
   - `.enc-key` ilk çalıştırmada otomatik üretilir; **bu dosyayı kaybetme**, entegrasyon anahtarları onunla çözülür.
3. **HTTPS** zorunlu (Hostinger panelinden Let's Encrypt).
4. **Cron** (Hostinger > Gelişmiş > Cron Jobs):
   ```
   0 * * * *  php /home/KULLANICI/domains/ALANADI/server/php/sync.php auto
   30 3 * * * php /home/KULLANICI/domains/ALANADI/server/php/backup.php 14
   0 9 * * *  php /home/KULLANICI/domains/ALANADI/server/php/notify.php
   0 6 * * *  php /home/KULLANICI/domains/ALANADI/server/php/feed.php
   ```
   - `sync.php auto`: son tam senkron 20 saatten eskiyse tam, değilse artımlı (saatlik).
   - `backup.php 14`: günlük SQLite yedeği, 14 gün saklama (`data/backups/`).
   - `notify.php`: günlük özet e-postası (SMTP **Ayarlar → E-posta**'da tanımlıysa; günde 1 kez).
   - `feed.php`: XML/CSV beslemesini çekip maliyet/stok/fiyat/desi günceller (**Ayarlar → Toplu**).
5. **İlk kurulum**: `/panel/entegrasyon` üzerinden Trendyol satıcı ID + API anahtarı gir,
   sonra bir kez `php server/php/sync.php full` çalıştır (ürün + 98 gün sipariş + kargo faturası).
6. **Güvenlik**: `data/` dizinine tarayıcıdan erişilemediğini doğrula
   (`/server/data/app.sqlite` → 403/404), paneli güçlü parolayla kullan.

## Dizin yapısı

```
server/php/
  app/            layout + ekranlar (pages)
  lib/            çekirdek: order (kâr motoru), sync, map, cargo, campaigns, discounts, xlsx...
  public/         tek giriş noktası (index.php), assets
  tests/          PHP testleri
  sync.php        cron girişi
  data/           SQLite + şifreleme anahtarı  (git'e girmez)
```

## Notlar

- `server/data/` (veritabanı, `.enc-key`, yedekler, dışa aktarımlar) sürüm kontrolüne **girmez**.
- Kargo: barem → kişisel anlaşma → taşıyıcı tarifesi; fatura kesilince `Gönderi Kargo Bedeli + İade Kargo Bedeli` ile kesinleşir.
- Maliyeti girilmemiş sipariş "kâr hesaplanamadı" sayılır (kâr 0, maliyet yalnız bilinen satırlar).
