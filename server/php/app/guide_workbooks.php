<?php
declare(strict_types=1);

function app_guide_workbook(string $route): ?array {
    return match ($route) {
        COVISCA_GUIDES_PATH . '/trendyol-iade-kargo-zarari' => [
            'key' => 'returns',
            'heading' => 'İade zararını kendi rakamlarınla hesapla',
            'description' => 'Tamamlanan bir iadede mağazaya kalan giderleri gir. İade oranını ekleyince her gönderiye düşen tahmini payı gör.',
            'fields' => [
                'outbound' => ['Gidiş kargosu (₺)', '65'],
                'inbound' => ['Dönüş kargosu (₺)', '58'],
                'fees' => ['Geri dönmeyen kesintiler (₺)', '0'],
                'other' => ['Paketleme ve diğer gider (₺)', '12'],
                'inventory' => ['Geri kazanılamayan ürün maliyeti (₺)', '0'],
                'rate' => ['İade oranı (%)', '8'],
            ],
            'results' => ['İade başına kayıp', 'Gönderi başına iade payı', '100 gönderide tahmini kayıp'],
            'note' => 'Giderleri aynı KDV bazında ve iade sonrası kalan tutarlarla gir. Tamamen yeniden satılabilen üründe geri kazanılamayan maliyet 0 ₺ olur. Bir gideri yalnızca bir alana yaz.',
            'questions' => [
                'Hangi kargo tutarını girmeliyim?' => 'Örnek rakam yerine kendi faturan veya ekstresinde ilgili sipariş ya da paket numarasıyla eşleşen, iade sonrasında üzerinde kalan taşıma tutarını kullan. Bir bedel ters kayda alınmışsa sadece kalan kısmı yaz.',
                'Hasarlı ürün kısmen satılabiliyorsa ne girmeliyim?' => 'Örnek olarak maliyeti 350 ₺ olan bir üründen 200 ₺ geri kazanabiliyorsan, geri kazanılamayan ürün maliyeti 150 ₺ olur. İade kargosunu bu tutarın dışında tut.',
                'Hesabı fiyat kararında nasıl kullanırım?' => 'Gönderi başına iade payını, iade karşılığı henüz eklenmemiş sipariş kârından düşerek iki ürünün beklenen sonucunu karşılaştır. Ürünlerin iade oranı farklıysa her ürünü kendi oranıyla hesapla.',
            ],
        ],
        COVISCA_GUIDES_PATH . '/trendyol-reklam-karliligi' => [
            'key' => 'ads',
            'heading' => 'Başa baş ROAS ve reklam kârını hesapla',
            'description' => 'Aynı dönem için reklama atfedilen satış tutarını, siparişleri, reklam öncesi sipariş kârını ve harcamayı birlikte değerlendir.',
            'fields' => [
                'sales' => ['Reklama atfedilen net satış tutarı (₺)', '3500'],
                'orders' => ['Reklama atfedilen sipariş adedi', '10'],
                'contribution' => ['Reklam öncesi ortalama sipariş kârı (₺)', '70'],
                'spend' => ['Reklam harcaması (₺)', '600'],
            ],
            'results' => ['Reklam sonrası toplam sonuç', 'Gerçekleşen ROAS', 'Başa baş ROAS', 'Sipariş başı reklam harcaması'],
            'note' => 'Satış ve harcamayı aynı KDV bazında kullan. İadelerin etkisini dahil ettiysen satış ve sipariş kârını birlikte güncelle. Sipariş kârı negatifse başa baş ROAS oluşmaz.',
            'questions' => [
                'ROAS yüksekken reklam neden zarar ettirebilir?' => 'ROAS, satış tutarını reklam harcamasına böler. Hesaba ürün maliyeti, komisyon ve kargo girmez. Bu giderler yükseldiğinde aynı ROAS daha az kâr bırakabilir. Bu nedenle gerçekleşen ROAS’ı ürünün kendi başa baş eşiğiyle karşılaştır.',
                'Sipariş başına kârı nereden bulabilirim?' => 'İlgili ürün için aynı fiyat ve giderlerle sipariş kârını hesapla. Birden fazla ürün reklamdaysa sipariş başına ortalama kârı kampanyanın gerçek satış karmasına göre hesapla.',
                'Satış tutarıyla sipariş sayısı aynı dönemden mi olmalı?' => 'Evet. Reklama atfedilen satışlar, siparişler ve harcama için aynı dönem ve aynı atıf yaklaşımını kullan. Bir ürünün tüm mağaza satışını yalnızca reklam kampanyasının sonucu gibi yazma.',
            ],
        ],
        COVISCA_GUIDES_PATH . '/trendyol-hakedis-ciro-net-kar-farki' => [
            'key' => 'settlement',
            'heading' => 'Hakedişi ve banka ödemesini karşılaştır',
            'description' => 'Aynı ödeme grubundaki satış hareketleri, alacaklar ve kesintilerden beklenen hakedişi hesapla. Bankadaki tutarla farkını gör.',
            'fields' => [
                'sales' => ['Ekstredeki satış hareketleri (₺)', '10000'],
                'credits' => ['Diğer alacak hareketleri (₺)', '0'],
                'refunds' => ['İadeler ve satış ters kayıtları (₺)', '600'],
                'fees' => ['Diğer kesintiler (₺)', '1600'],
                'paid' => ['Bankaya yatan tutar (₺)', '7800'],
            ],
            'results' => ['Hesaplanan net hakediş', 'Toplam kesinti ve ters kayıt', 'Banka ödemesi ile hakediş farkı'],
            'note' => 'Hepsini aynı ödeme grubunun muhasebeleşmiş hareketlerinden al. Satış tutarı zaten iade sonrası netse aynı iadeyi yeniden düşme. Bu araç mağaza net kârını hesaplamaz.',
            'questions' => [
                'Banka transferini hangi siparişlerle eşleştirmeliyim?' => 'Sipariş tarihine göre topladığın tüm satışlar yerine, transferle aynı ödeme grubundaki cari hesap hareketlerini seç. Her satırın sipariş veya paket numarası ile hareket tarihini kaydet.',
                'Ödeme farkı varsa neye bakmalıyım?' => 'Önce ödeme dönemini ve önceki dönemden taşınan hareketleri karşılaştır. Daha sonra iadeleri, ekstrede görünen kesintileri ve varsa alacakları tek tek eşleştir. Sadece farkı görmek, farkın nedenini tek başına göstermez.',
                'Hakediş hesabına ürün maliyeti girilir mi?' => 'Bu karşılaştırmada yalnızca Trendyol ödeme grubuna yansıyan hareketleri kullan. Ürün maliyeti, dışarıdan ödediğin reklam ve benzeri giderleri mağaza kârlılığı hesabında ayrıca incele.',
            ],
        ],
        default => null,
    };
}

