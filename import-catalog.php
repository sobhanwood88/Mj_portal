<?php
/**
 * دکوتاک — ورود گروهی کاتالوگ سرویس‌های خواب به پایگاه‌داده‌ی سایت (فقط برای مدیر کل)
 *
 * روش استفاده:
 *   ۱) در سایت با حساب «مدیر کل» وارد پنل (/dashboard) شوید.
 *   ۲) در همان مرورگر آدرس  https://decotak.com/import-catalog.php  را باز کنید.
 *   ۳) گزارش پیش‌نمایش را ببینید و دکمه‌ی «ورود محصولات و سرویس‌ها» را بزنید.
 *   ۴) از پنل مدیریت برای هر محصول: قیمت، موجودی و عکس را بگذارید و «فعال» کنید.
 *
 * ویژگی‌ها:
 *   - همه‌ی محصولات و سرویس‌ها «غیرفعال» وارد می‌شوند (تا وقتی فعال نکنید، در سایت و سایت‌مپ دیده نمی‌شوند).
 *   - چندبار اجرا کردن بی‌خطر است: هر مورد که قبلاً با همان اسلاگ وارد شده باشد دست نمی‌خورد (چیزی بازنویسی نمی‌شود).
 *   - شناسه‌ی محصول‌ها را خود سرور می‌دهد (بعد از بزرگ‌ترین شناسه‌ی موجود)، پس با محصولات فعلی قاطی نمی‌شود.
 *   - اگر سایت هنوز هیچ‌بار از پنل ذخیره نشده باشد (فقط داده‌ی نمونه)، کاری نمی‌کند و پیام می‌دهد.
 * داده‌ها: catalog/bedroom-sets.json — بعد از ورود موفق می‌توانید این فایل و catalog/ را از هاست پاک کنید.
 */
define('DT_SEO', 1);
ob_start();
require __DIR__ . '/notify.php';
while (ob_get_level() > 0) { ob_end_clean(); }
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

const IMPORT_FILE = __DIR__ . '/catalog/bedroom-sets.json';
const IMPORT_P_KEYS = ['id', 'slug', 'n', 'c', 'a', 'p', 's', 'days', 'on', 'img', 'd', 'dim', 'mat', 'col', 'st', 'sd', 'ft', 'dl', 'ps'];
const IMPORT_B_KEYS = ['id', 'slug', 'n', 'a', 'items', 'price', 'on', 'img', 'desc', 'dl', 'st', 'sd', 'fq', 'kw'];

function impDefaultCt() {
    return ['bed1' => 'تخت یک‌نفره', 'bed2' => 'تخت دونفره', 'vanity' => 'میز آرایش', 'mattress' => 'تشک', 'desk' => 'میز تحریر',
        'nightstand' => 'پاتختی', 'bedding' => 'روتختی و ملافه', 'wardrobe' => 'کمد و دراور', 'accessory' => 'لوازم جانبی'];
}
function impPick($rec, $keys) {
    $o = [];
    foreach ($keys as $k) { if (array_key_exists($k, $rec)) $o[$k] = $rec[$k]; }
    return $o;
}
function impLoadCatalog() {
    if (!is_file(IMPORT_FILE)) return null;
    $j = json_decode((string) @file_get_contents(IMPORT_FILE), true);
    if (!is_array($j) || !isset($j['products']) || !is_array($j['products']) || !isset($j['bundles']) || !is_array($j['bundles'])) return null;
    return $j;
}

/**
 * ورود به $db (با ارجاع). هیچ موردی را بازنویسی یا حذف نمی‌کند؛ فقط موارد جدید را اضافه می‌کند.
 * اگر سایت هنوز مقداردهی نشده باشد، $db را تغییر نمی‌دهد و ['error' => ...] برمی‌گرداند.
 */
