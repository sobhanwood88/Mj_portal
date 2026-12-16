<?php
/**
 * Decotak — رندر سمت سرور برای سئو (متن اصلی هر صفحه بدون نیاز به جاوااسکریپت)
 *   - هر آدرس واقعی (/product/12 ، /shop/adult ، /journal/slug ...) با HTML کامل، عنوان، توضیح متا،
 *     canonical و داده‌ی ساختاریافته برگردانده می‌شود؛ بعد برنامه‌ی سایت همان را تحویل می‌گیرد.
 *   - آدرس تکراری (اسلش آخر، /index.html، /product/12-هرچیز) با ریدایرکت ۳۰۱ یکی می‌شود.
 *   - صفحه‌ی ناموجود، کد ۴۰۴ برمی‌گرداند.
 *   - /sitemap.xml را از روی اطلاعات زنده‌ی سایت می‌سازد.
 * این فایل جدا از notify.php است: اگر مشکلی داشته باشد فقط همین صفحه‌ها اثر می‌گیرند، نه سفارش و پنل.
 * مسیرها در .htaccess به این فایل می‌رسند.
 */
define('DT_SEO', 1);
ob_start(); // هر فاصله/خط خالیِ اضافه در config.php یا فایل‌های دیگر قبل از خروجی گرفته و دور ریخته می‌شود
require __DIR__ . '/notify.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');

