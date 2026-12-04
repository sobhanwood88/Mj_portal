<?php
/**
 * دکوتاک — مجله‌ی سمت‌سرور (برای گوگل قابل‌خواندن)
 *   /blog          فهرست مقالات
 *   /blog/نامک      صفحه‌ی هر مقاله
 *   /rss.xml       فید RSS
 * مقالات از فایل articles.json خوانده می‌شوند.
 */
define('DECOTAK_SEO', 1);
require __DIR__ . '/seo-lib.php';

$BASE = site_url();
$BRAND = 'دکوتاک';

/* ---------- فید RSS ---------- */
if (isset($_GET['feed'])) {
    $arts = load_articles(true);
    header('Content-Type: application/rss+xml; charset=utf-8');
    header('Cache-Control: public, max-age=1800');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom"><channel>' . "\n";
    echo '<title>مجله دکوتاک</title>' . "\n";
    echo '<link>' . h($BASE . '/blog') . '</link>' . "\n";
    echo '<description>مقالات و راهنمای انتخاب سرویس خواب، تشک و مبلمان چوبی از دکوتاک</description>' . "\n";
    echo '<language>fa-IR</language>' . "\n";
    echo '<atom:link href="' . h($BASE . '/rss.xml') . '" rel="self" type="application/rss+xml" />' . "\n";
    foreach ($arts as $a) {
        $u = article_url($a['slug']);
        echo '<item><title>' . h($a['title']) . '</title><link>' . h($u) . '</link><guid isPermaLink="true">' . h($u) . '</guid>';
        echo '<pubDate>' . gmdate('r', strtotime($a['date'] . ' 08:00:00 UTC')) . '</pubDate>';
        echo '<description>' . h($a['excerpt'] !== '' ? $a['excerpt'] : $a['seoDesc']) . '</description></item>' . "\n";
    }
    echo '</channel></rss>';
    exit;
}

/* ---------- مسیر درخواست ---------- */
$reqPath = parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/blog', PHP_URL_PATH);
$reqPath = rawurldecode((string)$reqPath);
$slug = '';
if ($reqPath === '/blog/') {
    header('Location: ' . $BASE . '/blog', true, 301);
    exit;
}
if (preg_match('~^/blog/(.+)$~u', $reqPath, $mm)) {
    $slug = $mm[1];
    if (substr($slug, -1) === '/') {
        header('Location: ' . $BASE . article_path(rtrim($slug, '/')), true, 301);
        exit;
    }
} elseif (strpos($reqPath, '/blog/') === 0) {
    $slug = "\x00invalid"; // آدرس نامعتبر → ۴۰۴
}

$arts = load_articles(true);
$verify = trim((string)cfg('GOOGLE_SITE_VERIFICATION', ''));

