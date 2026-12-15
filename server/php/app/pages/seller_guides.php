<?php
declare(strict_types=1);

require_once __DIR__ . '/public_info.php';
require_once __DIR__ . '/../guide_workbooks.php';

function app_seller_resource_page(PDO $db, string $route): void {
    if ($route === COVISCA_PROFIT_GUIDE_PATH) {
        app_public_shell(
            'Trendyol Kâr Hesaplama Aracı', 'hesaplayici', 'app_profit_calculator_content', $db, $route,
            'Trendyol sipariş kârını ücretsiz hesapla. Satış fiyatı, komisyon, kargo ve ürün maliyetini gir; iki fiyat teklifinin kârını karşılaştır.'
        );
        return;
    }

    if ($route === COVISCA_GUIDES_PATH) {
        app_public_shell(
            'Trendyol Satıcı Rehberleri', 'rehberler', 'app_seller_guides_content', $db, $route,
            'Trendyol satıcıları için komisyon, iade, kargo, reklam, finans ve ürün maliyeti rehberlerini örneklerle incele.'
        );
        return;
    }

    $guide = app_seller_guide($route);
    if ($guide === null) {
        http_response_code(404);
        app_public_shell('Rehber bulunamadı', 'rehberler', static function () { ?>
          <div class="cv-resource">
            <h1>Rehber bulunamadı</h1>
            <a href="<?= COVISCA_GUIDES_PATH ?>">Tüm satıcı rehberlerine dön</a>
          </div>
        <?php }, $db);
        return;
    }

    $workbook = app_guide_workbook($route);
    app_public_shell($guide['seo_title'] ?? $guide['title'], 'rehberler', static function () use ($guide, $route, $workbook) {
        app_seller_guide_content($guide, $route, $workbook);
    }, $db, $route, $guide['description'], pageScript: $workbook === null ? null : 'guide-workbook.js');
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
                  <legend><?= view_e($guide['title']) ?></legend>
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

function app_seller_guides_content(): void {
    $catalog = app_seller_guide_catalog();
    ?>
    <div class="cv-resource">
      <header class="resource-intro resource-hero">
        <div>
          <h1>Trendyol satıcı rehberleri</h1>
          <p>Fiyat vermeden, kampanyaya girmeden ve reklam bütçeni artırmadan önce kârını nasıl hesaplayacağını öğren.</p>
          <a class="cv-btn" href="<?= COVISCA_PROFIT_GUIDE_PATH ?>">Trendyol kârını hesapla</a>
        </div>
        <a class="resource-feature" href="<?= COVISCA_PRICE_BAND_GUIDE_PATH ?>">
          <span>Komisyon tarifesi örneği</span>
          <div class="resource-feature-metrics">
            <div><small>Mevcut sipariş kârı</small><strong>180 ₺</strong></div>
            <div><small>Teklifte sipariş kârı</small><strong>154 ₺</strong></div>
          </div>
          <span class="resource-feature-link">Fiyat bandı rehberini incele <span aria-hidden="true">→</span></span>
        </a>
      </header>

      <section class="cv-guide-tools" aria-labelledby="guide-tools-heading">
        <h2 id="guide-tools-heading">Satıcının hesaplama araçları</h2>
        <div class="resource-grid">
          <a class="cv-card resource-tile" href="<?= COVISCA_GUIDES_PATH ?>/trendyol-iade-kargo-zarari#uygulamali-hesap">
            <strong>İade zararını hesapla</strong><span>İade başına kaybı ve her gönderiye düşen payı gör.</span>
          </a>
          <a class="cv-card resource-tile" href="<?= COVISCA_GUIDES_PATH ?>/trendyol-reklam-karliligi#uygulamali-hesap">
            <strong>Başa baş ROAS’ı bul</strong><span>Reklam maliyetini ürününün bıraktığı kârla karşılaştır.</span>
          </a>
          <a class="cv-card resource-tile" href="<?= COVISCA_GUIDES_PATH ?>/trendyol-hakedis-ciro-net-kar-farki#uygulamali-hesap">
            <strong>Hakediş farkını hesapla</strong><span>Ekstredeki hareketleri banka ödemesiyle karşılaştır.</span>
          </a>
        </div>
      </section>

      <nav class="resource-topics" aria-label="Rehber konuları">
        <?php foreach ($catalog as $id => $group): ?>
          <a href="#<?= view_e($id) ?>"><?= view_e($group['title']) ?></a>
        <?php endforeach; ?>
      </nav>

      <?php foreach ($catalog as $id => $group): ?>
        <section class="resource-group" id="<?= view_e($id) ?>" aria-labelledby="<?= view_e($id) ?>-baslik">
          <h2 id="<?= view_e($id) ?>-baslik"><?= view_e($group['title']) ?></h2>
          <div class="resource-grid">
            <?php foreach ($group['articles'] as $slug => $guide): ?>
              <article class="cv-card resource-tile">
                <h3><a href="<?= COVISCA_GUIDES_PATH . '/' . view_e($slug) ?>"><?= view_e($guide['title']) ?></a></h3>
                <p><?= view_e($guide['description']) ?></p>
              </article>
            <?php endforeach; ?>
          </div>
        </section>
      <?php endforeach; ?>
    </div>
<?php }

function app_seller_guide_content(array $guide, string $route, ?array $workbook): void {
    [$actionUrl, $actionLabel] = match ($guide['next_step']) {
        'ornek' => [COVISCA_PROFIT_GUIDE_PATH . '?ornek=perde#hesaplayici', 'Perde örneğini hesaplayıcıda aç'],
        'hesap' => [COVISCA_PROFIT_GUIDE_PATH, 'Kendi sipariş kârını hesapla'],
        'magaza' => ['/giris?kayit=1', 'Mağazanı bağla'],
    };
    $slug = substr($route, strlen(COVISCA_GUIDES_PATH) + 1);
    $related = [];
    foreach (app_seller_guide_catalog() as $group) {
        if (isset($group['articles'][$slug])) {
            $related = array_slice(array_diff_key($group['articles'], [$slug => true]), 0, 3, true);
            break;
        }
    }
    ?>
    <article class="cv-resource resource-article">
      <a class="resource-back" href="<?= COVISCA_GUIDES_PATH ?>">← Tüm satıcı rehberleri</a>
      <header class="resource-intro resource-article-intro">
        <h1><?= view_e($guide['title']) ?></h1>
        <p><?= view_e($guide['description']) ?></p>
      </header>

      <div class="resource-article-layout">
        <div class="resource-prose">
          <?php if ($workbook !== null): app_guide_workbook_content($workbook); endif; ?>
          <?php if (isset($guide['case'])): ?>
            <dl class="resource-case" aria-label="Temsili hesap sonuçları">
              <?php foreach ($guide['case'] as $label => $value): ?>
                <div><dt><?= view_e($label) ?></dt><dd><?= view_e($value) ?></dd></div>
              <?php endforeach; ?>
            </dl>
          <?php endif; ?>

          <?php $sectionNumber = 0; ?>
          <?php foreach ($guide['sections'] as $heading => $body): ?>
            <section id="konu-<?= ++$sectionNumber ?>">
              <h2><?= view_e($heading) ?></h2>
              <p><?= view_e($body) ?></p>
            </section>
          <?php endforeach; ?>

          <?php if (isset($guide['checklist'])): ?>
            <section class="resource-checklist">
              <h2>Mağazanda kontrol et</h2>
              <ul>
                <?php foreach ($guide['checklist'] as $item): ?><li><?= view_e($item) ?></li><?php endforeach; ?>
              </ul>
            </section>
          <?php endif; ?>

          <?php if ($workbook !== null): ?>
            <section class="cv-guide-questions">
              <h2>Sık sorulanlar</h2>
              <?php foreach ($workbook['questions'] as $question => $answer): ?>
                <details><summary><?= view_e($question) ?></summary><p><?= view_e($answer) ?></p></details>
              <?php endforeach; ?>
            </section>
          <?php endif; ?>

          <div class="resource-action">
            <a class="cv-btn" href="<?= view_e($actionUrl) ?>"><?= view_e($actionLabel) ?></a>
          </div>
          <aside class="resource-sources" aria-label="Kaynaklar">
            <h2>Trendyol Akademi kaynakları</h2>
            <ul>
              <?php foreach ($guide['sources'] as $source => $label): ?>
                <li><a href="https://akademi.trendyol.com/satici-bilgi-merkezi/detay/<?= rawurlencode($source) ?>"><?= view_e($label) ?></a></li>
              <?php endforeach; ?>
            </ul>
          </aside>
        </div>
        <aside class="resource-article-rail">
          <nav aria-label="Bu rehberde">
            <strong>Bu rehberde</strong>
            <?php if ($workbook !== null): ?><a href="#uygulamali-hesap">Hesaplayıcı</a><?php endif; ?>
            <?php $sectionNumber = 0; ?>
            <?php foreach (array_keys($guide['sections']) as $heading): ?>
              <a href="#konu-<?= ++$sectionNumber ?>"><?= view_e($heading) ?></a>
            <?php endforeach; ?>
          </nav>
          <?php if ($related): ?>
            <nav aria-label="İlgili rehberler">
              <strong>İlgili rehberler</strong>
              <?php foreach ($related as $relatedSlug => $relatedGuide): ?>
                <a href="<?= COVISCA_GUIDES_PATH . '/' . view_e($relatedSlug) ?>"><?= view_e($relatedGuide['title']) ?></a>
              <?php endforeach; ?>
            </nav>
          <?php endif; ?>
        </aside>
      </div>
    </article>
<?php }
