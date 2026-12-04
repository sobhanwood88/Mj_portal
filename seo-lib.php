<?php
/**
 * دکوتاک — توابع مشترک سئو (مجله، سایت‌مپ، فید)
 * این فایل مستقیم باز نمی‌شود؛ فقط blog.php و sitemap.php آن را فراخوانی می‌کنند.
 */
if (!defined('DECOTAK_SEO')) { http_response_code(403); exit; }

ini_set('display_errors', '0');

/* ---------- تنظیمات (همان config.php / decotak-config.php) ---------- */
function cfg($key, $default = '')
{
    static $CFG = null;
    if ($CFG === null) {
        $CFG = array();
        $files = array(dirname(__DIR__) . '/decotak-config.php', __DIR__ . '/config.php');
        foreach ($files as $f) {
            if (is_file($f)) {
                $c = include $f;
                if (is_array($c)) { $CFG = $c; break; }
            }
        }
    }
    return (isset($CFG[$key]) && $CFG[$key] !== '') ? $CFG[$key] : $default;
}

/* آدرس اصلی سایت بدون اسلش آخر. در config.php با کلید SITE_URL عوض می‌شود. */
function site_url()
{
    $u = trim((string)cfg('SITE_URL', 'https://decotak.com'));
    return rtrim($u, '/');
}

function h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function abs_url($u)
{
    $u = trim((string)$u);
    if ($u === '') return '';
    if (preg_match('~^https?://~i', $u)) return $u;
    return site_url() . '/' . ltrim($u, '/');
}

function json_ld($data)
{
    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
}

function read_json_file($name)
{
    $f = __DIR__ . '/' . $name;
    if (!is_file($f)) return null;
    $raw = file_get_contents($f);
    if ($raw === false) return null;
    // حذف BOM احتمالی
    if (substr($raw, 0, 3) === "\xEF\xBB\xBF") $raw = substr($raw, 3);
    $j = json_decode($raw, true);
    return is_array($j) ? $j : null;
}

function valid_date($d)
{
    return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
}

/* ---------- مقالات ---------- */
function article_path($slug)
{
    return '/blog/' . rawurlencode($slug);
}

function article_url($slug)
{
    return site_url() . article_path($slug);
}

/* فهرست مقالات منتشرشده، جدیدترین اول. ورودی: articles.json */
function load_articles($onlyPublished = true)
{
    $j = read_json_file('articles.json');
    if ($j === null) return array();
    $list = isset($j['articles']) && is_array($j['articles']) ? $j['articles'] : $j;
    $out = array();
    $seen = array();
    foreach ($list as $a) {
        if (!is_array($a)) continue;
        $slug = isset($a['slug']) ? trim((string)$a['slug']) : '';
        $title = isset($a['title']) ? trim((string)$a['title']) : '';
        if ($slug === '' || $title === '' || isset($seen[$slug])) continue;
        if (strpos($slug, '/') !== false) continue;
        $pub = !(isset($a['published']) && ($a['published'] === false || $a['published'] === 0 || $a['published'] === '0'));
        if ($onlyPublished && !$pub) continue;
        $date = (isset($a['date']) && valid_date($a['date'])) ? $a['date'] : gmdate('Y-m-d', (int)@filemtime(__DIR__ . '/articles.json'));
        $mod = (isset($a['modified']) && valid_date($a['modified'])) ? $a['modified'] : $date;
        if ($mod < $date) $mod = $date;
        $seen[$slug] = 1;
        $out[] = array(
            'slug'      => $slug,
            'title'     => $title,
            'excerpt'   => isset($a['excerpt']) ? trim((string)$a['excerpt']) : '',
            'body'      => isset($a['body']) ? (string)$a['body'] : '',
            'date'      => $date,
            'dateFa'    => isset($a['dateFa']) ? trim((string)$a['dateFa']) : '',
            'modified'  => $mod,
            'seoTitle'  => isset($a['seoTitle']) ? trim((string)$a['seoTitle']) : '',
            'seoDesc'   => isset($a['seoDesc']) ? trim((string)$a['seoDesc']) : '',
            'image'     => isset($a['image']) ? trim((string)$a['image']) : '',
            'published' => $pub,
        );
    }
    usort($out, function ($x, $y) {
        if ($x['date'] === $y['date']) return strcmp($y['modified'], $x['modified']);
        return strcmp($y['date'], $x['date']);
    });
    return $out;
}