/* ---------- قالب مشترک صفحه ---------- */
function page_html($o, $content)
{
    global $BASE, $verify;
    $robots = !empty($o['noindex']) ? 'noindex,follow' : 'index,follow,max-image-preview:large,max-snippet:-1';
    $img = isset($o['image']) && $o['image'] !== '' ? abs_url($o['image']) : $BASE . '/images/og-image.jpg';
    $t = h($o['title']);
    $d = h($o['desc']);
    $c = h($o['canonical']);
    $type = isset($o['ogType']) ? $o['ogType'] : 'website';
    $h = '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8">' . "\n";
    $h .= '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
    $h .= '<title>' . $t . '</title>' . "\n";
    $h .= '<meta name="description" content="' . $d . '">' . "\n";
    $h .= '<meta name="robots" content="' . $robots . '">' . "\n";
    $h .= '<link rel="canonical" href="' . $c . '">' . "\n";
    if ($verify !== '') $h .= '<meta name="google-site-verification" content="' . h($verify) . '">' . "\n";
    $h .= '<meta name="theme-color" content="#1f8884">' . "\n";
    $h .= '<meta property="og:site_name" content="دکوتاک | Decotak">' . "\n";
    $h .= '<meta property="og:locale" content="fa_IR">' . "\n";
    $h .= '<meta property="og:type" content="' . h($type) . '">' . "\n";
    $h .= '<meta property="og:title" content="' . $t . '">' . "\n";
    $h .= '<meta property="og:description" content="' . $d . '">' . "\n";
    $h .= '<meta property="og:url" content="' . $c . '">' . "\n";
    $h .= '<meta property="og:image" content="' . h($img) . '">' . "\n";
    if ($type === 'article') {
        if (!empty($o['published'])) $h .= '<meta property="article:published_time" content="' . h($o['published']) . '">' . "\n";
        if (!empty($o['modified'])) $h .= '<meta property="article:modified_time" content="' . h($o['modified']) . '">' . "\n";
    }
    $h .= '<meta name="twitter:card" content="summary_large_image">' . "\n";
    $h .= '<meta name="twitter:title" content="' . $t . '">' . "\n";
    $h .= '<meta name="twitter:description" content="' . $d . '">' . "\n";
    $h .= '<meta name="twitter:image" content="' . h($img) . '">' . "\n";
    $h .= '<link rel="icon" href="/favicon.ico" sizes="any">' . "\n";
    $h .= '<link rel="icon" type="image/png" sizes="48x48" href="/images/favicon-48.png">' . "\n";
    $h .= '<link rel="apple-touch-icon" href="/images/apple-touch-icon.png">' . "\n";
    $h .= '<link rel="manifest" href="/manifest.webmanifest">' . "\n";
    $h .= '<link rel="alternate" type="application/rss+xml" title="مجله دکوتاک" href="' . h($BASE . '/rss.xml') . '">' . "\n";
    if (!empty($o['ld'])) {
        foreach ($o['ld'] as $ld) $h .= '<script type="application/ld+json">' . json_ld($ld) . '</script>' . "\n";
    }
    $h .= '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n";
    $h .= '<link href="https://fonts.googleapis.com/css2?family=Vazirmatn:wght@300;400;600&display=swap" rel="stylesheet">' . "\n";
    $h .= '<style>' . page_css() . '</style></head><body>' . "\n";
    $h .= '<header class="top"><a class="lg" href="/" aria-label="دکوتاک"><img src="/images/logo.png" alt="دکوتاک" width="160" height="33"></a>';
    $h .= '<nav aria-label="منوی اصلی"><a href="/">خانه</a><a href="/shop">فروشگاه</a><a href="/blog">مجله</a><a href="/about">درباره ما</a><a href="/contact">تماس</a></nav></header>' . "\n";
    $h .= '<main>' . $content . '</main>' . "\n";
    $h .= '<footer><div class="fw"><a href="/">دکوتاک</a><a href="/shop">فروشگاه</a><a href="/blog">مجله</a><a href="/about">درباره ما</a><a href="/contact">تماس با ما</a><a href="/faq">سوالات متداول</a><a href="/ship">راهنمای ارسال</a><a href="/terms">قوانین خرید</a><a href="/privacy">حریم خصوصی</a></div>';
    $h .= '<p>© دکوتاک | Decotak — برای خانه‌ای که شبیه شماست.</p></footer></body></html>';
    return $h;
}

function page_css()
{
    return ':root{--bg:#faf8f3;--ink:#1c3532;--mut:#66797a;--tq:#0f6b67;--line:#e6e1d5;--sg:#e8f0eb}'
        . '*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:400 16px/1.9 Vazirmatn,Tahoma,system-ui,sans-serif}'
        . 'a{color:var(--tq);text-decoration:none}a:hover{text-decoration:underline}'
        . '.top{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:10px 18px;background:#fff;border-bottom:1px solid var(--line)}'
        . '.lg img{display:block;height:36px;width:auto}.top nav{display:flex;gap:4px;flex-wrap:wrap}.top nav a{padding:4px 12px;border-radius:99px;color:var(--ink)}.top nav a:hover{background:var(--sg);text-decoration:none}'
        . 'main{max-width:760px;margin:0 auto;padding:18px 18px 50px}'
        . '.bc{color:var(--mut);font-size:13px;margin:10px 0 18px}.bc a{color:var(--mut)}'
        . '.ey{display:block;color:var(--tq);font-weight:600;font-size:13px}'
        . 'h1{font-size:clamp(24px,5vw,34px);line-height:1.5;margin:6px 0 10px}h2{font-size:22px;margin:30px 0 8px}h3{font-size:18px;margin:22px 0 6px}'
        . '.meta{color:var(--mut);font-size:13px;margin-bottom:16px}'
        . '.hero{width:100%;aspect-ratio:16/9;object-fit:cover;border-radius:18px;display:block;margin:6px 0 22px;background:var(--sg)}'
        . '.post p,.post li{font-size:16.5px;line-height:2.05}.post p{margin:0 0 14px}.post ul{padding-inline-start:22px}.post img{max-width:100%;height:auto;border-radius:14px}'
        . '.lead{color:var(--mut);margin:0 0 20px}'
        . '.card{display:flex;gap:14px;align-items:flex-start;background:#fff;border:1px solid var(--line);border-radius:16px;padding:12px;margin:0 0 12px;color:var(--ink)}.card:hover{border-color:var(--tq);text-decoration:none}'
        . '.card img{width:112px;height:84px;object-fit:cover;border-radius:12px;flex:none;background:var(--sg)}.card b{display:block;font-size:17px}.card small{color:var(--mut)}.card p{margin:2px 0 0;color:var(--mut);font-size:14px;line-height:1.8}'
        . '.cta{margin:34px 0 10px;background:var(--sg);border-radius:20px;padding:22px 18px;text-align:center}.cta p{margin:0 0 12px;color:var(--mut)}'
        . '.btn{display:inline-block;background:var(--tq);color:#fff;border-radius:14px;padding:10px 22px;font-weight:600}.btn:hover{text-decoration:none;opacity:.92}'
        . '.rel h2{margin-top:36px}'
        . 'footer{background:#f5f1e9;border-top:1px solid var(--line);padding:24px 18px;text-align:center;color:var(--mut);font-size:13.5px}'
        . '.fw{display:flex;gap:6px 18px;flex-wrap:wrap;justify-content:center;margin-bottom:10px}.fw a{color:var(--mut)}'
        . '@media(max-width:520px){.card{flex-direction:column}.card img{width:100%;height:150px}}';
}