// ---------- ابزارها ----------
function sx($s) { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function sfa($n) {
    return strtr(number_format((float) $n), ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹', ',' => '٬']);
}
function scut($s, $n) {
    $s = trim(preg_replace('/\s+/u', ' ', (string) $s));
    return mb_strlen($s, 'UTF-8') > $n ? mb_substr($s, 0, $n - 1, 'UTF-8') . '…' : $s;
}
function simg($u) {
    $u = trim((string) $u);
    if ($u === '' || strpos($u, 'data:') === 0) return '';
    if (preg_match('#^https?://#i', $u)) return $u;
    return '/' . ltrim($u, '/');
}
function sabs($u) {
    $u = simg($u);
    if ($u === '') return '';
    return preg_match('#^https?://#i', $u) ? $u : siteOrigin() . $u;
}
function son($list) {
    $out = [];
    foreach ((is_array($list) ? $list : []) as $x) {
        if (is_array($x) && !empty($x['on'])) $out[] = $x;
    }
    return $out;
}
function sgo($to) {
    header('Location: ' . siteOrigin() . $to, true, 301);
    exit;
}
// جایگزینی امن (متن جایگزین دلار و بک‌اسلش را تفسیر نکند)
function srep($pattern, $replacement, $subject) {
    return preg_replace_callback($pattern, function () use ($replacement) { return $replacement; }, $subject, 1);
}
function sstatic() {
    $f = __DIR__ . '/index.html';
    if (!is_file($f)) { http_response_code(404); echo 'index.html not found'; exit; }
    readfile($f);
    exit;
}

// ---------- متن‌های پیش‌فرض (همان که برنامه‌ی سایت وقتی چیزی ذخیره نشده نشان می‌دهد) ----------
$DEF_T = [
    'hTitle' => 'خانه، به سبک شما.',
    'hSub' => 'طراحی آرام، کیفیت ماندگار و جزئیاتی از جنس شما؛ از کارخانه‌ی خودمان تا اتاق شما.',
    'hCta' => 'کشف مجموعه‌ها',
    'clTitle' => 'هر فضا، یک داستان تازه',
    'adT' => 'مجموعه بزرگسال',
    'tnT' => 'مجموعه نوجوان',
    'catTitle' => 'دسته‌بندی‌ها',
    'ageTitle' => 'اتاق خواب، برای هر سن',
    'featTitle' => 'محصولات منتخب',
    'bunTitle' => 'سرویس‌های کامل اتاق خواب',
    'bunSub' => 'تخت، میز آرایش و تشک هماهنگ، با قیمت ویژه‌ی سرویس',
    'email' => 'admin@decotak.com',
    'phone' => '',
    'addr' => '',
];
$DEF_BR = [
    ['t' => 'شعبه اصلی', 'a' => 'اصفهان، بازار مبل رهنان، خیابان شریف شرقی، ما بین کوچه ۴۴ و ۴۲', 'p' => '09135507030'],
    ['t' => 'شعبه دوم', 'a' => 'اصفهان، بازار مبل رهنان، خیابان شریف شرقی، جنب کوچه ۵۷', 'p' => '03133315551'],
    ['t' => 'کارخانه', 'a' => 'اصفهان - رهنان', 'p' => '09135507030'],
];
$FAQ = [
    ['ارسال به کجا انجام می‌شود؟', 'به سراسر ایران. هزینه ارسال پیش از ثبت نهایی سفارش نمایش داده می‌شود.'],
    ['زمان تحویل چقدر است؟', 'هر محصول زمان تولید مخصوص خودش را دارد که در صفحه‌ی محصول و سبد خرید با تاریخ تقریبی نمایش داده می‌شود.'],
    ['چطور سفارشم را پیگیری کنم؟', 'کد پیگیری را در بخش «پیگیری سفارش» وارد کنید تا مرحله‌ی ساخت و تاریخ‌ها را ببینید.'],
    ['پرداخت چگونه است؟', 'پس از ثبت سفارش، کارشناس برای هماهنگی پرداخت تماس می‌گیرد.'],
];
$PAGES = [
    'about' => ['درباره دکوتاک | تولیدکننده سرویس خواب در اصفهان', 'آشنایی با دکوتاک، برندی از Jazini Brother’s؛ طراحی و تولید تخت، میز آرایش و تشک در کارخانه‌ی اصفهان با کنترل کیفیت.', 'درباره ما',
        '<p>Decotak برندی از Jazini Brother’s است که تخت، میز آرایش، تشک، میز تحریر و لوازم اتاق خواب را در کارخانه‌ی خودش طراحی و تولید می‌کند و به سراسر ایران ارسال می‌کند.</p><p>هر سفارش پیش از بسته‌بندی بازرسی کیفیت می‌شود و مراحل ساخت آن با کد پیگیری قابل مشاهده است.</p>'],
    'contact' => ['تماس با دکوتاک | آدرس و شعبه‌های اصفهان', 'آدرس شعبه‌ها و کارخانه‌ی دکوتاک در اصفهان، راه‌های تماس و پیگیری سفارش سرویس خواب.', 'تماس با ما', ''],
    'faq' => ['سوالات متداول خرید سرویس خواب | دکوتاک', 'پاسخ سوال‌های رایج درباره ارسال، زمان تحویل، پرداخت و پیگیری سفارش تخت خواب و سرویس خواب دکوتاک.', 'سوالات متداول', ''],
    'terms' => ['قوانین و شرایط خرید از دکوتاک', 'شرایط ثبت سفارش، قیمت، موجودی و زمان تولید و تحویل محصولات دکوتاک.', 'قوانین و شرایط خرید',
        '<p>قیمت، موجودی و زمان تولید در زمان ثبت سفارش نمایش داده می‌شود. زمان تحویل تقریبی است و در صورت تغییر، به مشتری اطلاع داده می‌شود.</p><p>سفارش‌ها پس از تأیید کارشناس وارد مرحله‌ی تولید می‌شوند.</p>'],
    'privacy' => ['حریم خصوصی | دکوتاک', 'دکوتاک اطلاعات مشتریان را فقط برای ثبت، تولید و ارسال سفارش استفاده می‌کند.', 'حریم خصوصی',
        '<p>اطلاعات شما (نام، شماره تماس و آدرس) فقط برای ثبت، تولید و ارسال سفارش استفاده می‌شود و در اختیار دیگران قرار نمی‌گیرد، مگر برای ارسال کالا.</p>'],
    'shipping' => ['ارسال و تحویل سرویس خواب به سراسر ایران | دکوتاک', 'راهنمای ارسال و تحویل تخت خواب و سرویس خواب دکوتاک به سراسر ایران؛ هزینه حمل و زمان تحویل.', 'راهنمای ارسال و تحویل',
        '<p>ارسال به سراسر ایران انجام می‌شود. هزینه ارسال پیش از ثبت نهایی نمایش داده می‌شود و می‌تواند توسط مدیر فروش اصلاح شود. زمان تحویل برابر است با زمان تولید به‌علاوه‌ی زمان حمل.</p>'],
    'club' => ['باشگاه مشتریان دکوتاک | امتیاز و تخفیف خرید', 'با هر خرید تحویل‌شده از دکوتاک امتیاز بگیرید و در خرید بعدی تخفیف بگیرید؛ سطح‌های برنزی، نقره‌ای و طلایی.', 'باشگاه مشتریان',
        '<p>باشگاه مشتریان دکوتاک: با هر ۱ میلیون تومان خرید تحویل‌شده ۱ امتیاز می‌گیرید و هر امتیاز ۵۰ هزار تومان تخفیف در خرید بعدی دارد. سطح شما (برنزی، نقره‌ای، طلایی) با مجموع امتیازها بالا می‌رود.</p>'],
    'studio' => ['استودیو طراحی اتاق خواب | چیدمان آنلاین دکوتاک', 'اتاق خواب را پیش از ساخت طراحی کنید؛ رنگ دیوار، چیدمان و محصولات دکوتاک را در استودیوی آنلاین امتحان کنید.', 'استودیو طراحی اتاق خواب',
        '<p>اتاق را پیش از ساخت طراحی کنید؛ پالت رنگ و چیدمان را امتحان کنید و بعد محصولات را انتخاب کنید.</p>'],
];
$AG = ['adult' => 'بزرگسال', 'teen' => 'نوجوان'];

// ---------- داده ----------
$db = dbLoad();
if (!is_array($db) || !isset($db['PR']) || !is_array($db['PR'])) {
    // هنوز چیزی ذخیره نشده: برنامه‌ی سایت خودش با داده‌ی نمونه کار می‌کند
    if (isset($_GET['sitemap'])) { while (ob_get_level() > 0) { ob_end_clean(); } header('Content-Type: application/xml; charset=utf-8'); echo '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>' . sx(siteOrigin()) . '/</loc></url></urlset>'; exit; }
    sstatic();
}
$T = $DEF_T;
$tp = (isset($db['T']) && is_array($db['T'])) ? tPublic($db['T']) : [];
if (is_array($tp)) {
    foreach ($tp as $k => $v) { if (is_string($v) && $v !== '') $T[$k] = $v; }
}
$BR = (isset($tp['branches']) && is_array($tp['branches']) && count($tp['branches'])) ? $tp['branches'] : $DEF_BR;
$CT = (isset($db['CT']) && is_array($db['CT'])) ? $db['CT'] : [];
$PR = son($db['PR']);
$POSTS = son(isset($db['POSTS']) ? $db['POSTS'] : []);
$BU = [];
foreach ((isset($db['BU']) && is_array($db['BU'])) ? $db['BU'] : [] as $b) { if (is_array($b) && !(isset($b['on']) && (string) $b['on'] === '0')) $BU[] = $b; }
$O = siteOrigin();

function sfind($list, $key, $val) {
    foreach ($list as $x) { if (isset($x[$key]) && (string) $x[$key] === (string) $val) return $x; }
    return null;
}
// آدرس محصول/سرویس: اگر اسلاگ دارد با اسلاگ، وگرنه با شناسه‌ی عددی
function sslugfind($list, $v) {
    foreach ($list as $x) { if (is_array($x) && isset($x['slug']) && (string) $x['slug'] === (string) $v) return $x; }
    return null;
}
function purl($p, $kind = 'product') {
    return '/' . ($kind === 'bundle' ? 'bundle' : 'product') . '/' . (!empty($p['slug']) ? rawurlencode((string) $p['slug']) : (int) $p['id']);
}
// متن ساده با خط خالی بین بندها ← <p> ؛ خط‌هایی که با «• » شروع شوند فهرست می‌شوند
function sparas($t) {
    $o = '';
    foreach (preg_split('/\n{2,}/u', trim((string) $t)) as $b) { $b = trim($b); if ($b !== '') $o .= '<p>' . sx($b) . '</p>'; }
    return $o;
}
function sfeat($ft) {
    $o = '';
    foreach ((is_array($ft) ? $ft : []) as $x) { if (is_string($x) && trim($x) !== '') $o .= '<li>' . sx($x) . '</li>'; }
    return $o !== '' ? '<ul>' . $o . '</ul>' : '';
}
function sfaq($fq) {
    $o = '';
    foreach ((is_array($fq) ? $fq : []) as $x) { if (is_array($x) && !empty($x['q']) && !empty($x['a'])) $o .= '<h3>' . sx($x['q']) . '</h3><p>' . sx($x['a']) . '</p>'; }
    return $o !== '' ? '<h2>سوالات متداول</h2>' . $o : '';
}
function sfaq_ld($fq) {
    $m = [];
    foreach ((is_array($fq) ? $fq : []) as $x) { if (is_array($x) && !empty($x['q']) && !empty($x['a'])) $m[] = ['@type' => 'Question', 'name' => $x['q'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $x['a']]]; }
    return $m ? ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $m] : null;
}
function sctname($c) { global $CT; return isset($CT[$c]) ? (string) $CT[$c] : (string) $c; }

// ---------- تصویرهای مقاله (جای هر عکس: top / mid / end / pN) ----------
function spimgs($p) {
    $o = [];
    foreach ((isset($p['imgs']) && is_array($p['imgs'])) ? $p['imgs'] : [] as $x) {
        if (is_array($x) && !empty($x['u']) && simg($x['u']) !== '') $o[] = $x;
    }
    return $o;
}
function spcover($p) {
    $im = spimgs($p);
    foreach ($im as $x) { if (isset($x['pos']) && $x['pos'] === 'top') return $x['u']; }
    return $im ? $im[0]['u'] : '';
}
function spbody($p) {
    $ps = [];
    foreach (preg_split('/\n{2,}/', (string) (isset($p['body']) ? $p['body'] : '')) as $t) { if (trim($t) !== '') $ps[] = $t; }
    $n = count($ps);
    $title = isset($p['title']) ? (string) $p['title'] : '';
    $slots = [];
    foreach (spimgs($p) as $x) {
        $q = isset($x['pos']) ? (string) $x['pos'] : 'end';
        if ($q === 'top') $s = 0;
        elseif ($q === 'end' || $n === 0) $s = $n + 1;
        elseif ($q === 'mid') $s = max(1, (int) ceil($n / 2));
        elseif (preg_match('/^p(\d+)$/', $q, $m)) $s = min(max(1, (int) $m[1]), $n);
        else $s = $n + 1;
        $slots[$s][] = $x;
    }
    $fig = function ($x) use ($title) {
        $alt = (isset($x['alt']) && trim((string) $x['alt']) !== '') ? $x['alt'] : $title;
        return '<figure class="pf"><img src="' . sx(simg($x['u'])) . '" alt="' . sx($alt) . '" loading="lazy" decoding="async">' . (!empty($x['cap']) ? '<figcaption>' . sx($x['cap']) . '</figcaption>' : '') . '</figure>';
    };
    $out = '';
    foreach (isset($slots[0]) ? $slots[0] : [] as $x) $out .= $fig($x);
    foreach ($ps as $i => $t) {
        $out .= '<p>' . nl2br(sx($t)) . '</p>';
        foreach (isset($slots[$i + 1]) ? $slots[$i + 1] : [] as $x) $out .= $fig($x);
    }
    foreach (isset($slots[$n + 1]) ? $slots[$n + 1] : [] as $x) $out .= $fig($x);
    return $out;
}

// ---------- مقاله‌های ثابت (قالب‌های art-* داخل index.html) ----------
function sarts() {
    static $c = null;
    if ($c !== null) return $c;
    $c = [];
    $t = (string) @file_get_contents(__DIR__ . '/index.html');
    if (preg_match_all('#<template id="art-[a-z]+" data-p="([^"]*)" data-t="([^"]*)" data-d="([^"]*)" data-i="([^"]*)" data-n="([^"]*)" data-h="[^"]*">(.*?)</template>#su', $t, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            $p = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            $c[$p] = ['p' => $p, 't' => html_entity_decode($m[2], ENT_QUOTES, 'UTF-8'), 'd' => html_entity_decode($m[3], ENT_QUOTES, 'UTF-8'), 'i' => html_entity_decode($m[4], ENT_QUOTES, 'UTF-8'), 'n' => html_entity_decode($m[5], ENT_QUOTES, 'UTF-8'), 'b' => $m[6]];
        }
    }
    return $c;
}

// ---------- نقشه‌ی سایت ----------
if (isset($_GET['sitemap'])) {
    $urls = [['/', 1.0], ['/shop', 0.9], ['/shop/adult', 0.8], ['/shop/teen', 0.8], ['/journal', 0.6], ['/isfahan-bedroom', 0.9]];
    $seen = [];
    foreach ($PR as $p) { $c = (string) ($p['c'] ?? ''); if ($c !== '' && !isset($seen[$c])) { $seen[$c] = 1; $urls[] = ['/category/' . rawurlencode($c), 0.7]; } }
    $imgs = [];
    foreach ($PR as $p) {
        $u = purl($p);
        $urls[] = [$u, 0.8];
        $im = [];
        foreach (array_merge([isset($p['img']) ? $p['img'] : ''], (isset($p['gal']) && is_array($p['gal'])) ? $p['gal'] : []) as $g) { $a = sabs($g); if ($a !== '') $im[] = $a; }
        if ($im) $imgs[$u] = array_slice($im, 0, 8);
    }
    foreach (sarts() as $a) { $urls[] = [$a['p'], 0.7]; }
    foreach ($BU as $b) { $urls[] = [purl($b, 'bundle'), 0.7]; }
    foreach ($POSTS as $p) { if (!empty($p['slug'])) $urls[] = ['/journal/' . rawurlencode((string) $p['slug']), 0.6]; }
    foreach (['about', 'contact', 'faq', 'shipping', 'terms', 'privacy', 'club', 'studio'] as $pg) { $urls[] = ['/' . $pg, 0.5]; }
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/xml; charset=utf-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
    foreach ($urls as $u) {
        echo '<url><loc>' . sx($O . $u[0]) . '</loc><priority>' . number_format($u[1], 1) . '</priority>';
        if (isset($imgs[$u[0]])) { foreach ($imgs[$u[0]] as $i) echo '<image:image><image:loc>' . sx($i) . '</image:loc></image:image>'; }
        echo '</url>' . "\n";
    }
    echo '</urlset>';
    exit;
}

// ---------- مسیر درخواست و ریدایرکت آدرس‌های تکراری ----------
$uri = (string) parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
$raw = rawurldecode($uri);
$norm = '/' . trim($raw, '/');
if ($raw !== '/' && substr($raw, -1) === '/') sgo($norm);
if ($norm === '/index.html' || $norm === '/index.php' || $norm === '/seo.php') sgo('/');

// ---------- ساخت اجزای صفحه ----------
function snav() {
    return '<nav aria-label="صفحه‌های اصلی"><a href="/">خانه</a> · <a href="/shop">فروشگاه سرویس خواب و تخت خواب</a> · <a href="/shop/adult">سرویس خواب بزرگسال</a> · <a href="/shop/teen">سرویس خواب نوجوان</a> · <a href="/journal">مجله و مقالات</a> · <a href="/about">درباره دکوتاک</a> · <a href="/contact">تماس با ما</a> · <a href="/isfahan-bedroom">سرویس خواب اصفهان</a> · <a href="/faq">سوالات متداول</a> · <a href="/shipping">راهنمای ارسال و تحویل</a> · <a href="/club">باشگاه مشتریان</a> · <a href="/studio">استودیو طراحی اتاق خواب</a></nav>';
}
function scard($p) {
    $im = simg(isset($p['img']) ? $p['img'] : '');
    return '<div class="pc"><a href="' . sx(purl($p)) . '">' . ($im !== '' ? '<img src="' . sx($im) . '" alt="' . sx($p['n']) . '" loading="lazy" decoding="async">' : '') . '<b>' . sx($p['n']) . '</b></a><div>' . sx(sctname(isset($p['c']) ? $p['c'] : '')) . ' · ' . sx(sag(isset($p['a']) ? $p['a'] : 'adult')) . ' — ' . sfa($p['p']) . ' تومان</div></div>';
}
function sag($a) { global $AG; return isset($AG[$a]) ? $AG[$a] : $AG['adult']; }
function sbc($items) {
    $h = '<nav class="bc" aria-label="مسیر صفحه"><a href="/">خانه</a>';
    foreach ($items as $it) { $h .= ' › ' . (isset($it[1]) ? '<a href="' . sx($it[1]) . '">' . sx($it[0]) . '</a>' : '<span>' . sx($it[0]) . '</span>'); }
    return $h . '</nav>';
}
function sbc_ld($pairs) {
    global $O;
    $l = [['@type' => 'ListItem', 'position' => 1, 'name' => 'خانه', 'item' => $O . '/']];
    foreach ($pairs as $i => $c) { $l[] = ['@type' => 'ListItem', 'position' => $i + 2, 'name' => $c[0], 'item' => $O . $c[1]]; }
    return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $l];
}
function sbiz($desc) {
    preg_match('#<script type="application/json" id="orgld">(.*?)</script>#su', (string) @file_get_contents(__DIR__ . '/index.html'), $m);
    return json_decode((string) ($m[1] ?? ''), true);
}