function app_guide_workbook_content(array $tool): void { ?>
  <section class="cv-guide-workbook" id="uygulamali-hesap" aria-labelledby="uygulamali-hesap-baslik">
    <h2 id="uygulamali-hesap-baslik"><?= view_e($tool['heading']) ?></h2>
    <p><?= view_e($tool['description']) ?></p>
    <noscript><p>Kendi hesabını yapmak için JavaScript’i aç. Aşağıdaki örnek ve hesaplama açıklamaları açık kalır.</p></noscript>
    <form data-guide-workbook="<?= view_e($tool['key']) ?>" aria-describedby="uygulamali-hesap-notu" hidden>
      <div class="cv-guide-workbook-fields">
        <?php foreach ($tool['fields'] as $name => [$label, $sample]): ?>
          <label for="guide-<?= view_e($name) ?>"><?= view_e($label) ?>
            <input id="guide-<?= view_e($name) ?>" name="<?= view_e($name) ?>" value="<?= view_e($sample) ?>"
              type="text" inputmode="<?= $name === 'orders' ? 'numeric' : 'decimal' ?>" maxlength="14" required>
          </label>
        <?php endforeach; ?>
      </div>
      <p class="cv-guide-workbook-note" id="uygulamali-hesap-notu"><?= view_e($tool['note']) ?></p>
      <div class="cv-guide-workbook-actions">
        <button class="cv-btn" type="submit">Hesapla</button>
        <button class="resource-text-button" type="button" data-workbook-reset>Örnek değerlere dön</button>
      </div>
      <div class="cv-guide-workbook-results" data-workbook-results aria-live="polite" hidden>
        <dl>
          <?php foreach ($tool['results'] as $label): ?>
            <div><dt><?= view_e($label) ?></dt><dd data-workbook-value></dd></div>
          <?php endforeach; ?>
        </dl>
      </div>
    </form>
  </section>
<?php }
