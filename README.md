# covisca

Pazaryeri (Trendyol) net kâr analizi — PHP 8.4 + SQLite. Melontik ile **birebir** hesap paritesi hedeflenir.

## Ne yapar

- Trendyol sipariş/iade/kargo faturası senkronu
- Sipariş bazında net kâr: satış − maliyet − komisyon − kargo − hizmet − net KDV − stopaj − reklam − ceza − diğer
- İade motoru (Trendyol claims), kargo faturası mutabakatı
- Raporlar: sipariş, ürün, kategori, iade zarar, reklam, kampanya kârlılığı
- Promosyon: ürün komisyon tarifesi, Plus, avantajlı ürün etiketi, flash ürünler, indirimler, kampanyalar
- Ürün ayarları (maliyet / KDV / desi), kâr marjı listesi, uyarılar, hakediş & desi kontrolü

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