$r = null; // نتیجه‌ی مسیریابی
$HOME_T = 'دکوتاک | سرویس خواب، تخت خواب و میز آرایش — تولید مستقیم کارخانه';
$HOME_D = 'خرید تخت خواب، میز آرایش، تشک و سرویس خواب کامل بزرگسال و نوجوان از کارخانه دکوتاک اصفهان؛ ساخت با کنترل کیفیت و ارسال به سراسر ایران.';
$m = [];

if ($norm === '/') {
    $cats = '';
    $seen = [];
    foreach ($PR as $p) { $c = (string) ($p['c'] ?? ''); if ($c !== '' && !isset($seen[$c])) { $seen[$c] = 1; $cats .= '<li><a href="/category/' . rawurlencode($c) . '">' . sx(sctname($c)) . '</a></li>'; } }
    $bun = '';
    foreach ($BU as $b) { $bun .= '<li><a href="/bundle/' . (int) $b['id'] . '">' . sx(isset($b['n']) ? $b['n'] : '') . '</a> — ' . sfa(isset($b['price']) ? $b['price'] : 0) . ' تومان</li>'; }
    $feat = '';
    foreach (array_slice($PR, 0, 8) as $p) { $feat .= scard($p); }
    $body = snav() . '<h1>' . sx($T['hTitle']) . '</h1><p>' . sx($T['hSub']) . '</p><p><a href="/shop">' . sx($T['hCta']) . '</a></p>'
        . ($cats !== '' ? '<h2>' . sx($T['catTitle']) . '</h2><ul>' . $cats . '</ul>' : '')
        . '<h2>' . sx($T['clTitle']) . '</h2><ul><li><a href="/shop/adult">' . sx($T['adT']) . ' — سرویس خواب بزرگسال؛ تخت، میز آرایش و تشک</a></li><li><a href="/shop/teen">' . sx($T['tnT']) . ' — سرویس خواب نوجوان؛ تخت و میز تحریر</a></li></ul>'
        . ($bun !== '' ? '<h2>' . sx($T['bunTitle']) . '</h2><p>' . sx($T['bunSub']) . '</p><ul>' . $bun . '</ul>' : '')
        . ($feat !== '' ? '<h2>' . sx($T['featTitle']) . '</h2>' . $feat : '');
    $r = ['status' => 200, 'title' => $HOME_T, 'desc' => $HOME_D, 'canon' => '/', 'robots' => 'index,follow,max-image-preview:large', 'type' => 'website', 'img' => '', 'body' => $body, 'ld' => [sbiz($HOME_D)]];
} elseif (preg_match('#^/shop(?:/(adult|teen))?$#', $norm, $m) || preg_match('#^/category/([^/]+)$#', $norm, $mc)) {
    $isCat = isset($mc[1]);
    $age = (!$isCat && isset($m[1])) ? $m[1] : '';
    $key = $isCat ? $mc[1] : '';
    if ($isCat && !isset($CT[$key]) && !sfind($PR, 'c', $key)) {
        $r = ['status' => 404];
    } else {
        $list = [];
        foreach ($PR as $p) {
            if ($isCat && (string) ($p['c'] ?? '') !== $key) continue;
            if ($age !== '' && (isset($p['a']) ? $p['a'] : 'adult') !== $age) continue;
            $list[] = $p;
        }
        if ($isCat) {
            $n = sctname($key); $h1 = $n; $title = 'خرید ' . $n . ' | قیمت و مشخصات | دکوتاک';
            $desc = 'قیمت و مشخصات انواع ' . $n . ' دکوتاک؛ ساخت کارخانه اصفهان با کنترل کیفیت، زمان تحویل مشخص و ارسال به سراسر ایران.';
            $canon = '/category/' . rawurlencode($key);
        } elseif ($age === 'adult') {
            $h1 = 'سرویس خواب بزرگسال'; $title = 'سرویس خواب بزرگسال؛ تخت، میز آرایش و تشک | دکوتاک';
            $desc = 'سرویس خواب بزرگسال دکوتاک: تخت خواب دو نفره، میز آرایش، کمد و تشک با ساخت سفارشی، کنترل کیفیت و ارسال به سراسر ایران.'; $canon = '/shop/adult';
        } elseif ($age === 'teen') {
            $h1 = 'سرویس خواب نوجوان'; $title = 'سرویس خواب نوجوان؛ تخت و میز تحریر | دکوتاک';
            $desc = 'سرویس خواب نوجوان دکوتاک: تخت یک نفره، میز تحریر و لوازم اتاق نوجوان با طراحی شیک و کیفیت کارخانه‌ای.'; $canon = '/shop/teen';
        } else {
            $h1 = 'فروشگاه'; $title = 'خرید سرویس خواب و تخت خواب | فروشگاه دکوتاک';
            $desc = 'فروشگاه دکوتاک: خرید آنلاین تخت خواب، میز آرایش، تشک و سرویس خواب کامل با قیمت کارخانه، ضمانت کیفیت و ارسال به سراسر ایران.'; $canon = '/shop';
        }
        $cards = '';
        foreach ($list as $p) { $cards .= scard($p); }
        $bl = '';
        foreach ($BU as $b) { if ($age === '' || (isset($b['a']) ? $b['a'] : 'adult') === $age) $bl .= '<li><a href="/bundle/' . (int) $b['id'] . '">' . sx(isset($b['n']) ? $b['n'] : '') . '</a></li>'; }
        $bcr = [['فروشگاه', '/shop']];
        if ($canon !== '/shop') $bcr[] = [$h1, $canon];
        $body = snav() . sbc($canon === '/shop' ? [['فروشگاه']] : [['فروشگاه', '/shop'], [$h1]]) . '<h1>' . sx($h1) . '</h1>'
            . ($bl !== '' ? '<h2>سرویس‌های کامل اتاق خواب</h2><ul>' . $bl . '</ul>' : '')
            . '<h2>محصولات</h2>' . ($cards !== '' ? $cards : '<p>محصولی در این بخش نیست.</p>');
        $r = ['status' => 200, 'title' => $title, 'desc' => $desc, 'canon' => $canon, 'robots' => 'index,follow,max-image-preview:large', 'type' => 'website', 'img' => '', 'body' => $body, 'ld' => [sbc_ld($bcr)]];
    }
} elseif (preg_match('#^/(product|bundle)/([^/]+)(/.*)?$#u', $norm, $m)) {
    $isP = $m[1] === 'product';
    $lst = $isP ? $PR : $BU;
    // هم با شناسه‌ی عددی (آدرس قدیمی) و هم با اسلاگ؛ آدرس عددی به آدرس اسلاگ‌دار ۳۰۱ می‌شود
    if (preg_match('#^(\d+)(.*)$#u', $m[2], $mm)) { $item = sfind($lst, 'id', (int) $mm[1]); } else { $item = sslugfind($lst, $m[2]); }
    if (!$item) {
        $r = ['status' => 404];
    } else {
        $id = (int) $item['id'];
        $canon = purl($item, $m[1]);
        if ($norm !== rawurldecode($canon)) sgo($canon);
        if ($isP) {
            $p = $item;
            $k = sctname(isset($p['c']) ? $p['c'] : '') ?: 'سرویس خواب';
            $title = !empty($p['st']) ? (string) $p['st'] : $p['n'] . ' | خرید ' . $k . ' ' . sag(isset($p['a']) ? $p['a'] : 'adult') . ' | دکوتاک';
            $desc = !empty($p['sd']) ? scut($p['sd'], 158) : scut($p['n'] . '؛ ' . (isset($p['d']) ? $p['d'] : '') . ' قیمت ' . sfa($p['p']) . ' تومان، ساخت کارخانه دکوتاک با ارسال به سراسر ایران.', 158);
            $parent = !empty($p['ps']) ? sslugfind($BU, $p['ps']) : null;
            $imgs = [];
            foreach (array_merge([isset($p['img']) ? $p['img'] : ''], (isset($p['gal']) && is_array($p['gal'])) ? $p['gal'] : []) as $g) { $a = simg($g); if ($a !== '') $imgs[] = $a; }
            $ih = '';
            foreach ($imgs as $i => $a) { $ih .= '<img src="' . sx($a) . '" alt="' . sx($p['n'] . ($i ? ' — تصویر ' . ($i + 1) : '')) . '"' . ($i ? ' loading="lazy"' : '') . ' decoding="async">'; }
            $rows = '';
            foreach ([['ابعاد', isset($p['dim']) ? $p['dim'] : ''], ['جنس و متریال', isset($p['mat']) ? $p['mat'] : ''], ['رنگ‌ها', isset($p['col']) ? $p['col'] : ''], ['موجودی', !empty($p['s']) ? sfa($p['s']) . ' عدد' : 'ناموجود'], ['زمان تولید', sfa(isset($p['days']) ? $p['days'] : 0) . ' روز کاری']] as $rw) {
                if ((string) $rw[1] !== '') $rows .= '<tr><th>' . sx($rw[0]) . '</th><td>' . sx($rw[1]) . '</td></tr>';
            }
            $rel = '';
            $n = 0;
            foreach ($PR as $x) {
                if ((int) $x['id'] === $id) continue;
                if ((string) ($x['c'] ?? '') === (string) ($p['c'] ?? '') || (isset($x['a']) ? $x['a'] : 'adult') === (isset($p['a']) ? $p['a'] : 'adult')) { $rel .= scard($x); if (++$n >= 4) break; }
            }
            $body = snav() . sbc([['فروشگاه', '/shop'], [$p['n']]]) . '<h1>' . sx($p['n']) . '</h1>' . $ih
                . '<p>' . sx(sctname(isset($p['c']) ? $p['c'] : '')) . ' · ' . sx(sag(isset($p['a']) ? $p['a'] : 'adult')) . '</p><p>' . sfa($p['p']) . ' تومان</p><p>' . sx(isset($p['d']) ? $p['d'] : '') . '</p>'
                . ($rows !== '' ? '<table>' . $rows . '</table>' : '')
                . sfeat(isset($p['ft']) ? $p['ft'] : [])
                . sparas(isset($p['dl']) ? $p['dl'] : '')
                . ($parent ? '<p>این محصول بخشی از <a href="' . sx(purl($parent, 'bundle')) . '">' . sx($parent['n']) . '</a> است.</p>' : '')
                . '<p><a href="/category/' . rawurlencode((string) ($p['c'] ?? '')) . '">مشاهده‌ی همه‌ی ' . sx(sctname(isset($p['c']) ? $p['c'] : '')) . '</a> · <a href="/shop/' . (isset($p['a']) && $p['a'] === 'teen' ? 'teen' : 'adult') . '">سرویس خواب ' . sx(sag(isset($p['a']) ? $p['a'] : 'adult')) . '</a></p>'
                . ($rel !== '' ? '<h2>محصولات مرتبط</h2>' . $rel : '');
            $ld = [[
                '@context' => 'https://schema.org', '@type' => 'Product', 'name' => $p['n'], 'description' => scut(isset($p['d']) ? $p['d'] : $p['n'], 300),
                'sku' => 'DT-' . $id, 'category' => $k, 'brand' => ['@type' => 'Brand', 'name' => 'دکوتاک'],
                'image' => array_map('sabs', $imgs),
                'offers' => ['@type' => 'Offer', 'url' => $O . $canon, 'priceCurrency' => 'IRR', 'price' => (string) round($p['p'] * 10),
                    'availability' => !empty($p['s']) ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock', 'itemCondition' => 'https://schema.org/NewCondition',
                    'seller' => ['@type' => 'Organization', 'name' => 'دکوتاک']],
            ], sbc_ld([['فروشگاه', '/shop'], [$p['n'], $canon]])];
            $r = ['status' => 200, 'title' => $title, 'desc' => $desc, 'canon' => $canon, 'robots' => 'index,follow,max-image-preview:large', 'type' => 'product', 'img' => isset($imgs[0]) ? $imgs[0] : '', 'body' => $body, 'ld' => $ld];
        } else {
            $b = $item;
            $its = [];
            foreach ((isset($b['items']) && is_array($b['items']) ? $b['items'] : []) as $iid) { $x = sfind($PR, 'id', $iid); if ($x) $its[] = $x; }
            $names = [];
            $sum = 0;
            $lis = '';
            foreach ($its as $x) { $names[] = $x['n']; $sum += (float) $x['p']; $lis .= '<li><a href="' . sx(purl($x)) . '">' . sx($x['n']) . '</a> — ' . sfa($x['p']) . ' تومان</li>'; }
            $bn = isset($b['n']) ? $b['n'] : 'سرویس خواب';
            $price = isset($b['price']) ? $b['price'] : 0;
            $title = !empty($b['st']) ? (string) $b['st'] : $bn . ' | سرویس خواب کامل ' . sag(isset($b['a']) ? $b['a'] : 'adult') . ' | دکوتاک';
            $desc = !empty($b['sd']) ? scut($b['sd'], 158) : scut($bn . ': ' . implode('، ', $names) . (!empty($b['desc']) ? '. ' . $b['desc'] : '') . ' با قیمت ویژه ' . sfa($price) . ' تومان.', 158);
            $im = simg(!empty($b['img']) ? $b['img'] : (isset($its[0]['img']) ? $its[0]['img'] : ''));
            $body = snav() . sbc([['فروشگاه', '/shop'], [$bn]]) . '<h1>' . sx($bn) . '</h1>' . ($im !== '' ? '<img src="' . sx($im) . '" alt="' . sx($bn) . '" decoding="async">' : '')
                . '<p>' . sx(isset($b['desc']) ? $b['desc'] : '') . '</p><p>' . sfa($price) . ' تومان' . ($sum > $price ? ' (مجموع جداگانه: ' . sfa($sum) . ' تومان)' : '') . '</p>'
                . ($lis !== '' ? '<h2>اقلام این سرویس</h2><ul>' . $lis . '</ul>' : '')
                . sparas(isset($b['dl']) ? $b['dl'] : '')
                . sfaq(isset($b['fq']) ? $b['fq'] : [])
                . '<p><a href="/shop/' . (isset($b['a']) && $b['a'] === 'teen' ? 'teen' : 'adult') . '">سرویس‌های خواب ' . sx(sag(isset($b['a']) ? $b['a'] : 'adult')) . '</a></p>';
            $ld = [[
                '@context' => 'https://schema.org', '@type' => 'Product', 'name' => $bn, 'description' => scut(!empty($b['desc']) ? $b['desc'] : $desc, 300), 'sku' => 'DT-SET-' . $id,
                'brand' => ['@type' => 'Brand', 'name' => 'دکوتاک'], 'image' => $im !== '' ? [sabs($im)] : [],
                'offers' => ['@type' => 'Offer', 'url' => $O . $canon, 'priceCurrency' => 'IRR', 'price' => (string) round($price * 10), 'availability' => 'https://schema.org/InStock', 'seller' => ['@type' => 'Organization', 'name' => 'دکوتاک']],
            ], sbc_ld([['فروشگاه', '/shop'], [$bn, $canon]])];
            if ($fl = sfaq_ld(isset($b['fq']) ? $b['fq'] : [])) $ld[] = $fl;
            $r = ['status' => 200, 'title' => $title, 'desc' => $desc, 'canon' => $canon, 'robots' => 'index,follow,max-image-preview:large', 'type' => 'product', 'img' => $im, 'body' => $body, 'ld' => $ld];
        }
    }
} elseif ($norm === '/isfahan-bedroom') {
    preg_match('#<template id="isf">(.*?)</template>#su', (string) @file_get_contents(__DIR__ . '/index.html'), $tm);
    if (empty($tm[1])) sstatic();
    preg_match_all('#<details class="q" open><summary>(.*?)</summary><p>(.*?)</p></details>#su', $tm[1], $fq, PREG_SET_ORDER);
    $qa = [];
    foreach ($fq as $f) $qa[] = ['@type' => 'Question', 'name' => $f[1], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f[2]]];
    $r = ['status' => 200, 'title' => 'سرویس خواب اصفهان | کارخانه و فروشگاه دکوتاک در رهنان', 'desc' => 'خرید سرویس خواب اصفهان مستقیم از کارخانه دکوتاک؛ تخت خواب، میز آرایش و تشک بزرگسال و نوجوان. دو فروشگاه حضوری در بازار مبل رهنان اصفهان و ارسال به سراسر ایران.', 'canon' => '/isfahan-bedroom', 'robots' => 'index,follow,max-image-preview:large', 'type' => 'website', 'img' => '', 'body' => snav() . $tm[1],
        'ld' => [sbiz(''), sbc_ld([['سرویس خواب در اصفهان', '/isfahan-bedroom']]), ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $qa]]];
} elseif (isset(sarts()[$norm])) {
    $a = sarts()[$norm];
    $r = ['status' => 200, 'title' => $a['t'], 'desc' => $a['d'], 'canon' => $a['p'], 'robots' => 'index,follow,max-image-preview:large', 'type' => 'article', 'img' => $a['i'], 'body' => snav() . $a['b'],
        'ld' => [['@context' => 'https://schema.org', '@type' => 'Article', 'headline' => scut($a['n'], 110), 'description' => $a['d'], 'image' => [sabs($a['i'])], 'mainEntityOfPage' => $O . $a['p'], 'inLanguage' => 'fa',
            'author' => ['@type' => 'Organization', 'name' => 'دکوتاک'], 'publisher' => ['@type' => 'Organization', 'name' => 'دکوتاک', 'logo' => ['@type' => 'ImageObject', 'url' => $O . '/assets/logo-header.png']]],
            sbc_ld([['سرویس خواب در اصفهان', '/isfahan-bedroom'], [$a['n'], $a['p']]])]];
} elseif ($norm === '/journal') {
    $l = '';
    foreach (sarts() as $a) { $l .= '<article><h2><a href="' . sx($a['p']) . '">' . sx($a['n']) . '</a></h2><p>' . sx($a['d']) . '</p></article>'; }
    foreach ($POSTS as $p) { if (!empty($p['slug'])) $l .= '<article><h2><a href="/journal/' . rawurlencode((string) $p['slug']) . '">' . sx(isset($p['title']) ? $p['title'] : '') . '</a></h2><p>' . sx(isset($p['excerpt']) ? $p['excerpt'] : '') . '</p></article>'; }
    $body = snav() . sbc([['مجله']]) . '<h1>مقالات و راهنمای انتخاب</h1><p>نکته‌های خواب، نگهداری و انتخاب سرویس.</p>' . ($l !== '' ? $l : '<p>هنوز مقاله‌ای منتشر نشده است.</p>');
    $r = ['status' => 200, 'title' => 'مجله دکوتاک | راهنمای انتخاب تشک و سرویس خواب', 'desc' => 'مقالات و راهنمای انتخاب تشک، تخت و نگهداری مبلمان چوبی از دکوتاک.', 'canon' => '/journal', 'robots' => 'index,follow,max-image-preview:large', 'type' => 'website', 'img' => '', 'body' => $body, 'ld' => [sbc_ld([['مجله', '/journal']])]];
} elseif (preg_match('#^/journal/(.+)$#u', $norm, $m)) {
    $p = sfind($POSTS, 'slug', $m[1]);
    if (!$p) {
        $r = ['status' => 404];
    } else {
        $title = (!empty($p['seoTitle']) ? $p['seoTitle'] : $p['title']) . ' | دکوتاک';
        $desc = scut(!empty($p['seoDesc']) ? $p['seoDesc'] : (!empty($p['excerpt']) ? $p['excerpt'] : $p['title']), 158);
        $paras = spbody($p);
        $more = '';
        $n = 0;
        foreach ($POSTS as $x) { if (isset($x['slug']) && $x['slug'] !== $p['slug'] && $n < 3) { $more .= '<li><a href="/journal/' . rawurlencode((string) $x['slug']) . '">' . sx($x['title']) . '</a></li>'; $n++; } }
        $prods = '';
        foreach (array_slice($PR, 0, 3) as $x) { $prods .= '<li><a href="' . sx(purl($x)) . '">' . sx($x['n']) . '</a></li>'; }
        $body = snav() . sbc([['مجله', '/journal'], [$p['title']]]) . '<article><h1>' . sx($p['title']) . '</h1>' . $paras . '</article>'
            . ($more !== '' ? '<h2>مقالات دیگر</h2><ul>' . $more . '</ul>' : '') . ($prods !== '' ? '<h2>محصولات پیشنهادی</h2><ul>' . $prods . '</ul>' : '');
        $path = '/journal/' . rawurlencode((string) $p['slug']);
        if ($norm !== '/journal/' . $p['slug']) sgo($path);
        $r = ['status' => 200, 'title' => $title, 'desc' => $desc, 'canon' => $path, 'robots' => 'index,follow,max-image-preview:large', 'type' => 'article', 'img' => spcover($p), 'body' => $body,
            'ld' => [['@context' => 'https://schema.org', '@type' => 'Article', 'image' => (array_values(array_filter(array_map(function ($x) { return sabs($x['u']); }, spimgs($p)))) ?: [$O . '/assets/og-decotak.jpg']), 'headline' => scut($p['title'], 110), 'description' => $desc, 'mainEntityOfPage' => $O . $path, 'inLanguage' => 'fa',
                'author' => ['@type' => 'Organization', 'name' => 'دکوتاک'], 'publisher' => ['@type' => 'Organization', 'name' => 'دکوتاک', 'logo' => ['@type' => 'ImageObject', 'url' => $O . '/assets/logo-header.png']]],
                sbc_ld([['مجله', '/journal'], [$p['title'], $path]])]];
    }
} elseif (preg_match('#^/(about|contact|faq|terms|privacy|shipping|club|studio)$#', $norm, $m)) {
    $pg = $PAGES[$m[1]];
    $content = $pg[3];
    $ld = [sbc_ld([[$pg[2], $norm]])];
    if ($m[1] === 'faq') {
        $content = '';
        $qa = [];
        foreach ($FAQ as $f) { $content .= '<details class="q" open><summary>' . sx($f[0]) . '</summary><p>' . sx($f[1]) . '</p></details>'; $qa[] = ['@type' => 'Question', 'name' => $f[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f[1]]]; }
        $ld[] = ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $qa];
    } elseif ($m[1] === 'contact') {
        $content = '<div class="card">' . (!empty($T['phone']) ? '<p>تلفن: ' . sx($T['phone']) . '</p>' : '') . (!empty($T['email']) ? '<p>ایمیل: ' . sx($T['email']) . '</p>' : '') . (!empty($T['addr']) ? '<p>آدرس: ' . sx($T['addr']) . '</p>' : '');
        foreach ($BR as $b) { if (!empty($b['t']) || !empty($b['a'])) $content .= '<p>' . sx(isset($b['t']) ? $b['t'] : '') . ': ' . sx(isset($b['a']) ? $b['a'] : '') . (!empty($b['p']) ? ' — ' . sx($b['p']) : '') . '</p>'; }
        $content .= '<p>ساعت کاری فروشگاه‌ها و کارخانه: ۹ صبح تا ۱۱ شب.</p>';
        $content .= '<p>برای سفارش و مشاوره از همین سایت سفارش ثبت کنید؛ کارشناس فروش با شما تماس می‌گیرد.</p></div>';
        $ld[] = sbiz($pg[1]);
    }
    $body = snav() . sbc([[$pg[2]]]) . '<h1>' . sx($pg[2]) . '</h1>' . $content
        . '<p>بیشتر بخوانید: <a href="/shop">فروشگاه سرویس خواب و تخت خواب</a> · <a href="/journal">مجله و راهنمای انتخاب</a> · <a href="/faq">سوالات متداول</a></p>';
    $r = ['status' => 200, 'title' => $pg[0], 'desc' => $pg[1], 'canon' => $norm, 'robots' => 'index,follow,max-image-preview:large', 'type' => 'website', 'img' => '', 'body' => $body, 'ld' => $ld];
} else {
    $r = ['status' => 404];
}