function impRun(&$db, $cat) {
    $rep = ['addP' => [], 'skipP' => [], 'addB' => [], 'skipB' => [], 'ct' => [], 'warn' => []];
    if (!isset($db['PR']) || !is_array($db['PR'])) return ['error' => 'not_initialized'];
    $PR = array_values($db['PR']);
    $BU = (isset($db['BU']) && is_array($db['BU'])) ? array_values($db['BU']) : [];

    $slugP = [];
    $maxP = 0;
    foreach ($PR as $p) {
        if (!is_array($p) || !isset($p['id'])) continue;
        $maxP = max($maxP, (int) $p['id']);
        if (!empty($p['slug'])) $slugP[(string) $p['slug']] = (int) $p['id'];
    }
    $slugB = [];
    $maxB = 0;
    foreach ($BU as $b) {
        if (!is_array($b) || !isset($b['id'])) continue;
        $maxB = max($maxB, (int) $b['id']);
        if (!empty($b['slug'])) $slugB[(string) $b['slug']] = (int) $b['id'];
    }

    // دسته‌ها: اگر سایت دسته‌های سفارشی ندارد، از پیش‌فرض‌های خود برنامه شروع می‌کنیم تا چیزی گم نشود
    $def = impDefaultCt();
    $ct = (isset($db['CT']) && is_array($db['CT']) && $db['CT']) ? $db['CT'] : $def;
    $extra = (isset($cat['categories']) && is_array($cat['categories'])) ? $cat['categories'] : [];
    foreach ($extra as $k => $v) {
        if (!isset($ct[$k])) { $ct[$k] = (string) $v; $rep['ct'][] = (string) $k; }
    }

    foreach ($cat['products'] as $p) {
        if (!is_array($p) || empty($p['slug'])) continue;
        $slug = (string) $p['slug'];
        if (isset($slugP[$slug])) { $rep['skipP'][] = $slug; continue; }
        $rec = impPick($p, IMPORT_P_KEYS);
        $c = isset($rec['c']) ? (string) $rec['c'] : '';
        if ($c !== '' && !isset($ct[$c])) {
            $ct[$c] = isset($def[$c]) ? $def[$c] : $c;
            $rep['ct'][] = $c;
        }
        $maxP++;
        $rec['id'] = $maxP;
        $rec['on'] = 0; // همیشه غیرفعال وارد می‌شود
        $PR[] = $rec;
        $slugP[$slug] = $maxP;
        $rep['addP'][] = $slug;
    }

    foreach ($cat['bundles'] as $b) {
        if (!is_array($b) || empty($b['slug'])) continue;
        $slug = (string) $b['slug'];
        if (isset($slugB[$slug])) { $rep['skipB'][] = $slug; continue; }
        $ids = [];
        $missing = [];
        foreach ((isset($b['items']) && is_array($b['items']) ? $b['items'] : []) as $it) {
            if (isset($slugP[(string) $it])) $ids[] = $slugP[(string) $it]; else $missing[] = (string) $it;
        }
        if ($missing) { $rep['warn'][] = 'سرویس ' . $slug . ' ساخته نشد؛ این اقلام پیدا نشدند: ' . implode('، ', $missing); continue; }
        $rec = impPick($b, IMPORT_B_KEYS);
        $maxB++;
        $rec['id'] = $maxB;
        $rec['items'] = $ids;
        $rec['on'] = 0;
        $BU[] = $rec;
        $slugB[$slug] = $maxB;
        $rep['addB'][] = $slug;
    }

    $db['PR'] = $PR;
    $db['BU'] = $BU;
    $db['CT'] = $ct;
    return $rep;
}

// ---------- ثبت واقعی (POST از دکمه‌ی صفحه؛ با کوکی نشست مدیر و هدر X-DT) ----------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    requireStaff(['admin']);
    try {
        needStorage();
        $cat = impLoadCatalog();
        if ($cat === null) J(500, ['ok' => false, 'error' => 'catalog_missing']);
        $rep = dbTx(function (&$db) use ($cat) { return impRun($db, $cat); });
    } catch (NotifyError $e) {
        J(500, ['ok' => false, 'error' => $e->errCode, 'detail' => $e->detail]);
    }
    if (!empty($rep['error'])) J(409, ['ok' => false, 'error' => $rep['error']]);
    J(200, ['ok' => true, 'report' => $rep]);
}