/* ---------- تاریخ شمسی ---------- */
function persian_digits($s)
{
    return strtr((string)$s, array('0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
                                   '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹'));
}

function jalali_date($iso)
{
    if (!valid_date($iso)) return '';
    $gy = (int)substr($iso, 0, 4);
    $gm = (int)substr($iso, 5, 2);
    $gd = (int)substr($iso, 8, 2);
    $gdm = array(0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334);
    $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
    $days = 355666 + (365 * $gy) + (int)(($gy2 + 3) / 4) - (int)(($gy2 + 99) / 100)
          + (int)(($gy2 + 399) / 400) + $gd + $gdm[$gm - 1];
    $jy = -1595 + (33 * (int)($days / 12053));
    $days %= 12053;
    $jy += 4 * (int)($days / 1461);
    $days %= 1461;
    if ($days > 365) {
        $jy += (int)(($days - 1) / 365);
        $days = ($days - 1) % 365;
    }
    if ($days < 186) {
        $jm = 1 + (int)($days / 31);
        $jd = 1 + ($days % 31);
    } else {
        $jm = 7 + (int)(($days - 186) / 30);
        $jd = 1 + (($days - 186) % 30);
    }
    return persian_digits(sprintf('%04d/%02d/%02d', $jy, $jm, $jd));
}

function display_date($a)
{
    if (!empty($a['dateFa'])) return $a['dateFa'];
    return jalali_date($a['date']);
}

/* ---------- نمایش متن مقاله ----------
 * متن ساده با خط خالی بین پاراگراف‌ها. علامت‌های اختیاری:
 *   ## عنوان فرعی      ### عنوان کوچک‌تر     - مورد فهرست
 *   **پررنگ**   [متن لینک](/shop)   ![توضیح تصویر](/images/x.jpg)
 */
function inline_md($s)
{
    $s = h($s);
    $s = preg_replace('/\*\*(.+?)\*\*/us', '<strong>$1</strong>', $s);
    $s = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)\)/u', function ($m) {
        $u = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
        if (!preg_match('~^(https?://|/)~i', $u)) return $m[0];
        return '<img src="' . h($u) . '" alt="' . $m[1] . '" loading="lazy">';
    }, $s);
    $s = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/u', function ($m) {
        $u = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
        if (!preg_match('~^(https?://|/|#|mailto:)~i', $u)) return $m[0];
        $ext = preg_match('~^https?://~i', $u) ? ' rel="noopener"' : '';
        return '<a href="' . h($u) . '"' . $ext . '>' . $m[1] . '</a>';
    }, $s);
    return $s;
}

function render_body($text)
{
    $text = str_replace(array("\r\n", "\r"), "\n", (string)$text);
    $blocks = preg_split("/\n{2,}/", trim($text));
    $out = '';
    foreach ($blocks as $b) {
        $b = trim($b);
        if ($b === '') continue;
        $lines = explode("\n", $b);
        $isList = true;
        foreach ($lines as $l) {
            if (strpos(ltrim($l), '- ') !== 0) { $isList = false; break; }
        }
        if ($isList) {
            $out .= "<ul>\n";
            foreach ($lines as $l) $out .= '<li>' . inline_md(substr(ltrim($l), 2)) . "</li>\n";
            $out .= "</ul>\n";
            continue;
        }
        if (count($lines) === 1 && preg_match('/^(#{2,3})\s+(.+)$/u', $b, $m)) {
            $lvl = strlen($m[1]);
            $out .= '<h' . $lvl . '>' . inline_md($m[2]) . '</h' . $lvl . ">\n";
            continue;
        }
        $parts = array();
        foreach ($lines as $l) $parts[] = inline_md($l);
        $out .= '<p>' . implode('<br>', $parts) . "</p>\n";
    }
    return $out;
}

/* ---------- ارسال Last-Modified و پاسخ ۳۰۴ ---------- */
function send_lastmod($ts)
{
    $ts = (int)$ts;
    if ($ts <= 0) return;
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $ts) . ' GMT');
    if (isset($_SERVER['HTTP_IF_MODIFIED_SINCE'])) {
        $since = strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE']);
        if ($since !== false && $since >= $ts) {
            http_response_code(304);
            exit;
        }
    }
}
