<?php
declare(strict_types=1);

const COVISCA_SEO_ORIGIN = 'https://covisca.com';
const COVISCA_GUIDES_PATH = '/rehberler';
const COVISCA_PRICE_BAND_GUIDE_PATH = '/rehberler/trendyol-komisyon-tarifesi';
const COVISCA_PROFIT_GUIDE_PATH = '/trendyol-kar-hesaplama';

function app_public_sitemap(): void {
    header('Content-Type: application/xml; charset=utf-8');
    echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
    echo "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
    foreach (['/', '/fiyat', '/yardim', '/iletisim', '/hakkimizda', COVISCA_PROFIT_GUIDE_PATH, COVISCA_GUIDES_PATH, COVISCA_PRICE_BAND_GUIDE_PATH] as $path) {
        echo '  <url><loc>' . COVISCA_SEO_ORIGIN . $path . "</loc></url>\n";
    }
    echo "</urlset>\n";
}
