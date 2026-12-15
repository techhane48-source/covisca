<?php
declare(strict_types=1);

require_once __DIR__ . '/public_info.php';

function app_public_product_page(PDO $db, string $route): void {
    if ($route === COVISCA_ANALYTICS_PATH) {
        app_public_shell(
            'Trendyol Kâr Analizi ve Sipariş Kârlılığı', 'cozumler', 'app_public_analytics_content', $db, $route,
            'Trendyol siparişlerinin komisyon, kargo ve ürün maliyetini birlikte incele. Mağaza net kârına reklam, iade ve dönem giderlerinin etkisini gör.'
        );
        return;
    }
    app_public_shell(
        'Trendyol Ürün Maliyeti Takibi ve Excel ile Toplu Giriş', 'cozumler', 'app_public_cost_content', $db, $route,
        'Trendyol ürün maliyetlerini barkod bazında takip et. Farklı ölçü ve varyantların maliyetini Excel ile toplu ekle, eksik maliyetleri kontrol et.'
    );
}

function app_public_analytics_content(): void { ?>
  <div class="cv-public-page">
    <header class="cv-public-hero cv-public-hero-split">
      <div>
        <h1>Trendyol kâr analizi</h1>
        <p>Satış cirosundan sipariş kârına, oradan da dönem giderleri sonrası mağaza sonucuna geç. Ürüne, siparişe ve tarih aralığına göre sonucun nereden geldiğini incele.</p>
        <a class="cv-btn" href="/giris?kayit=1">Mağazanla ücretsiz dene</a>
      </div>
      <dl class="cv-product-example" aria-label="Temsili mağaza sonucu">
        <div><dt>Sipariş sonuçları toplamı</dt><dd>24.000 ₺</dd></div>
        <div><dt>Hesaba girmemiş dönem giderleri</dt><dd>6.000 ₺</dd></div>
        <div><dt>Örnek mağaza sonucu</dt><dd>18.000 ₺</dd></div>
      </dl>
    </header>

    <div class="cv-info-grid">
      <section class="cv-card cv-info-block">
        <h2>Sipariş kârı nasıl oluşur?</h2>
        <p>Bir siparişin satış tutarını, ürün maliyetini, komisyonunu, kargosunu ve yansıyan diğer kesintileri aynı kayıt üzerinden değerlendir. Kampanyada satış fiyatı düşerken komisyon da değişirse, iki senaryoyu aynı maliyetlerle karşılaştır.</p>
        <a href="<?= COVISCA_PROFIT_GUIDE_PATH ?>">Bir siparişin kârını ücretsiz hesapla</a>
      </section>
      <section class="cv-card cv-info-block">
        <h2>Mağaza sonucu neden farklı çıkar?</h2>
        <p>Temsili örnekte 24.000 ₺’lik sipariş sonucuna dahil edilmemiş 4.000 ₺ reklam, 1.100 ₺ iade etkisi ve 900 ₺ diğer dönem gideri bulunuyor. Bu kalemler çıkarılınca sonuç 18.000 ₺ olur. İade veya reklam zaten sipariş hesabına yansımışsa ayrıca ikinci kez düşülmez.</p>
        <a href="/rehberler/trendyol-siparis-karindan-magaza-net-karina">Mağaza net kârı örneğini incele</a>
      </section>
    </div>

    <section class="cv-card cv-info-block cv-public-section">
      <h2>İlk kâr raporunda üç kontrol</h2>
      <ol class="cv-readable-list">
        <li><strong>Tarih aralığını sabitle.</strong> Satış tarihiyle banka ödeme tarihini aynı şey gibi değerlendirme. Hakediş kontrolünde ilgili ödeme dönemini ayrıca seç.</li>
        <li><strong>Ürün maliyetlerini doğrula.</strong> Aynı modelin varyantlarını barkod bazında eşleştir. Henüz maliyeti girilmemiş siparişleri önce tamamla.</li>
        <li><strong>Giderleri tek kez say.</strong> Kargo veya reklam bir ekstreye yansımışsa aynı tutarı ayrıca elle gider olarak eklemeden önce hareketi kontrol et.</li>
      </ol>
      <a href="<?= COVISCA_COST_PATH ?>">Barkod bazında ürün maliyeti takibi</a>
    </section>

    <section class="cv-card cv-info-block cv-public-section">
      <h2>Kâr analizi hakkında sık sorulanlar</h2>
      <details><summary>Hakediş, kâra eşit mi?</summary><p>Hakediş, Trendyol ödeme hareketlerinin sonucudur. Ürün alış maliyeti ve ayrıca ödediğin giderler hesaba dahil edildiğinde mağaza sonucu değişir. <a href="/rehberler/trendyol-hakedis-ciro-net-kar-farki">Örnek hakediş hesabı</a></p></details>
      <details><summary>Mağazamı bağlamadan bakabilir miyim?</summary><p>Ücretsiz araçta kendi fiyat ve giderlerinle tek sipariş veya iki fiyat senaryosu hesaplayabilirsin. Mağazanın gerçek sipariş raporu için mağazanı bağla.</p></details>
      <details><summary>İadeler kâr karşılaştırmasını nasıl etkiler?</summary><p>İade edilen satışın finansal hareketlerini ve ürünün yeniden satılabilirliğini kontrol et. Gidiş ve dönüş kargosu gibi kalan giderler sipariş sonucunu değiştirebilir. <a href="/rehberler/trendyol-iade-kargo-zarari">İade maliyeti rehberi</a></p></details>
    </section>
  </div>
<?php }