function org_ld()
{
    global $BASE;
    return array(
        '@type' => 'Organization',
        '@id'   => $BASE . '/#organization',
        'name'  => 'دکوتاک',
        'alternateName' => 'Decotak',
        'url'   => $BASE . '/',
        'logo'  => array('@type' => 'ImageObject', 'url' => $BASE . '/images/icon-512.png', 'width' => 512, 'height' => 512),
    );
}

function crumb_ld($items)
{
    $list = array();
    $i = 1;
    foreach ($items as $it) {
        $list[] = array('@type' => 'ListItem', 'position' => $i++, 'name' => $it[0], 'item' => $it[1]);
    }
    return array('@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $list);
}

function card_html($a)
{
    $img = $a['image'] !== '' ? $a['image'] : '/images/og-image.jpg';
    $s = '<a class="card" href="' . h(article_path($a['slug'])) . '">';
    $s .= '<img src="' . h($img) . '" alt="" loading="lazy" width="112" height="84"><span>';
    $s .= '<b>' . h($a['title']) . '</b><small>' . h(display_date($a)) . '</small>';
    if ($a['excerpt'] !== '') $s .= '<p>' . h($a['excerpt']) . '</p>';
    return $s . '</span></a>';
}

$fileMod = max((int)@filemtime(__FILE__), (int)@filemtime(__DIR__ . '/articles.json'), (int)@filemtime(__DIR__ . '/seo-lib.php'));

/* ---------- صفحه‌ی فهرست ---------- */
if ($slug === '') {
    $latest = $fileMod;
    foreach ($arts as $a) $latest = max($latest, (int)strtotime($a['modified'] . ' 00:00:00 UTC'));
    send_lastmod($latest);
    header('Cache-Control: public, max-age=300');
    $items = array();
    $pos = 1;
    foreach ($arts as $a) {
        $items[] = array('@type' => 'ListItem', 'position' => $pos++, 'url' => article_url($a['slug']), 'name' => $a['title']);
    }
    $ld = array(
        array_merge(array('@context' => 'https://schema.org'), org_ld()),
        array(
            '@context' => 'https://schema.org',
            '@type'    => 'Blog',
            '@id'      => $BASE . '/blog#blog',
            'name'     => 'مجله دکوتاک',
            'url'      => $BASE . '/blog',
            'inLanguage' => 'fa-IR',
            'publisher' => array('@id' => $BASE . '/#organization'),
            'blogPost' => array_map(function ($a) {
                return array('@type' => 'BlogPosting', 'headline' => $a['title'], 'url' => article_url($a['slug']), 'datePublished' => $a['date']);
            }, $arts),
        ),
        array('@context' => 'https://schema.org', '@type' => 'ItemList', 'itemListElement' => $items),
        crumb_ld(array(array('خانه', $BASE . '/'), array('مجله', $BASE . '/blog'))),
    );
    $c = '<nav class="bc" aria-label="مسیر"><a href="/">خانه</a> › <span>مجله</span></nav>';
    $c .= '<small class="ey">مجله دکوتاک</small><h1>مقالات و راهنمای انتخاب</h1>';
    $c .= '<p class="lead">نکته‌های خواب، نگهداری و انتخاب سرویس.</p>';
    if ($arts) {
        foreach ($arts as $a) $c .= card_html($a);
    } else {
        $c .= '<p>هنوز مقاله‌ای منتشر نشده است.</p>';
    }
    echo page_html(array(
        'title'     => 'مجله دکوتاک | مقالات سرویس خواب، تشک و مبلمان چوبی',
        'desc'      => 'مقالات و راهنمای انتخاب تشک، تخت و نگهداری مبلمان چوبی از دکوتاک.',
        'canonical' => $BASE . '/blog',
        'ld'        => $ld,
    ), $c);
    exit;
}

/* ---------- صفحه‌ی یک مقاله ---------- */
$art = null;
foreach ($arts as $a) {
    if ($a['slug'] === $slug) { $art = $a; break; }
}

if ($art === null) {
    http_response_code(404);
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    $c = '<nav class="bc"><a href="/">خانه</a> › <a href="/blog">مجله</a></nav><h1>مقاله پیدا نشد</h1>';
    $c .= '<p class="lead">این مقاله وجود ندارد یا هنوز منتشر نشده است.</p>';
    foreach (array_slice($arts, 0, 5) as $a) $c .= card_html($a);
    $c .= '<p><a class="btn" href="/blog">بازگشت به مجله</a></p>';
    echo page_html(array(
        'title'     => 'مقاله پیدا نشد | دکوتاک',
        'desc'      => 'این مقاله وجود ندارد.',
        'canonical' => $BASE . '/blog',
        'noindex'   => true,
    ), $c);
    exit;
}

send_lastmod(max($fileMod, (int)strtotime($art['modified'] . ' 00:00:00 UTC')));
header('Cache-Control: public, max-age=300');

$url = article_url($art['slug']);
$title = $art['seoTitle'] !== '' ? $art['seoTitle'] : $art['title'] . ' | مجله دکوتاک';
$desc = $art['seoDesc'] !== '' ? $art['seoDesc'] : ($art['excerpt'] !== '' ? $art['excerpt'] : $art['title']);
$img = $art['image'] !== '' ? abs_url($art['image']) : $BASE . '/images/og-image.jpg';
$wordCount = count(preg_split('/\s+/u', trim(strip_tags($art['body'])), -1, PREG_SPLIT_NO_EMPTY));

$ld = array(
    array(
        '@context' => 'https://schema.org',
        '@type'    => 'BlogPosting',
        'mainEntityOfPage' => array('@type' => 'WebPage', '@id' => $url),
        'headline' => $art['title'],
        'description' => $desc,
        'image'    => array($img),
        'datePublished' => $art['date'],
        'dateModified'  => $art['modified'],
        'inLanguage' => 'fa-IR',
        'wordCount' => $wordCount,
        'author'   => array('@type' => 'Organization', 'name' => 'دکوتاک', 'url' => $BASE . '/'),
        'publisher' => org_ld(),
    ),
    crumb_ld(array(array('خانه', $BASE . '/'), array('مجله', $BASE . '/blog'), array($art['title'], $url))),
);

$c = '<article class="post"><nav class="bc" aria-label="مسیر"><a href="/">خانه</a> › <a href="/blog">مجله</a> › <span>' . h($art['title']) . '</span></nav>';
$c .= '<small class="ey">مجله دکوتاک</small><h1>' . h($art['title']) . '</h1>';
$c .= '<div class="meta"><time datetime="' . h($art['date']) . '">' . h(display_date($art)) . '</time></div>';
if ($art['image'] !== '') $c .= '<img class="hero" src="' . h($art['image']) . '" alt="' . h($art['title']) . '" width="1200" height="675">';
$c .= render_body($art['body']);
$c .= '<div class="cta"><p>سرویس خواب مناسب خودتان را در دکوتاک ببینید.</p><a class="btn" href="/shop">مشاهده محصولات</a></div></article>';

$rel = array();
foreach ($arts as $a) {
    if ($a['slug'] !== $art['slug']) $rel[] = $a;
    if (count($rel) >= 3) break;
}
if ($rel) {
    $c .= '<section class="rel"><h2>مقالات بیشتر</h2>';
    foreach ($rel as $a) $c .= card_html($a);
    $c .= '</section>';
}

echo page_html(array(
    'title'     => $title,
    'desc'      => $desc,
    'canonical' => $url,
    'image'     => $img,
    'ogType'    => 'article',
    'published' => $art['date'],
    'modified'  => $art['modified'],
    'ld'        => $ld,
), $c);
