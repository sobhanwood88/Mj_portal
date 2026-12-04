<?php
/**
 * دکوتاک — سایت‌مپ پویا  (آدرس عمومی: https://decotak.com/sitemap.xml)
 * شامل: صفحه‌ی اصلی، صفحه‌های ثابت، مجله، همه‌ی مقاله‌های منتشرشده، محصولات و سرویس‌ها (با تصویر).
 * با هر بار اضافه‌شدن مقاله به articles.json خودکار به‌روز می‌شود.
 */
define('DECOTAK_SEO', 1);
require __DIR__ . '/seo-lib.php';

$BASE = site_url();

function x($s)
{
    return htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

$siteTs = (int)@filemtime(__DIR__ . '/index.html');
if ($siteTs <= 0) $siteTs = time();
$siteMod = gmdate('Y-m-d', $siteTs);

$urls = array();

/* صفحه‌ی اصلی و صفحه‌های ثابت */
$urls[] = array('loc' => $BASE . '/', 'mod' => $siteMod, 'img' => array($BASE . '/images/og-image.jpg'));
foreach (array('shop', 'studio', 'about', 'contact', 'faq', 'ship', 'terms', 'privacy') as $p) {
    $urls[] = array('loc' => $BASE . '/' . $p, 'mod' => $siteMod, 'img' => array());
}

/* مجله و مقالات */
$arts = load_articles(true);
$blogMod = $siteMod;
foreach ($arts as $a) {
    if ($a['modified'] > $blogMod) $blogMod = $a['modified'];
}
$urls[] = array('loc' => $BASE . '/blog', 'mod' => $blogMod, 'img' => array());
foreach ($arts as $a) {
    $img = $a['image'] !== '' ? array(abs_url($a['image'])) : array();
    $urls[] = array('loc' => article_url($a['slug']), 'mod' => $a['modified'], 'img' => $img);
}

/* محصولات و سرویس‌های کامل (از products.json) */
$pj = read_json_file('products.json');
if ($pj !== null) {
    if (!empty($pj['products']) && is_array($pj['products'])) {
        foreach ($pj['products'] as $p) {
            if (!is_array($p) || empty($p['id'])) continue;
            if (isset($p['published']) && !$p['published']) continue;
            $img = !empty($p['image']) ? array(abs_url($p['image'])) : array();
            $urls[] = array('loc' => $BASE . '/product/' . (int)$p['id'], 'mod' => $siteMod, 'img' => $img);
        }
    }
    if (!empty($pj['bundles']) && is_array($pj['bundles'])) {
        foreach ($pj['bundles'] as $p) {
            if (!is_array($p) || empty($p['id'])) continue;
            if (isset($p['published']) && !$p['published']) continue;
            $img = !empty($p['image']) ? array(abs_url($p['image'])) : array();
            $urls[] = array('loc' => $BASE . '/bundle/' . (int)$p['id'], 'mod' => $siteMod, 'img' => $img);
        }
    }
}

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
foreach ($urls as $u) {
    echo "  <url>\n";
    echo '    <loc>' . x($u['loc']) . "</loc>\n";
    echo '    <lastmod>' . x($u['mod']) . "</lastmod>\n";
    foreach ($u['img'] as $im) {
        echo '    <image:image><image:loc>' . x($im) . "</image:loc></image:image>\n";
    }
    echo "  </url>\n";
}
echo '</urlset>' . "\n";