// ---------- صفحه‌ی ۴۰۴ (کد وضعیت ۴۰۴ + محتوای قابل‌فهم؛ برنامه‌ی سایت همان را نشان می‌دهد) ----------
if ($r['status'] === 404) {
    $r = ['status' => 404, 'title' => 'صفحه پیدا نشد | دکوتاک', 'desc' => 'این آدرس وجود ندارد.', 'canon' => '', 'robots' => 'noindex,follow', 'type' => 'website', 'img' => '',
        'body' => snav() . '<h1>صفحه‌ای که دنبالش بودید پیدا نشد</h1><p>ممکن است آدرس تغییر کرده یا محصول دیگر موجود نباشد. از لینک‌های بالا ادامه دهید یا <a href="/shop">محصولات دکوتاک</a> را ببینید.</p>', 'ld' => []];
}

// ---------- قرار دادن در قالب index.html ----------
$tpl = @file_get_contents(__DIR__ . '/index.html');
if (!is_string($tpl) || !preg_match('#<main id="app" class="ssr">.*?</main>#su', $tpl, $mm, PREG_OFFSET_CAPTURE)) sstatic();
$tpl = substr($tpl, 0, $mm[0][1]) . '<main id="app" class="ssr">' . $r['body'] . '</main>' . substr($tpl, $mm[0][1] + strlen($mm[0][0]));
$tpl = srep('#<title>.*?</title>#su', '<title>' . sx($r['title']) . '</title>', $tpl);
$tpl = srep('#<meta name="description" content="[^"]*">#u', '<meta name="description" content="' . sx($r['desc']) . '">', $tpl);
$tpl = srep('#<meta name="robots" content="[^"]*">#u', '<meta name="robots" content="' . sx($r['robots']) . '">', $tpl);
$tpl = preg_replace('#<meta property="og:[a-z_:]+" content="[^"]*">\s*#u', '', $tpl);
$head = '';
if ($r['canon'] !== '') $head .= '<link rel="canonical" href="' . sx($O . $r['canon']) . '">' . "\n";
$head .= '<meta property="og:title" content="' . sx($r['title']) . '"><meta property="og:description" content="' . sx($r['desc']) . '"><meta property="og:type" content="' . sx($r['type']) . '"><meta property="og:site_name" content="دکوتاک"><meta property="og:locale" content="fa_IR">';
if ($r['canon'] !== '') $head .= '<meta property="og:url" content="' . sx($O . $r['canon']) . '">';
if ($r['img'] === '') $r['img'] = '/assets/og-decotak.jpg';
if ($r['img'] !== '') $head .= '<meta property="og:image" content="' . sx(sabs($r['img'])) . '">';
$gsc = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) env('GSC_VERIFY', ''));
if ($gsc !== '' && strpos($tpl, 'name="google-site-verification"') === false) $head .= '<meta name="google-site-verification" content="' . sx($gsc) . '">';
$tpl = str_replace('</head>', $head . "\n</head>", $tpl);
if (count($r['ld'])) {
    $json = json_encode(count($r['ld']) > 1 ? $r['ld'] : $r['ld'][0], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
    $tpl = str_replace('<script type="application/ld+json" id="ldj"></script>', '<script type="application/ld+json" id="ldj">' . $json . '</script>', $tpl);
}
http_response_code($r['status']);
echo $tpl;
exit;