// ---------- پیش‌نمایش (GET) ----------
header('Content-Type: text/html; charset=utf-8');
function ix($s) { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function ipage($body, $code = 200) {
    http_response_code($code);
    echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>ورود کاتالوگ | دکوتاک</title>'
        . '<style>body{font-family:Tahoma,sans-serif;max-width:760px;margin:30px auto;padding:0 16px;line-height:1.9;color:#222}button{font:inherit;padding:10px 22px;border:0;border-radius:10px;background:#0f766e;color:#fff;cursor:pointer}button[disabled]{opacity:.5}code{background:#f1f1f1;padding:1px 6px;border-radius:4px}li{margin:2px 0}.ok{color:#0a7a2f}.bad{color:#b00020}</style></head><body>'
        . $body . '</body></html>';
    exit;
}

$u = currentUser();
if (!$u || ($u['r'] ?? '') !== 'admin') {
    ipage('<h1>ورود کاتالوگ</h1><p class="bad">این صفحه فقط برای «مدیر کل» است. ابتدا از <a href="/dashboard">پنل مدیریت</a> با حساب مدیر کل وارد شوید، سپس همین آدرس را دوباره باز کنید.</p>', 403);
}
if (dataDir() === '') {
    ipage('<h1>ورود کاتالوگ</h1><p class="bad">پوشه‌ی ذخیره‌ی اطلاعات سایت پیدا نشد. تنظیم DATA_DIR را در config.php بررسی کنید.</p>', 500);
}
$cat = impLoadCatalog();
if ($cat === null) {
    ipage('<h1>ورود کاتالوگ</h1><p class="bad">فایل <code>catalog/bedroom-sets.json</code> روی هاست پیدا نشد یا خراب است.</p>', 500);
}
$db = dbLoad();
$sim = $db;
$rep = impRun($sim, $cat);
if (!empty($rep['error'])) {
    ipage('<h1>ورود کاتالوگ</h1><p class="bad">سایت هنوز با داده‌ی نمونه کار می‌کند. یک‌بار وارد پنل مدیریت شوید و هر تغییر کوچکی ذخیره کنید (مثلاً «بروزرسانی»)؛ بعد دوباره این صفحه را باز کنید تا محصولات فعلی شما پاک نشوند.</p>', 409);
}
$li = function ($arr) { $o = ''; foreach ($arr as $s) $o .= '<li><code>' . ix($s) . '</code></li>'; return $o !== '' ? '<ul>' . $o . '</ul>' : ''; };
$body = '<h1>ورود کاتالوگ سرویس‌های خواب</h1>'
    . '<p>محصولات و سرویس‌ها <b>غیرفعال</b> وارد می‌شوند و چیزی که از قبل در سایت دارید دست نمی‌خورد.</p>'
    . '<h2>پیش‌نمایش</h2><ul>'
    . '<li>محصول جدید: <b>' . count($rep['addP']) . '</b> (از قبل موجود و ردشده: ' . count($rep['skipP']) . ')</li>'
    . '<li>سرویس کامل جدید: <b>' . count($rep['addB']) . '</b> (از قبل موجود و ردشده: ' . count($rep['skipB']) . ')</li>'
    . '<li>دسته‌ی جدید: <b>' . count($rep['ct']) . '</b>' . ($rep['ct'] ? ' — ' . ix(implode('، ', $rep['ct'])) : '') . '</li></ul>';
if ($rep['warn']) $body .= '<p class="bad">' . ix(implode(' | ', $rep['warn'])) . '</p>';
if ($rep['addB']) $body .= '<details><summary>سرویس‌هایی که اضافه می‌شوند</summary>' . $li($rep['addB']) . '</details>';
if (!$rep['addP'] && !$rep['addB'] && !$rep['ct']) {
    $body .= '<p class="ok">همه‌چیز قبلاً وارد شده است؛ کاری برای انجام نیست. حالا از پنل مدیریت قیمت، موجودی و عکس را بگذارید و فعال کنید.</p>';
} else {
    $body .= '<p><button id="go">ورود محصولات و سرویس‌ها (غیرفعال)</button></p><pre id="out"></pre>'
        . '<script>document.getElementById("go").onclick=function(){var b=this;b.disabled=true;fetch("import-catalog.php",{method:"POST",credentials:"same-origin",headers:{"X-DT":"1"}}).then(function(r){return r.json()}).then(function(j){'
        . 'document.getElementById("out").textContent=j.ok?"انجام شد: "+j.report.addP.length+" محصول و "+j.report.addB.length+" سرویس اضافه شد. حالا از پنل مدیریت (بخش محصولات و سرویس‌ها) قیمت، موجودی و عکس را بگذارید و فعال کنید.":"ناموفق: "+(j.error||"")+(j.detail?" "+j.detail:"");'
        . '}).catch(function(){document.getElementById("out").textContent="ارتباط با سرور برقرار نشد";b.disabled=false})};</script>';
}
ipage($body);
