<?php
/**
 * دکوتاک — توابع ورود کاتالوگ سرویس‌های خواب (هنگام include هیچ کاری انجام نمی‌دهد)
 * - notify.php: هنگام اولین باز شدن پنل توسط مدیر کل، کاتالوگ را یک‌بار «غیرفعال» وارد می‌کند (catAutoImport).
 * - import-catalog.php: همین توابع را برای پیش‌نمایش/اجرای دستی به کار می‌برد.
 */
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

/**
 * ورود خودکار و یک‌باره. فقط وقتی سایت از پنل ذخیره شده باشد (PR وجود داشته باشد) و پرچم CAT_V1 نباشد.
 * فقط موارد جدید (بر اساس slug) اضافه می‌شود و همه غیرفعال‌اند. خطا هرگز پنل را خراب نمی‌کند.
 */
function catAutoImport() {
    try {
        $cat = impLoadCatalog();
        if ($cat === null) return false;
        $res = dbTx(function (&$db) use ($cat) {
            if (!empty($db['CAT_V1'])) return 'done';
            $rep = impRun($db, $cat);
            if (!empty($rep['error'])) return 'wait';
            $db['CAT_V1'] = date('c');
            return 'ok';
        });
        return $res === 'ok';
    } catch (Throwable $e) {
        return false;
    }
}