function app_public_cost_content(): void { ?>
  <div class="cv-public-page">
    <header class="cv-public-hero cv-public-hero-split">
      <div>
        <h1>Trendyol ürün maliyeti takibi</h1>
        <p>Ürün ve varyant maliyetlerini barkodla eşleştir. Excel üzerinden toplu giriş yap ve hangi siparişlerde maliyetin eksik olduğunu kontrol et.</p>
        <a class="cv-btn" href="/giris?kayit=1">Mağazanla ücretsiz dene</a>
      </div>
      <dl class="cv-product-example" aria-label="Temsili tül maliyeti">
        <div><dt>Bitmiş en ve pile oranı</dt><dd>1,50 m × 2,7</dd></div>
        <div><dt>Kumaş ihtiyacı</dt><dd>4,05 m</dd></div>
        <div><dt>Kumaş ve dikiş maliyeti</dt><dd>197,25 ₺</dd></div>
      </dl>
    </header>

    <div class="cv-info-grid">
      <section class="cv-card cv-info-block">
        <h2>Barkod ve model kodu neden ayrı tutulur?</h2>
        <p>Tek modelin 150 cm ve 200 cm varyantları aynı ürün ailesinde olabilir. Kumaş tüketimi değiştiği için alış maliyeti de değişir. Üretim kuralını modele göre kur, hesaplanan maliyeti her varyantın kendi barkoduna yaz.</p>
        <p>Temsili tül örneğinde 4,05 metre × 45 ₺ kumaş maliyeti ve ürün başına 15 ₺ dikiş toplam 197,25 ₺ eder. Pilesiz ürünlerde veya metreye bağlı işçilikte hesabı kendi üretimine göre güncelle.</p>
      </section>
      <section class="cv-card cv-info-block">
        <h2>Excel dosyasında neyi kontrol etmelisin?</h2>
        <p>Covisca’dan ürün ayarları dosyasını indir. Ürünlerin barkodunu ve maliyet sütununu eşleştir. Barkodun başındaki sıfırları korumak için sütunu metin olarak düzenle ve yüklemeden önce birkaç farklı ölçüyü elle doğrula.</p>
        <a href="/rehberler/trendyol-perde-maliyeti-excel">Perde maliyetini Excel’de adım adım hesapla</a>
      </section>
    </div>

    <section class="cv-card cv-info-block cv-public-section">
      <h2>Toplu maliyet girerken uygulanacak sıra</h2>
      <ol class="cv-readable-list">
        <li><strong>Ürün listesini al.</strong> Mağaza bağlantısı tamamlandıktan sonra barkodların mağazadaki varyantlarla eşleştiğini doğrula.</li>
        <li><strong>Maliyetleri hazırla.</strong> Adet, metre veya gramaj üzerinden maliyet kuralını kendi tablonda hesapla. Çıkan birim maliyeti ilgili barkoda yaz.</li>
        <li><strong>Yükleme sonucunu kontrol et.</strong> Kabul edilmeyen kayıtları düzelt. Güncellemeden sonra örnek bir siparişte maliyetin doğru ürüne yansıdığını gör.</li>
      </ol>
      <a href="<?= COVISCA_ANALYTICS_PATH ?>">Maliyetlerin sipariş kârına etkisini incele</a>
    </section>

    <section class="cv-card cv-info-block cv-public-section">
      <h2>Ürün maliyeti hakkında sık sorulanlar</h2>
      <details><summary>Bir modelin bütün varyantlarına aynı maliyeti yazabilir miyim?</summary><p>Ölçü, gramaj veya işçilik maliyeti aynıysa ortak bir değer kullanabilirsin. Tüketim değişiyorsa barkod bazında ayrı maliyet hesapla.</p></details>
      <details><summary>Maliyeti eksik ürün hangi raporları etkiler?</summary><p>Ürün maliyeti sipariş kârını doğrudan etkiler. Önce eksik barkodları tamamla, ardından aynı dönemin ürün ve mağaza sonuçlarını tekrar incele.</p></details>
      <details><summary>Başlamak için hangi mağaza bilgileri gerekir?</summary><p>Trendyol Satıcı Paneli’ndeki entegrasyon bilgilerini Covisca’nın mağaza bağlantı ekranında kullan. <a href="/rehberler/trendyol-magazasi-coviscaya-nasil-baglanir">Mağaza bağlantısı rehberi</a></p></details>
    </section>
  </div>
<?php }
