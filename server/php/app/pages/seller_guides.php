<?php
declare(strict_types=1);

require_once __DIR__ . '/public_info.php';

function app_seller_resource_page(PDO $db, string $route): void {
    match ($route) {
        COVISCA_PROFIT_GUIDE_PATH => app_public_shell(
            'Trendyol Kâr Hesaplama Aracı', 'hesaplayici', 'app_profit_calculator_content', $db, $route,
            'Trendyol sipariş kârını ücretsiz hesapla. Satış fiyatı, komisyon, kargo ve ürün maliyetini gir; iki fiyat teklifinin kârını karşılaştır.'
        ),
        COVISCA_GUIDES_PATH => app_public_shell(
            'Trendyol Satıcı Rehberleri', 'rehberler', 'app_seller_guides_content', $db, $route,
            'Trendyol satıcıları için komisyon tarifesi, fiyat teklifi ve sipariş kârlılığı rehberleri. Örnek hesaplarla fiyat kararını değerlendir.'
        ),
        COVISCA_PRICE_BAND_GUIDE_PATH => app_public_shell(
            'Trendyol Komisyon Tarifesinde Kârlılık', 'rehberler', 'app_price_band_guide_content', $db, $route,
            'Trendyol komisyon tarifesinde iki fiyat bandını örnek bir siparişle karşılaştır. Düşük komisyonun kâra ve gereken satış adedine etkisini gör.'
        ),
    };
}

function app_profit_calculator_content(): void { ?>
    <div class="cv-resource">
      <header class="resource-intro">
        <h1>Trendyol kâr hesaplama</h1>
        <p>Sipariş başına ne kazandığını hesapla veya iki fiyat teklifini yan yana karşılaştır.</p>
      </header>

      <div class="profit-workbench" id="hesaplayici">
        <section class="profit-input cv-card" aria-labelledby="siparis-baslik">
          <h2 id="siparis-baslik">Sipariş bilgileri</h2>
          <noscript><p>Hesaplayıcı için JavaScript’i açabilirsin. Aşağıdaki rehberde örnek hesap yer alıyor.</p></noscript>
          <form id="profit-form" hidden>
            <div class="profit-options">
              <label><input id="compare-bands" type="checkbox"> İki fiyatı karşılaştır</label>
              <button class="resource-text-button" type="button" id="load-profit-example">Perde örneğini yükle</button>
            </div>
            <div class="profit-field profit-shared">
              <label for="profit-cost">Ürün maliyeti (₺)</label>
              <input id="profit-cost" inputmode="decimal" maxlength="12" required placeholder="250" aria-describedby="profit-basis">
            </div>
            <div class="profit-offers">
              <?php foreach (['current' => 'Mevcut fiyat', 'offer' => 'Teklif edilen fiyat'] as $key => $title): ?>
                <fieldset<?= $key === 'offer' ? ' id="profit-offer" hidden disabled' : '' ?>>
                  <legend><?= view_e($title) ?></legend>
                  <?php foreach ([
                      'price' => ['Satış fiyatı (₺)', '600', ' required'],
                      'rate' => ['Komisyon (%)', '15', ' required'],
                      'shipping' => ['Kargo (₺)', '65', ''],
                      'other' => ['Diğer kesintiler (₺)', '15', ''],
                  ] as $field => [$label, $placeholder, $required]): ?>
                    <div class="profit-field">
                      <label for="<?= $key . '-' . $field ?>"><?= view_e($label) ?></label>
                      <input id="<?= $key . '-' . $field ?>" inputmode="decimal" maxlength="12"
                        placeholder="<?= $key === 'current' ? $placeholder : '' ?>"<?= $required ?>>
                    </div>
                  <?php endforeach; ?>
                </fieldset>
              <?php endforeach; ?>
            </div>
            <p class="profit-note" id="profit-basis">Tutarları aynı KDV bazında gir. Kargo veya diğer kesinti boşsa 0 ₺ alınır. Komisyon, girilen satış fiyatı üzerinden hesaplanır.</p>
            <button type="submit" class="cv-btn profit-submit">Kârı hesapla</button>
          </form>
        </section>

        <section class="profit-result" aria-labelledby="sonuc-baslik">
          <h2 id="sonuc-baslik">Sipariş kârı</h2>
          <div aria-live="polite" aria-atomic="true">
            <p id="profit-empty">Satış fiyatını ve giderlerini girerek tahmini kârını gör.</p>
            <div id="profit-results" hidden>
              <dl class="profit-breakdown">
                <div><dt>Mevcut fiyat</dt><dd id="current-profit"></dd><dd class="profit-meta" id="current-margin"></dd></div>
                <div id="offer-profit-row" hidden><dt>Teklif edilen fiyat</dt><dd id="offer-profit"></dd><dd class="profit-meta" id="offer-margin"></dd></div>
              </dl>
              <p class="profit-difference" id="profit-comparison" hidden></p>
            </div>
          </div>
          <a id="profit-try" class="cv-btn" href="/giris?kayit=1" hidden>Mağazanı bağla</a>
        </section>
      </div>

      <section class="resource-reading">
        <h2>Komisyon düşerken kâr da düşebilir mi?</h2>
        <p>600 ₺ satış fiyatı ve %15 komisyonla, maliyet ve diğer giderler 330 ₺ ise sipariş kârı 180 ₺ olur.
           550 ₺ fiyat ve %12 komisyon teklifinde aynı giderlerle 154 ₺ kalır. Bu örnekte 100 mevcut siparişin
           kârına ulaşmak için teklif edilen fiyattan 117 sipariş gerekir.</p>
        <p>Mağaza dönem kârını değerlendirirken reklam, iadeler ve diğer dönem giderlerini de hesaba kat.</p>
        <a href="<?= COVISCA_PRICE_BAND_GUIDE_PATH ?>">Komisyon tarifesi rehberini oku</a>
      </section>
    </div>
<?php }

