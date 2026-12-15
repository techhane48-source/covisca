<?php
declare(strict_types=1);

const COVISCA_SEO_ORIGIN = 'https://covisca.com';
const COVISCA_ANALYTICS_PATH = '/trendyol-kar-analizi';
const COVISCA_COST_PATH = '/trendyol-urun-maliyet-takibi';
const COVISCA_GUIDES_PATH = '/rehberler';
const COVISCA_PRICE_BAND_GUIDE_PATH = COVISCA_GUIDES_PATH . '/trendyol-komisyon-tarifesi';

function app_seller_guide_catalog(): array {
    static $catalog = null;
    return $catalog ??= require __DIR__ . '/seller_guide_catalog.php';
}

function app_seller_guide(string $route): ?array {
    $slug = substr($route, strlen(COVISCA_GUIDES_PATH) + 1);
    foreach (app_seller_guide_catalog() as $group) {
        if (isset($group['articles'][$slug])) {
            return $group['articles'][$slug];
        }
    }
    return null;
}
const COVISCA_PROFIT_GUIDE_PATH = '/trendyol-kar-hesaplama';

function app_public_sitemap(): void {
    header('Content-Type: application/xml; charset=utf-8');
    echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
    echo "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
    $paths = ['/', '/fiyat', '/yardim', '/iletisim', '/hakkimizda', '/hukuki', COVISCA_PROFIT_GUIDE_PATH, COVISCA_GUIDES_PATH, COVISCA_ANALYTICS_PATH, COVISCA_COST_PATH];
    foreach (app_seller_guide_catalog() as $group) {
        foreach (array_keys($group['articles']) as $slug) {
            $paths[] = COVISCA_GUIDES_PATH . '/' . $slug;
        }
    }
    foreach ($paths as $path) {
        echo '  <url><loc>' . COVISCA_SEO_ORIGIN . $path . "</loc></url>\n";
    }
    echo "</urlset>\n";
}

function app_public_schema(string $path, string $title): array {
    if ($path === '/') {
        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                ['@type' => 'WebSite', 'name' => 'Covisca', 'url' => COVISCA_SEO_ORIGIN . '/'],
                ['@type' => 'Organization', 'name' => 'Covisca', 'url' => COVISCA_SEO_ORIGIN . '/',
                    'logo' => COVISCA_SEO_ORIGIN . '/assets/brand/covisca-logo.svg'],
            ],
        ];
    }
    $trail = [['Covisca', '/']];
    foreach (['/rehberler' => 'Satıcı rehberleri', '/yardim' => 'Yardım Merkezi', '/hukuki' => 'Hukuki belgeler'] as $parent => $label) {
        if (str_starts_with($path, $parent . '/')) {
            $trail[] = [$label, $parent];
        }
    }
    $trail[] = [$title, $path];
    $items = [];
    foreach ($trail as [$label, $url]) {
        $items[] = ['@type' => 'ListItem', 'position' => count($items) + 1, 'name' => $label, 'item' => COVISCA_SEO_ORIGIN . $url];
    }
    return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items];
}