function app_seller_guides_content(): void { ?>
    <div class="cv-resource">
      <header class="resource-intro">
        <h1>Trendyol satıcı rehberleri</h1>
        <p>Komisyon, fiyat ve sipariş kârlılığı kararlarını örneklerle incele.</p>
      </header>
      <div class="resource-grid">
        <article class="cv-card resource-tile">
          <h2><a href="<?= COVISCA_PRICE_BAND_GUIDE_PATH ?>">Trendyol komisyon tarifesinde hangi fiyat bandı daha kârlı?</a></h2>
          <p>Bir perde siparişinde düşük komisyonun kâra ve satış adedine etkisini karşılaştır.</p>
          <a href="<?= COVISCA_PRICE_BAND_GUIDE_PATH ?>">Komisyon tarifesi rehberini oku</a>
        </article>
        <article class="cv-card resource-tile">
          <h2><a href="<?= COVISCA_PROFIT_GUIDE_PATH ?>">Trendyol kâr hesaplama aracı</a></h2>
          <p>Ürün maliyetini ve kesintileri gir. Tek siparişin kârını gör veya iki fiyat teklifini karşılaştır.</p>
          <a href="<?= COVISCA_PROFIT_GUIDE_PATH ?>">Sipariş kârını hesapla</a>
        </article>
      </div>
    </div>
<?php }

function app_price_band_guide_content(): void { ?>
    <article class="cv-resource resource-article">
      <a href="<?= COVISCA_GUIDES_PATH ?>">Tüm satıcı rehberleri</a>
      <header class="resource-intro">
        <h1>Trendyol komisyon tarifesinde hangi fiyat bandı daha kârlı?</h1>
        <p>İki teklifi değerlendirirken sipariş başına kalan tutarı ve aynı toplam kâr için gereken satış adedini karşılaştır.</p>
      </header>

      <h2>Bir perde siparişinde iki teklif</h2>
      <p>Temsili örnekte perde maliyeti 250 ₺, kargo 65 ₺ ve diğer kesintiler 15 ₺. İki fiyat da aynı giderler ve aynı KDV bazıyla hesaplanmıştır.</p>
      <div class="table-wrap">
        <table class="data">
          <thead><tr><th scope="col">Kalem</th><th scope="col">Mevcut</th><th scope="col">Teklif</th></tr></thead>
          <tbody>
            <tr><th scope="row">Satış fiyatı</th><td>600 ₺</td><td>550 ₺</td></tr>
            <tr><th scope="row">Komisyon</th><td>%15 / 90 ₺</td><td>%12 / 66 ₺</td></tr>
            <tr><th scope="row">Sipariş kârı</th><td>180 ₺</td><td>154 ₺</td></tr>
          </tbody>
        </table>
      </div>

      <h2>Farkı kapatmak için kaç sipariş gerekir?</h2>
      <p>Mevcut fiyatta 100 sipariş 18.000 ₺ kâr bırakır. Hedefi teklifin sipariş kârı olan 154 ₺’ye böl ve yukarı yuvarla.
        Aynı kâr seviyesine ulaşmak için 117 sipariş gerekir. Bu sayı satış tahmini yerine karşılaştırma için gereken adedi verir.</p>

      <h2>Kendi ürününe uygula</h2>
      <p>Satıcı panelindeki teklif fiyatını ve komisyonunu gir. Kampanya kargo tutarını ya da başka bir kesintiyi değiştiriyorsa teklif sütununa o tutarı yaz.
         Sonucu değerlendirirken benzer bir dönemdeki satış adedini ve iade etkisini de dikkate al.</p>
      <a class="cv-btn" href="<?= COVISCA_PROFIT_GUIDE_PATH ?>?ornek=perde#hesaplayici">Perde örneğini hesaplayıcıda aç</a>
    </article>
<?php }
