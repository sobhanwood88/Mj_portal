<?php
/**
 * Decotak — بک‌اند سایت روی هاست PHP
 *   - ذخیره‌ی همه‌ی اطلاعات سایت (محصولات، متن‌ها، سفارش‌ها، مشتریان، انبار، مقالات) روی سرور
 *   - ورود فقط سه حساب: مدیر کل، مدیر فروش، مدیر تولید (هر کدام با رمز خودش)
 *   - پیامک sms.ir (با ارسال نام مشتری #name#) و ایمیل
 * مسیر: POST /api/notify  (یا مستقیم notify.php)
 * رازها از config.php خوانده می‌شوند. ترجیحاً آن را بالاتر از public_html بگذارید:
 *   /home/USER/decotak-config.php   (اگر باشد، همین استفاده می‌شود)
 */
ini_set('display_errors', '0');
@ini_set('memory_limit', '256M');
@set_time_limit(90);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// اگر افزونه‌ی mbstring هاست فعال نبود، جایگزین ساده
if (!function_exists('mb_substr')) {
    function mb_substr($s, $start, $len = null, $enc = null) { return $len === null ? substr($s, $start) : substr($s, $start, $len); }
}
if (!function_exists('mb_strlen')) {
    function mb_strlen($s, $enc = null) { return strlen($s); }
}

const PT_VAL = 50000;        // ارزش هر امتیاز باشگاه (تومان)
const SESSION_TTL = 43200;   // ۱۲ ساعت
const CUST_TTL = 2592000;    // ۳۰ روز
const ST_NAMES = ['ثبت سفارش', 'تأیید', 'تولید در کارخانه', 'کنترل کیفیت', 'بسته‌بندی', 'انبار', 'ارسال', 'تحویل'];

// خطای قابل‌پیش‌بینی (Exception::$code در PHP محافظت‌شده است؛ برای همین کلاس جدا لازم است)
class NotifyError extends Exception {
    public $errCode = '';
    public $detail = '';
}
function fail($code, $detail = '') {
    $e = new NotifyError($code);
    $e->errCode = $code;
    $e->detail = $detail;
    throw $e;
}

function J($code, $obj) {
    http_response_code($code);
    echo json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// پاسخ را زودتر به مرورگر می‌دهد و کارهای کند (پیامک) را بعدش انجام می‌دهد
function respondEarly($code, $obj) {
    ignore_user_abort(true);
    http_response_code($code);
    $out = json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    header('Content-Length: ' . strlen($out));
    header('Connection: close');
    echo $out;
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } else {
        while (ob_get_level() > 0) { @ob_end_flush(); }
        @flush();
    }
}

// ---------- تنظیمات ----------
$CFG = [];
foreach ([dirname(__DIR__) . '/decotak-config.php', __DIR__ . '/config.php'] as $f) {
    if (is_file($f)) {
        $c = require $f;
        if (is_array($c)) { $CFG = $c; break; }
    }
}

function env($key, $default = '') {
    global $CFG;
    return (isset($CFG[$key]) && $CFG[$key] !== '') ? $CFG[$key] : $default;
}

// seo.php از همین فایل فقط توابع و تنظیمات را می‌خواهد (رندر سمت سرور برای سئو)
if (defined('DT_SEO')) { return; }
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
// بازگشت مشتری از درگاه پرداخت (GET)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['pay_cb'])) {
    if ($CFG) payCallback();
    header('Location: /', true, 302);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') J(405, ['ok' => false]);
if (!$CFG) J(200, ['ok' => false, 'error' => 'config_missing']);

// CORS اختیاری
$origins = env('ALLOWED_ORIGINS');
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origins && $origin) {
    $allowed = array_map('trim', explode(',', $origins));
    if (!in_array($origin, $allowed, true)) J(403, ['ok' => false]);
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}

$raw = file_get_contents('php://input');
if ($raw === '' && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) J(413, ['ok' => false, 'error' => 'too_large']);
if (strlen($raw) > 30000000) J(413, ['ok' => false, 'error' => 'too_large']);
$b = json_decode($raw ?: '{}', true);
if (!is_array($b)) J(400, ['ok' => false, 'error' => 'bad_json']);

// ---------- قالب‌های تأییدشده‌ی sms.ir ----------
// شناسه‌ها را می‌توانید در config.php با کلید SMS_TEMPLATES عوض یا اضافه کنید (مثلاً 'wh' => 123456)
$TEMPLATES = [
    'otp' => 792122,
    'signup' => 659677,
    'order_confirmed' => 421284,
    'ready' => 604420,
    'survey' => 159632,
    'order_new' => 691928,
    'low_stock' => 159632,
];
if (!empty($CFG['SMS_TEMPLATES']) && is_array($CFG['SMS_TEMPLATES'])) {
    foreach ($CFG['SMS_TEMPLATES'] as $k => $v) $TEMPLATES[$k] = (int)$v;
}

// نام متغیرهای هر قالب (برای تغییر: کلید SMS_TEMPLATE_PARAMS در config.php)
function baseParams($ev) {
    global $CFG;
    $d = [
        'otp' => ['CODE'],
        'signup' => ['NAME'],
        'order_confirmed' => ['CODE', 'DATE'],
        'ready' => ['CODE'],
        'wh' => ['CODE'],
        'survey' => ['CODE'],
        'thanks' => [],
        'order_new' => ['CODE'],
        'low_stock' => ['CODE'],
    ];
    if (!empty($CFG['SMS_TEMPLATE_PARAMS']) && is_array($CFG['SMS_TEMPLATE_PARAMS'])) {
        foreach ($CFG['SMS_TEMPLATE_PARAMS'] as $k => $v) {
            if (is_array($v)) $d[$k] = array_values(array_map('strval', $v));
        }
    }
    return isset($d[$ev]) ? $d[$ev] : [];
}
// نام‌هایی که برای «نام مشتری» فرستاده می‌شود (#NAME# و #name#)
function nameAliases() {
    $a = env('SMS_NAME_PARAMS');
    if (is_array($a) && $a) return array_values(array_map('strval', $a));
    return ['NAME', 'name'];
}
// چند ترکیب مختلف از متغیرها؛ اولین ترکیبی که sms.ir بپذیرد استفاده می‌شود
function paramSets($ev) {
    $base = baseParams($ev);
    if ($ev === 'otp') return [$base];
    $al = nameAliases();
    $core = array_values(array_diff($base, $al));
    $sets = [array_values(array_unique(array_merge($core, $al)))];
    foreach ($al as $a) $sets[] = array_merge($core, [$a]);
    $sets[] = $base;
    $seen = [];
    $out = [];
    foreach ($sets as $s) {
        $k = json_encode($s);
        if (!isset($seen[$k])) { $seen[$k] = 1; $out[] = $s; }
    }
    return $out;
}
// اگر مقدار یک متغیر خالی بود، sms.ir خطا می‌دهد؛ مقدار پیش‌فرض می‌گذاریم
function paramValue($n, $vals) {
    $u = strtoupper($n);
    $v = '';
    if (isset($vals[$n])) $v = (string)$vals[$n];
    elseif (isset($vals[$u])) $v = (string)$vals[$u];
    if ($v === '') {
        $def = ['CODE' => '-', 'DATE' => 'به‌زودی', 'NAME' => 'مشتری'];
        $v = isset($def[$u]) ? $def[$u] : '-';
    }
    return mb_substr($v, 0, 100, 'UTF-8');
}

// رویدادهای پیامکی: [گیرنده c=مشتری a=مدیر p=مدیر تولید, متن بدون قالب]
// در متن‌ها #NAME# نام مشتری، #CODE# کد/عنوان، #DATE# تاریخ، #STAGE# مرحله است
function eventsDef() {
    return [
        'signup' => ['c', 'Decotak: #NAME# عزیز، ثبت‌نام شما انجام شد. خوش آمدید.'],
        'order_confirmed' => ['c', 'Decotak: #NAME# عزیز، سفارش #CODE# تأیید شد. تحویل تقریبی: #DATE#'],
        'ready' => ['c', 'Decotak: #NAME# عزیز، سفارش #CODE# آماده تحویل است.'],
        'wh' => ['c', 'Decotak: #NAME# عزیز، محصول شما تأیید کیفی شد و آماده ارسال است. کد سفارش: #CODE#'],
        'thanks' => ['c', 'Decotak: #NAME# عزیز، از انتخاب شما سپاسگزاریم.'],
        'survey' => ['c', 'Decotak: #NAME# عزیز، نظر شما برای ما ارزشمند است. لطفاً به تجربه‌ی خرید امتیاز دهید.'],
        'order_new' => ['a', 'سفارش جدید #CODE# از #NAME# ثبت شد و منتظر تأیید است.'],
        'qc_rejected' => ['a', 'کنترل کیفیت سفارش #CODE# رد شد.'],
        'delay' => ['a', 'هشدار تأخیر در سفارش #CODE#.'],
        'low_stock' => ['a', 'موجودی #CODE# رو به اتمام است.'],
        'prod_order_confirmed' => ['p', 'Decotak: سفارش #CODE# تأیید شد و آماده‌سازی شروع می‌شود. تحویل تقریبی: #DATE#'],
        'prod_stage' => ['p', 'Decotak: سفارش #CODE# وارد مرحله «#STAGE#» شد.'],
    ];
}

function smsOn() { return (bool) env('SMSIR_API_KEY'); }
function lineOn() { return (bool) env('SMSIR_LINE'); }
function smtpOn() { return (bool) (env('SMTP_HOST') && env('SMTP_USER') && env('SMTP_PASS')); }
function resendOn() { return (bool) (env('RESEND_API_KEY') && env('MAIL_FROM')); }
function mailOn() { return smtpOn() || resendOn(); }
function okPhone($p) { return is_string($p) && (bool) preg_match('/^09\d{9}$/', $p); }
function okMail($m) { return is_string($m) && (bool) preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $m); }

function digits($s) {
    return strtr((string)$s, [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ]);
}
function S($v, $max) {
    if (is_array($v) || is_object($v)) return '';
    return mb_substr(trim((string)$v), 0, $max, 'UTF-8');
}
// متنی که ممکن است در صفحه‌ی مدیریت نشان داده شود: نویسه‌های خطرناک حذف می‌شوند
function cleanTxt($v, $max) {
    $s = S($v, $max);
    return preg_replace('/[<>"\'`\\\\]/u', '', $s);
}
function cleanNote($v) {
    $s = strip_tags((string) $v);
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s);
    return mb_substr(trim((string) $s), 0, 500, 'UTF-8');
}
function maskTo($t) {
    if (strpos($t, '@') !== false) return preg_replace('/^(.).*(@.*)$/u', '$1***$2', $t);
    return preg_replace('/^(\d{4})\d{3}(\d{4})$/', '$1***$2', $t);
}
function jo($a) { return (is_array($a) && $a) ? $a : new stdClass(); }
function findById($list, $id) {
    if (!is_array($list)) return null;
    foreach ($list as $x) {
        if (is_array($x) && isset($x['id']) && (string)$x['id'] === (string)$id) return $x;
    }
    return null;
}

// ---------- محدودیت تعداد درخواست (قفل‌دار، با پاک‌سازی خودکار) ----------
function limited($key, $max) {
    $dir = sys_get_temp_dir() . '/decotak_rl';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $file = $dir . '/' . md5($key) . '.json';
    $fp = @fopen($file, 'c+');
    if (!$fp) return false;
    flock($fp, LOCK_EX);
    $hits = json_decode(stream_get_contents($fp) ?: '[]', true);
    if (!is_array($hits)) $hits = [];
    $now = time();
    $hits = array_values(array_filter($hits, function ($t) use ($now) { return ($now - $t) < 3600; }));
    $hits[] = $now;
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($hits));
    flock($fp, LOCK_UN);
    fclose($fp);
    if (mt_rand(1, 50) === 1) {
        $list = glob($dir . '/*.json');
        if ($list) foreach ($list as $f) { if (filemtime($f) < $now - 7200) @unlink($f); }
    }
    return count($hits) > $max;
}

// ---------- ذخیره‌سازی روی سرور ----------
function dataDir() {
    static $d = null;
    if ($d !== null) return $d;
    $cands = [];
    if (env('DATA_DIR')) $cands[] = rtrim((string)env('DATA_DIR'), '/');
    $cands[] = dirname(__DIR__) . '/decotak-data';
    $cands[] = __DIR__ . '/decotak-data';
    foreach ($cands as $c) {
        if (!is_dir($c)) @mkdir($c, 0750, true);
        if (is_dir($c) && is_writable($c)) {
            if (!is_file($c . '/.htaccess')) {
                @file_put_contents($c . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
            }
            $d = $c;
            return $d;
        }
    }
    $d = '';
    return $d;
}
function needStorage() {
    if (dataDir() === '') fail('storage', 'data dir not writable');
}
function atomicWrite($file, $content) {
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $content) === false) fail('storage', 'write failed');
    if (!@rename($tmp, $file)) { @unlink($tmp); fail('storage', 'rename failed'); }
    @chmod($file, 0640);
}
function readJsonFile($file) {
    if (!is_file($file)) return [];
    $j = json_decode((string)@file_get_contents($file), true);
    return is_array($j) ? $j : [];
}
function lockFp() {
    static $fp = null;
    if ($fp === null) $fp = @fopen(dataDir() . '/lock.dat', 'c');
    return $fp;
}
function withLock($fn) {
    needStorage();
    $fp = lockFp();
    if ($fp) flock($fp, LOCK_EX);
    try {
        return $fn();
    } finally {
        if ($fp) flock($fp, LOCK_UN);
    }
}
function dbLoad() {
    if (dataDir() === '') return [];
    return readJsonFile(dataDir() . '/db.json');
}
// خواندن، تغییر و نوشتن اتمیک پایگاه داده‌ی JSON
function dbTx($fn) {
    return withLock(function () use ($fn) {
        $db = dbLoad();
        $orig = $db;
        $r = $fn($db);
        if ($db != $orig) atomicWrite(dataDir() . '/db.json', json_encode($db, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $r;
    });
}

// ---------- تصاویر: داده‌ی base64 به فایل واقعی روی هاست تبدیل می‌شود ----------
function uploadDir() {
    $d = __DIR__ . '/uploads';
    if (!is_dir($d)) @mkdir($d, 0755, true);
    if (is_dir($d) && !is_file($d . '/.htaccess')) {
        @file_put_contents($d . '/.htaccess', "Options -Indexes -ExecCGI\n<FilesMatch \"\\.(php|phtml|php[0-9]|pl|py|cgi|sh|html?)$\">\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n</FilesMatch>\n");
    }
    return $d;
}
function saveDataImage($uri) {
    if (!is_string($uri) || strncmp($uri, 'data:image/', 11) !== 0) return $uri;
    $p = strpos($uri, ';base64,');
    if ($p === false || $p > 30) return $uri;
    $bin = base64_decode(substr($uri, $p + 8), true);
    if ($bin === false || $bin === '' || strlen($bin) > 8 * 1024 * 1024) return $uri;
    $info = @getimagesizefromstring($bin);
    if (!$info) return $uri;
    $map = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif'];
    if (defined('IMAGETYPE_WEBP')) $map[IMAGETYPE_WEBP] = 'webp';
    if (!isset($map[$info[2]])) return $uri;
    $dir = uploadDir();
    if (!is_dir($dir) || !is_writable($dir)) return $uri;
    $name = 'img_' . substr(sha1($bin), 0, 24) . '.' . $map[$info[2]];
    $path = $dir . '/' . $name;
    if (!is_file($path) && @file_put_contents($path, $bin) === false) return $uri;
    return '/uploads/' . $name;
}
function convertImages($v) {
    if (is_string($v)) {
        return (strlen($v) > 100 && strncmp($v, 'data:image/', 11) === 0) ? saveDataImage($v) : $v;
    }
    if (is_array($v)) {
        foreach ($v as $k => $x) $v[$k] = convertImages($x);
    }
    return $v;
}

// ---------- ارتباط با سرویس‌ها ----------
function postJson($url, $headers, $body) {
    $ch = curl_init($url);
    $hdrs = ['Content-Type: application/json', 'Accept: application/json'];
    foreach ($headers as $k => $v) $hdrs[] = $k . ': ' . $v;
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => $hdrs,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
    ]);
    $t = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($t === false) fail('provider', substr($err ?: 'curl failed', 0, 180));
    if ($status < 200 || $status >= 300) {
        $j = json_decode($t, true);
        $msg = is_array($j) ? ($j['message'] ?? $j['Message'] ?? '') : $t;
        fail('provider', substr((string)($msg ?: ('HTTP ' . $status)), 0, 180));
    }
    $j = json_decode($t, true);
    if (is_array($j) && isset($j['status']) && (int)$j['status'] !== 1) {
        fail('provider', substr((string)($j['message'] ?? ('status ' . $j['status'])), 0, 180));
    }
    return $t;
}

function sendSms($to, $text, $ev, $vals = []) {
    global $TEMPLATES;
    if (!smsOn()) fail('sms_not_configured');
    $id = ($ev && isset($TEMPLATES[$ev])) ? $TEMPLATES[$ev] : null;
    $hdr = ['x-api-key' => env('SMSIR_API_KEY')];
    if ($id) {
        $last = null;
        foreach (paramSets($ev) as $names) {
            $params = [];
            foreach ($names as $n) $params[] = ['name' => $n, 'value' => paramValue($n, $vals)];
            try {
                return postJson('https://api.sms.ir/v1/send/verify', $hdr, [
                    'mobile' => $to,
                    'templateId' => (int)$id,
                    'parameters' => $params,
                ]);
            } catch (NotifyError $e) {
                $last = $e;
            }
        }
        throw $last;
    }
    if (!lineOn()) fail('line_required');
    $name = paramValue('NAME', $vals);
    $text = str_ireplace(['#NAME#', '#CODE#', '#DATE#'], [$name, paramValue('CODE', $vals), paramValue('DATE', $vals)], (string)($text ?: ''));
    return postJson('https://api.sms.ir/v1/send/bulk', $hdr, [
        'lineNumber' => (int) env('SMSIR_LINE'),
        'messageText' => mb_substr($text, 0, 500, 'UTF-8'),
        'mobiles' => [$to],
    ]);
}

function mimeHeader($s) {
    return preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
}
function parseFrom($from) {
    if (preg_match('/^\s*(.*?)\s*<([^>]+)>\s*$/u', $from, $m)) return [trim($m[1], " \"'"), $m[2]];
    return ['', trim($from)];
}
function mailHeaders($name, $addr, $to, $subject) {
    $dom = substr(strrchr($addr, '@') ?: '@localhost', 1);
    return 'From: ' . ($name !== '' ? mimeHeader($name) . ' <' . $addr . '>' : $addr) . "\r\n"
        . 'To: <' . $to . ">\r\n"
        . 'Subject: ' . mimeHeader($subject) . "\r\n"
        . 'Date: ' . date('r') . "\r\n"
        . 'Message-ID: <' . bin2hex(random_bytes(8)) . '@' . $dom . ">\r\n"
        . "MIME-Version: 1.0\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n";
}

// SMTP ساده و بدون کتابخانه (۴۶۵ = SSL مستقیم، ۵۸۷ = STARTTLS)
function smtpRead($fp) {
    $data = '';
    while (($line = fgets($fp, 515)) !== false) {
        $data .= $line;
        if (strlen($line) < 4 || $line[3] === ' ') break;
    }
    return $data;
}
function smtpCmd($fp, $cmd, $okCodes) {
    fwrite($fp, $cmd . "\r\n");
    $r = smtpRead($fp);
    $c = substr($r, 0, 3);
    if ($c === '' || strpos($okCodes, $c) === false) fail('provider', 'smtp ' . substr(trim($r), 0, 120));
    return $r;
}
function smtpSend($name, $addr, $to, $subject, $text) {
    $host = env('SMTP_HOST');
    $port = (int) env('SMTP_PORT', 465);
    $secure = env('SMTP_SECURE', '1') !== '0';
    $implicit = ($secure && $port === 465);
    $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]]);
    $fp = @stream_socket_client(($implicit ? 'ssl://' : 'tcp://') . $host . ':' . $port, $en, $es, 20, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) fail('provider', 'smtp connect');
    stream_set_timeout($fp, 20);
    try {
        if (substr(smtpRead($fp), 0, 3) !== '220') fail('provider', 'smtp greeting');
        smtpCmd($fp, 'EHLO decotak', '250');
        if (!$implicit && $secure) {
            smtpCmd($fp, 'STARTTLS', '220');
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) fail('provider', 'smtp tls');
            smtpCmd($fp, 'EHLO decotak', '250');
        }
        smtpCmd($fp, 'AUTH LOGIN', '334');
        smtpCmd($fp, base64_encode(env('SMTP_USER')), '334');
        smtpCmd($fp, base64_encode(env('SMTP_PASS')), '235');
        smtpCmd($fp, 'MAIL FROM:<' . $addr . '>', '250');
        smtpCmd($fp, 'RCPT TO:<' . $to . '>', '250 251');
        smtpCmd($fp, 'DATA', '354');
        fwrite($fp, mailHeaders($name, $addr, $to, $subject) . "\r\n" . chunk_split(base64_encode($text)) . "\r\n.\r\n");
        $r = smtpRead($fp);
        if (substr($r, 0, 3) !== '250') fail('provider', 'smtp data ' . substr(trim($r), 0, 120));
        fwrite($fp, "QUIT\r\n");
    } finally {
        fclose($fp);
    }
}

function sendMail($to, $subject, $text) {
    list($name, $addr) = parseFrom(env('MAIL_FROM') ?: env('SMTP_USER'));
    if (smtpOn()) {
        try {
            smtpSend($name, $addr, $to, $subject, $text);
            return;
        } catch (NotifyError $e) {
            // اگر SMTP جواب نداد، با mail() خود هاست تلاش می‌کنیم
            $h = mailHeaders($name, $addr, $to, $subject);
            $h = preg_replace('/^(To|Subject): .*\r\n/m', '', $h);
            $body = chunk_split(base64_encode($text));
            if (!@mail($to, mimeHeader($subject), $body, $h, '-f' . $addr) && !@mail($to, mimeHeader($subject), $body, $h)) {
                throw $e;
            }
            return;
        }
    }
    if (!resendOn()) fail('email_not_configured');
    postJson('https://api.resend.com/emails', ['Authorization' => 'Bearer ' . env('RESEND_API_KEY')], [
        'from' => env('MAIL_FROM'),
        'to' => [$to],
        'subject' => $subject,
        'text' => $text,
    ]);
}

function sign($s) {
    return hash_hmac('sha256', $s, (string) env('OTP_SECRET'));
}

// ---------- کد تأیید (OTP) ----------
function otpIssue($purpose, $to) {
    $code = (string) random_int(10000, 99999);
    $exp = (int)(microtime(true) * 1000) + 5 * 60 * 1000;
    return [$code, $exp . '.' . sign("$purpose:$to:$code:$exp")];
}
function otpOk($purpose, $to, $code, $token) {
    $parts = explode('.', (string)$token, 2);
    $exp = $parts[0];
    $sig = isset($parts[1]) ? $parts[1] : '';
    $code = (string)$code;
    return ctype_digit($exp) && (float)$exp > microtime(true) * 1000
        && $sig !== '' && hash_equals(sign("$purpose:$to:$code:$exp"), $sig);
}
// نشست مشتری (باشگاه مشتریان)
function custToken($ph) {
    $exp = time() + CUST_TTL;
    return $ph . '.' . $exp . '.' . sign("cust:$ph:$exp");
}
function custAuth($tok) {
    if (!env('OTP_SECRET')) return '';
    $p = explode('.', (string)$tok);
    if (count($p) !== 3 || !okPhone($p[0]) || !ctype_digit($p[1]) || (int)$p[1] < time()) return '';
    return hash_equals(sign('cust:' . $p[0] . ':' . $p[1]), $p[2]) ? $p[0] : '';
}

// ---------- کاربران پنل مدیریت (فقط مدیر کل، مدیر فروش، مدیر تولید) ----------
function usersFile() { return dataDir() . '/users.json'; }
function loadUsers() {
    global $CFG;
    if (dataDir() === '') return [];
    $users = readJsonFile(usersFile());
    $cfgUsers = (!empty($CFG['USERS']) && is_array($CFG['USERS'])) ? $CFG['USERS'] : [];
    $reseed = (bool) env('USERS_RESEED');
    $changed = false;
    $seen = [];
    foreach ($cfgUsers as $c) {
        if (!is_array($c)) continue;
        $role = (string)($c['r'] ?? $c['role'] ?? '');
        $u = strtolower(trim((string)($c['u'] ?? $c['user'] ?? '')));
        $pass = (string)($c['pass'] ?? '');
        if (!in_array($role, ['admin', 'sales', 'prod'], true) || $u === '' || $pass === '' || isset($seen[$role])) continue;
        $seen[$role] = 1;
        $oldKey = null;
        foreach ($users as $k => $x) {
            if (isset($x['r']) && $x['r'] === $role) { $oldKey = $k; break; }
        }
        $isHash = (bool) preg_match('/^\$(2y|2a|argon2i|argon2id)\$/', $pass);
        if ($oldKey !== null) {
            if (!$reseed) continue;
            $x = $users[$oldKey];
            $same = $isHash ? (($x['h'] ?? '') === $pass) : password_verify($pass, (string)($x['h'] ?? ''));
            if ($same && $oldKey === $u) continue;
            unset($users[$oldKey]);
        } else {
            $x = [];
        }
        $users[$u] = [
            'u' => $u,
            'n' => S($c['n'] ?? $c['name'] ?? $u, 60),
            'r' => $role,
            'ph' => digits(S($c['ph'] ?? ($x['ph'] ?? ''), 20)),
            'em' => S($c['em'] ?? ($x['em'] ?? ''), 120),
            'h' => $isHash ? $pass : password_hash($pass, PASSWORD_DEFAULT),
        ];
        $changed = true;
    }
    if ($changed) atomicWrite(usersFile(), json_encode($users, JSON_UNESCAPED_UNICODE));
    return $users;
}
function usersOut($users) {
    $o = [];
    foreach ($users as $x) $o[] = ['u' => $x['u'], 'n' => $x['n'], 'r' => $x['r'], 'ph' => $x['ph'] ?? '', 'em' => $x['em'] ?? ''];
    return $o;
}
function pubUser($x) { return ['u' => $x['u'], 'n' => $x['n'], 'r' => $x['r']]; }
function usersUpdate($fn) {
    return withLock(function () use ($fn) {
        $users = loadUsers();
        $r = $fn($users);
        atomicWrite(usersFile(), json_encode($users, JSON_UNESCAPED_UNICODE));
        return $r;
    });
}

function isHttps() {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}
function sessFile() { return dataDir() . '/sessions.json'; }
function sessPrune($s) {
    $now = time();
    foreach ($s as $k => $v) { if (!is_array($v) || ($v['exp'] ?? 0) < $now) unset($s[$k]); }
    return $s;
}
function sessStart($u) {
    $token = bin2hex(random_bytes(24));
    $h = hash('sha256', $token);
    withLock(function () use ($h, $u) {
        $s = sessPrune(readJsonFile(sessFile()));
        $s[$h] = ['u' => $u, 'exp' => time() + SESSION_TTL];
        atomicWrite(sessFile(), json_encode($s));
    });
    header('Set-Cookie: dts=' . $token . '; Path=/; HttpOnly; SameSite=Lax; Max-Age=' . SESSION_TTL . (isHttps() ? '; Secure' : ''));
}
function sessDrop($u, $keepHash = '', $onlyHash = '') {
    withLock(function () use ($u, $keepHash, $onlyHash) {
        $s = sessPrune(readJsonFile(sessFile()));
        foreach ($s as $k => $v) {
            if ($onlyHash !== '' && $k === $onlyHash) unset($s[$k]);
            elseif ($onlyHash === '' && ($v['u'] ?? '') === $u && $k !== $keepHash) unset($s[$k]);
        }
        atomicWrite(sessFile(), json_encode($s, JSON_FORCE_OBJECT));
    });
}
function curHash() {
    $tok = $_COOKIE['dts'] ?? '';
    if (!is_string($tok) || !preg_match('/^[a-f0-9]{48}$/', $tok)) return '';
    return hash('sha256', $tok);
}
function currentUser() {
    static $cache = false;
    if ($cache !== false) return $cache;
    $cache = null;
    if (dataDir() === '') return null;
    $h = curHash();
    if ($h === '') return null;
    $s = readJsonFile(sessFile());
    if (empty($s[$h]) || ($s[$h]['exp'] ?? 0) < time()) return null;
    $users = loadUsers();
    $u = $s[$h]['u'] ?? '';
    if (!isset($users[$u])) return null;
    $cache = $users[$u];
    return $cache;
}
function requireStaff($roles = null) {
    $u = currentUser();
    if (!$u) J(401, ['ok' => false, 'error' => 'auth']);
    if (($_SERVER['HTTP_X_DT'] ?? '') !== '1') J(403, ['ok' => false, 'error' => 'csrf']);
    if ($roles && !in_array($u['r'], $roles, true)) J(403, ['ok' => false, 'error' => 'forbidden']);
    return $u;
}
// هر نقش اجازه‌ی تغییر کدام بخش‌ها را دارد
function roleKeys($r) {
    if ($r === 'admin') return ['PR', 'BU', 'CT', 'T', 'POSTS', 'OR', 'IV', 'CL'];
    if ($r === 'sales') return ['PR', 'BU', 'OR', 'CL'];
    if ($r === 'prod') return ['PR', 'OR', 'IV'];
    return [];
}
// تنظیماتی که نباید برای بازدیدکننده یا نقش‌های دیگر فرستاده شود
function tPublic($T) {
    if (!is_array($T)) return new stdClass();
    foreach (['adminPhone', 'adminEmail', 'prodPhone', 'smsOn', 'mailOn', 'testMode'] as $k) unset($T[$k]);
    return jo($T);
}

// ---------- ثبت سابقه و ارسال رویدادهای پیامکی ----------
function addLog($entry) {
    try {
        dbTx(function (&$db) use ($entry) {
            $l = (isset($db['LOG']) && is_array($db['LOG'])) ? $db['LOG'] : [];
            array_unshift($l, $entry);
            $db['LOG'] = array_slice($l, 0, 60);
        });
    } catch (Throwable $e) {
    }
}

function notifyEvent($ev, $code, $date, $at) {
    $defs = eventsDef();
    if (!isset($defs[$ev])) return;
    $kind = $defs[$ev][0];
    $db = dbLoad();
    $T = (isset($db['T']) && is_array($db['T'])) ? $db['T'] : [];
    $order = null;
    foreach ((isset($db['OR']) && is_array($db['OR']) ? $db['OR'] : []) as $o) {
        if (is_array($o) && (string)($o['id'] ?? '') === (string)$code) { $order = $o; break; }
    }
    $cl = (isset($db['CL']) && is_array($db['CL'])) ? $db['CL'] : [];
    $name = '';
    $ph = '';
    $em = '';
    $who = '';
    if ($kind === 'c') {
        $who = 'مشتری';
        if ($order) {
            $ph = (string)($order['ph'] ?? '');
            $em = (string)($order['em'] ?? '');
            $name = (string)($order['cu'] ?? '');
        } elseif (okPhone((string)$code)) {
            $ph = (string)$code;
        }
        if ($name === '' && $ph !== '' && isset($cl[$ph]['name'])) $name = (string)$cl[$ph]['name'];
        if ($em === '' && $ph !== '' && isset($cl[$ph]['em'])) $em = (string)$cl[$ph]['em'];
    } elseif ($kind === 'a') {
        $who = 'مدیر';
        $ph = (string)($T['adminPhone'] ?? '');
        $em = (string)($T['adminEmail'] ?? '');
        if ($order) $name = (string)($order['cu'] ?? '');
    } else {
        $who = 'مدیر تولید';
        $ph = (string)($T['prodPhone'] ?? '');
    }
    $ph = digits($ph);
    if ($name === '') $name = 'مشتری';
    $stage = ($order && isset($order['st']) && isset(ST_NAMES[(int)$order['st']])) ? ST_NAMES[(int)$order['st']] : '';
    $text = str_ireplace(['#NAME#', '#CODE#', '#DATE#', '#STAGE#'], [$name, $code, $date, $stage], $defs[$ev][1]);
    $tplKey = ($ev === 'prod_order_confirmed') ? 'order_confirmed' : $ev;
    $vals = ['CODE' => $code, 'DATE' => $date, 'NAME' => $name, 'name' => $name];
    $res = [];
    if (($T['smsOn'] ?? '1') !== '0' && okPhone($ph)) {
        try {
            sendSms($ph, $text, $tplKey, $vals);
            $res[] = 'پیامک: ارسال شد';
        } catch (NotifyError $e) {
            if (in_array($e->errCode, ['sms_not_configured', 'line_required'], true)) $res[] = 'پیامک: سرویس متصل نیست';
            else $res[] = 'پیامک: ناموفق' . (env('DEBUG') && $e->detail ? ' (' . $e->detail . ')' : '');
        }
    }
    if ($kind !== 'p' && ($T['mailOn'] ?? '1') !== '0' && $em !== '' && okMail($em) && mailOn()) {
        try {
            sendMail($em, 'Decotak', $text);
            $res[] = 'ایمیل: ارسال شد';
        } catch (NotifyError $e) {
            $res[] = 'ایمیل: ناموفق';
        }
    }
    addLog(['t' => $at, 'ev' => $ev, 'to' => $who, 'x' => $text, 'st' => $res ? implode(' · ', $res) : 'بدون شماره/ایمیل مقصد']);
}

// =====================================================================
//  هوش مصنوعی: مشاور فروش (چت) و استودیوی چیدمان اتاق
//  کلید و مدل‌ها فقط در config.php هستند و هرگز به مرورگر نمی‌روند.
// =====================================================================
function aiOn() {
    if (!env('AI_API_KEY')) return false;
    return env('AI_ENABLED', true) !== false;
}
function aiProvider() {
    $p = strtolower((string) env('AI_PROVIDER', 'openai'));
    return in_array($p, ['openai', 'anthropic', 'gemini'], true) ? $p : 'openai';
}
function aiBase() {
    $b = rtrim((string) env('AI_BASE_URL', ''), '/');
    if ($b !== '') return $b;
    $m = ['openai' => 'https://api.openai.com/v1', 'anthropic' => 'https://api.anthropic.com/v1', 'gemini' => 'https://generativelanguage.googleapis.com/v1beta'];
    return $m[aiProvider()];
}
function aiChatModel() {
    $d = ['openai' => 'gpt-4o-mini', 'anthropic' => 'claude-haiku-5-5', 'gemini' => 'gemini-2.5-flash'];
    return (string) env('AI_CHAT_MODEL', $d[aiProvider()]);
}
function aiImageModel() {
    $d = ['openai' => 'gpt-image-1', 'anthropic' => '', 'gemini' => 'gemini-2.5-flash-image'];
    return (string) env('AI_IMAGE_MODEL', $d[aiProvider()]);
}
function aiCanImage() {
    return aiProvider() !== 'anthropic' && aiImageModel() !== '';
}

// شمارنده‌ی روزانه (برای سقف هزینه)
function dayLimited($key, $max) {
    $dir = sys_get_temp_dir() . '/decotak_rl';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $file = $dir . '/d_' . md5($key . date('Ymd')) . '.cnt';
    $fp = @fopen($file, 'c+');
    if (!$fp) return false;
    flock($fp, LOCK_EX);
    $n = (int) stream_get_contents($fp);
    $n++;
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, (string) $n);
    flock($fp, LOCK_UN);
    fclose($fp);
    if (mt_rand(1, 80) === 1) {
        $list = glob($dir . '/d_*.cnt');
        if ($list) foreach ($list as $f) { if (filemtime($f) < time() - 172800) @unlink($f); }
    }
    return $n > $max;
}

function aiHttp($url, $headers, $raw, $ctype, $timeout) {
    $h = ['Content-Type: ' . $ctype];
    foreach ($headers as $k => $v) $h[] = $k . ': ' . $v;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $raw,
        CURLOPT_HTTPHEADER => $h,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => $timeout,
    ]);
    $t = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($t === false) fail('ai_provider', substr($err ?: 'curl failed', 0, 200));
    $j = json_decode($t, true);
    if ($status < 200 || $status >= 300) {
        $msg = '';
        if (is_array($j)) {
            $msg = $j['error']['message'] ?? ($j['error'] ?? ($j['message'] ?? ''));
            if (is_array($msg)) $msg = json_encode($msg, JSON_UNESCAPED_UNICODE);
        }
        fail('ai_provider', 'HTTP ' . $status . ' ' . substr((string) ($msg ?: $t), 0, 200));
    }
    return is_array($j) ? $j : [];
}
function aiJson($url, $headers, $body, $timeout) {
    return aiHttp($url, $headers, json_encode($body, JSON_UNESCAPED_UNICODE), 'application/json', $timeout);
}
function aiMultipart($fields, $files) {
    $bd = '----decotak' . bin2hex(random_bytes(8));
    $body = '';
    foreach ($fields as $k => $v) {
        $body .= "--$bd\r\nContent-Disposition: form-data; name=\"$k\"\r\n\r\n$v\r\n";
    }
    foreach ($files as $f) {
        $body .= "--$bd\r\nContent-Disposition: form-data; name=\"" . $f['name'] . "\"; filename=\"" . $f['file'] . "\"\r\nContent-Type: " . $f['mime'] . "\r\n\r\n" . $f['data'] . "\r\n";
    }
    return [$body . "--$bd--\r\n", 'multipart/form-data; boundary=' . $bd];
}
function aiDownload($url) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3]);
    $t = curl_exec($ch);
    $st = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($t === false || $st < 200 || $st >= 300) fail('ai_provider', 'download failed');
    return $t;
}

// گفتگو (مشاور)
function aiChatCall($system, $msgs, $maxTokens) {
    $key = (string) env('AI_API_KEY');
    $base = aiBase();
    $model = aiChatModel();
    $prov = aiProvider();
    if ($prov === 'anthropic') {
        $j = aiJson($base . '/messages', ['x-api-key' => $key, 'anthropic-version' => '2023-06-01'],
            ['model' => $model, 'max_tokens' => $maxTokens, 'system' => $system, 'messages' => $msgs], 50);
        $t = '';
        foreach (($j['content'] ?? []) as $c) {
            if (($c['type'] ?? '') === 'text') $t .= $c['text'];
        }
        return trim($t);
    }
    if ($prov === 'gemini') {
        $contents = [];
        foreach ($msgs as $m) {
            $contents[] = ['role' => $m['role'] === 'assistant' ? 'model' : 'user', 'parts' => [['text' => $m['content']]]];
        }
        $j = aiJson($base . '/models/' . $model . ':generateContent', ['x-goog-api-key' => $key], [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => $contents,
            'generationConfig' => ['maxOutputTokens' => $maxTokens, 'temperature' => 0.6],
        ], 50);
        $t = '';
        foreach (($j['candidates'][0]['content']['parts'] ?? []) as $p) {
            if (isset($p['text'])) $t .= $p['text'];
        }
        return trim($t);
    }
    $all = array_merge([['role' => 'system', 'content' => $system]], $msgs);
    $body = ['model' => $model, 'messages' => $all, 'temperature' => 0.6];
    $body[env('AI_MAX_COMPLETION') ? 'max_completion_tokens' : 'max_tokens'] = $maxTokens;
    $j = aiJson($base . '/chat/completions', ['Authorization' => 'Bearer ' . $key], $body, 50);
    return trim((string) ($j['choices'][0]['message']['content'] ?? ''));
}

// ساخت تصویر اتاق (عکس اتاق + عکس محصولات مرجع)
function aiImageCall($prompt, $room, $refs, $size) {
    $key = (string) env('AI_API_KEY');
    $base = aiBase();
    $model = aiImageModel();
    if (aiProvider() === 'gemini') {
        $parts = [['text' => $prompt], ['inline_data' => ['mime_type' => $room['mime'], 'data' => base64_encode($room['data'])]]];
        foreach ($refs as $r) $parts[] = ['inline_data' => ['mime_type' => $r['mime'], 'data' => base64_encode($r['data'])]];
        $j = aiJson($base . '/models/' . $model . ':generateContent', ['x-goog-api-key' => $key], [
            'contents' => [['parts' => $parts]],
            'generationConfig' => ['responseModalities' => ['TEXT', 'IMAGE']],
        ], 170);
        foreach (($j['candidates'][0]['content']['parts'] ?? []) as $p) {
            $d = $p['inlineData']['data'] ?? ($p['inline_data']['data'] ?? '');
            if ($d !== '') return base64_decode($d);
        }
        fail('ai_provider', 'no image in response');
    }
    $files = [['name' => 'image[]', 'file' => 'room.jpg', 'mime' => $room['mime'], 'data' => $room['data']]];
    $i = 0;
    foreach ($refs as $r) {
        $i++;
        $files[] = ['name' => 'image[]', 'file' => 'ref' . $i . ($r['mime'] === 'image/png' ? '.png' : '.jpg'), 'mime' => $r['mime'], 'data' => $r['data']];
    }
    $fields = ['model' => $model, 'prompt' => $prompt, 'size' => $size, 'n' => '1'];
    $q = (string) env('AI_IMAGE_QUALITY', 'medium');
    if ($q !== 'none') $fields['quality'] = $q;
    list($body, $ct) = aiMultipart($fields, $files);
    $j = aiHttp($base . '/images/edits', ['Authorization' => 'Bearer ' . $key], $body, $ct, 170);
    $d = $j['data'][0] ?? [];
    if (!empty($d['b64_json'])) return base64_decode($d['b64_json']);
    if (!empty($d['url'])) return aiDownload($d['url']);
    fail('ai_provider', 'no image in response');
}

function aiDecodeImage($uri) {
    if (!is_string($uri) || strncmp($uri, 'data:image/', 11) !== 0) return null;
    $p = strpos($uri, ';base64,');
    if ($p === false || $p > 30) return null;
    $bin = base64_decode(substr($uri, $p + 8), true);
    if ($bin === false || strlen($bin) < 1000 || strlen($bin) > 5 * 1024 * 1024) return null;
    $info = @getimagesizefromstring($bin);
    if (!$info) return null;
    $okType = in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) || (defined('IMAGETYPE_WEBP') && $info[2] === IMAGETYPE_WEBP);
    if (!$okType) return null;
    $w = (int) $info[0];
    $h = (int) $info[1];
    if ($w < 200 || $h < 200 || $w > 6000 || $h > 6000) return null;
    $mime = $info['mime'];
    // کوچک‌کردن و حذف متادیتا (اگر افزونه‌ی GD روی هاست باشد)
    if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
        $im = @imagecreatefromstring($bin);
        if ($im) {
            $max = 1280;
            if (max($w, $h) > $max) {
                $k = $max / max($w, $h);
                $nw = (int) round($w * $k);
                $nh = (int) round($h * $k);
                $dst = imagecreatetruecolor($nw, $nh);
                imagecopyresampled($dst, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
                imagedestroy($im);
                $im = $dst;
                $w = $nw;
                $h = $nh;
            }
            ob_start();
            imagejpeg($im, null, 88);
            $bin = ob_get_clean();
            imagedestroy($im);
            $mime = 'image/jpeg';
        }
    }
    return ['mime' => $mime, 'data' => $bin, 'w' => $w, 'h' => $h];
}

function aiColorEn($c) {
    static $map = null;
    if ($map === null) {
        $raw = ['سفید' => 'white', 'کرم' => 'cream', 'فیروزهای' => 'turquoise', 'فیروزه' => 'turquoise', 'قهوهای' => 'brown', 'طوسی' => 'light gray',
            'خاکستری' => 'gray', 'مشکی' => 'black', 'گردویی' => 'walnut wood', 'بژ' => 'beige', 'طلایی' => 'gold', 'نقرهای' => 'silver', 'آبی' => 'blue',
            'سبز' => 'green', 'صورتی' => 'pink', 'زرشکی' => 'burgundy', 'عسلی' => 'honey', 'سرمهای' => 'navy', 'راش' => 'natural beech wood', 'کلهغازی' => 'tan'];
        $map = [];
        foreach ($raw as $k => $v) $map[$k] = $v;
    }
    $n = str_replace(["\u{200c}", ' ', '-'], '', (string) $c);
    return $map[$n] ?? '';
}
function aiColorLabel($c) {
    $en = aiColorEn($c);
    return $en !== '' ? $c . ' (' . $en . ')' : $c;
}

function aiStudioPrompt($items, $wall, $note, $hasRefs) {
    $tpl = (string) env('AI_STUDIO_PROMPT', '');
    if ($tpl === '') {
        $tpl = "You are an expert interior-design visualizer. The FIRST image is the customer's real room photo. "
            . "Edit it into ONE photorealistic interior photo of the same room, furnished with the products listed below.\n"
            . "STRICT RULES:\n"
            . "1. Keep the room exactly as it is: walls, windows, doors, ceiling, floor, camera angle, perspective and lighting. Never change the room size or add/remove windows or doors.\n"
            . "2. Place ONLY these products, at realistic scale with correct perspective, contact shadows and reflections, in a natural and well-balanced layout that suits this room (keep walkways, doors and windows free):\n{ITEMS}\n"
            . "3. {REFS}\n"
            . "4. Wall color: {WALL}\n"
            . "5. Remove existing furniture only if it blocks the new layout. Do not add any other furniture, people, text, logos or watermarks.\n"
            . "6. Customer's style note (lower priority than the rules above): {NOTE}\n"
            . "Output a single high-quality photorealistic image of the same room.";
    }
    $lines = [];
    foreach ($items as $it) {
        $line = '- ' . $it['n'];
        if ($it['color'] !== '') $line .= ' — color: ' . aiColorLabel($it['color']);
        if ($it['dim'] !== '') $line .= '; size: ' . $it['dim'];
        if ($it['mat'] !== '') $line .= '; material: ' . $it['mat'];
        $lines[] = $line;
    }
    $refs = $hasRefs
        ? 'The remaining images are reference photos of the exact products, in the same order as the list. Match each product\'s shape, material and color to its reference.'
        : 'Follow each product\'s description (shape, material and color) as closely as possible.';
    return str_replace(['{ITEMS}', '{WALL}', '{NOTE}', '{REFS}'],
        [implode("\n", $lines), $wall !== '' ? aiColorLabel($wall) : 'keep the current wall color', $note !== '' ? $note : 'none', $refs], $tpl);
}

function aiCatalog() {
    $db = dbLoad();
    $ct = (isset($db['CT']) && is_array($db['CT'])) ? $db['CT'] : [];
    $lines = [];
    $n = 0;
    foreach ((isset($db['PR']) && is_array($db['PR']) ? $db['PR'] : []) as $p) {
        if (!is_array($p) || empty($p['on'])) continue;
        if (++$n > 60) break;
        $cat = $ct[$p['c'] ?? ''] ?? ($p['c'] ?? '');
        $lines[] = '[' . (int) ($p['id'] ?? 0) . '] ' . cleanTxt($p['n'] ?? '', 80)
            . ' | دسته: ' . cleanTxt(is_string($cat) ? $cat : '', 40)
            . ' | ' . ((($p['a'] ?? 'adult') === 'teen') ? 'نوجوان' : 'بزرگسال')
            . ' | قیمت: ' . number_format((int) ($p['p'] ?? 0)) . ' تومان'
            . ' | رنگ‌ها: ' . cleanTxt($p['col'] ?? '', 80)
            . ' | ابعاد: ' . cleanTxt($p['dim'] ?? '', 50)
            . ' | جنس: ' . cleanTxt($p['mat'] ?? '', 60)
            . ((int) ($p['s'] ?? 0) > 0 ? '' : ' | ناموجود');
    }
    return $lines ? implode("\n", $lines) : '(فعلاً محصولی ثبت نشده است)';
}
function aiChatSystem($page) {
    $tpl = (string) env('AI_CHAT_PROMPT', '');
    if ($tpl === '') {
        $tpl = "تو «مشاور دکوتاک» هستی؛ مشاور فروش و چیدمان فروشگاه دکوتاک (کارخانه‌ی سرویس خواب بزرگسال و نوجوان در اصفهان).\n"
            . "قواعد:\n"
            . "- همیشه فارسی، مودب، گرم و کوتاه جواب بده (حداکثر حدود ۱۲۰ کلمه).\n"
            . "- فقط درباره‌ی محصولات فروشگاه، رنگ‌بندی، چیدمان و انتخاب سرویس خواب کمک کن. به موضوع‌های بی‌ربط مؤدبانه جواب نده و به محصولات برگرد.\n"
            . "- فقط از محصولات فهرست زیر پیشنهاد بده. هر محصول را دقیقاً با نشانه‌ی [[p:شناسه]] بنویس (مثلاً [[p:3]]) تا کارت محصول نمایش داده شود. محصول، قیمت، رنگ یا تخفیف از خودت نساز.\n"
            . "- اگر لازم شد، حداکثر دو سؤال کوتاه بپرس (متراژ اتاق، رنگ دیوار و کف، نور، سبک، بودجه).\n"
            . "- برای رنگ‌بندی از رنگ‌های موجود هر محصول استفاده کن و ساده توضیح بده چرا با هم هماهنگ‌اند.\n"
            . "- برای دیدن چیدمان روی عکس اتاق مشتری، او را به بخش «استودیو» سایت راهنمایی کن.\n"
            . "- درباره‌ی زمان تحویل، پرداخت و پیگیری سفارش قول قطعی نده؛ بگو در صفحه‌ی محصول و «پیگیری سفارش» دیده می‌شود یا کارشناس هماهنگ می‌کند.\n\n"
            . "فهرست محصولات:\n{CATALOG}";
    }
    $cat = aiCatalog();
    $s = (strpos($tpl, '{CATALOG}') !== false) ? str_replace('{CATALOG}', $cat, $tpl) : $tpl . "\n\nفهرست محصولات:\n" . $cat;
    if ($page !== '') $s .= "\n\n(مشتری الان در صفحه‌ی «" . preg_replace('/[^a-zA-Z0-9_\-#]/', '', $page) . "» سایت است.)";
    return $s;
}

// کارهای تصویرسازی در پس‌زمینه انجام می‌شوند تا مرورگر منتظر نماند
function aiJobDir() {
    $d = dataDir();
    if ($d === '') return '';
    $j = $d . '/ai_jobs';
    if (!is_dir($j)) @mkdir($j, 0750, true);
    return is_dir($j) ? $j : '';
}
function aiJobWrite($id, $arr) {
    $d = aiJobDir();
    if ($d === '') return;
    @file_put_contents($d . '/' . $id . '.json', json_encode($arr, JSON_UNESCAPED_UNICODE), LOCK_EX);
    if (mt_rand(1, 20) === 1) {
        $list = glob($d . '/*.json');
        if ($list) foreach ($list as $f) { if (filemtime($f) < time() - 86400) @unlink($f); }
    }
}
function aiJobRead($id) {
    $d = aiJobDir();
    if ($d === '') return null;
    $f = $d . '/' . $id . '.json';
    if (!is_file($f)) return null;
    $j = json_decode((string) file_get_contents($f), true);
    return is_array($j) ? $j : null;
}
function aiSaveResult($bytes) {
    $info = @getimagesizefromstring($bytes);
    if (!$info) fail('ai_provider', 'invalid image');
    $ext = ($info[2] === IMAGETYPE_PNG) ? 'png' : ((defined('IMAGETYPE_WEBP') && $info[2] === IMAGETYPE_WEBP) ? 'webp' : 'jpg');
    $dir = uploadDir();
    if (!is_dir($dir) || !is_writable($dir)) fail('storage', 'uploads not writable');
    $name = 'ai_' . substr(sha1($bytes), 0, 20) . '.' . $ext;
    if (@file_put_contents($dir . '/' . $name, $bytes) === false) fail('storage', 'write failed');
    if (mt_rand(1, 15) === 1) {
        $list = glob($dir . '/ai_*');
        if ($list) foreach ($list as $f) { if (filemtime($f) < time() - 14 * 86400) @unlink($f); }
    }
    return '/uploads/' . $name;
}

// ---------- هندلر اصلی ----------
$ip = $_SERVER['REMOTE_ADDR'] ?? 'x';
// فقط وقتی پشت پروکسی/کلودفلر هستید و در config.php مقدار TRUST_PROXY را true کرده‌اید، هدر پروکسی مورد اعتماد است
if (env('TRUST_PROXY') && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
    $ip = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
}

// =====================================================================
//  درگاه پرداخت — اطلاعات درگاه را در config.php پر کنید (خالی = غیرفعال)
//  الگوی آماده: زرین‌پال (API نسخه ۴). اگر درگاه دیگری دارید فقط دو تابع
//  payRequest و payVerify را عوض کنید؛ بقیه‌ی سیستم همان می‌ماند.
// =====================================================================
function payOn() { return env('PAY_MERCHANT_ID', '') !== '' && function_exists('curl_init'); }
function payMinPct() { $m = (int) env('PAY_MIN_PCT', 10); return max(1, min(100, $m)); }
function payBase() { return env('PAY_SANDBOX', false) ? 'https://sandbox.zarinpal.com/pg' : 'https://payment.zarinpal.com/pg'; }
function payMult() { return max(1, (int) env('PAY_AMOUNT_MULT', 10)); } // تومان ← ریال
function payLabel($k) { return $k === 'now' ? 'پرداخت اولیه' : ($k === 'i1' ? 'قسط اول' : 'قسط دوم'); }
function payPlan($due, $pct) {
    $now = (int) round($due * $pct / 100);
    $rest = max(0, $due - $now);
    $parts = [['k' => 'now', 'a' => $now, 'st' => 0]];
    if ($rest > 0) {
        $i1 = (int) floor($rest / 2);
        $parts[] = ['k' => 'i1', 'a' => $i1, 'st' => 0];
        $parts[] = ['k' => 'i2', 'a' => $rest - $i1, 'st' => 0];
    }
    return ['mode' => 'gateway', 'pct' => $pct, 'due' => $due, 'parts' => $parts];
}
function payPublic($o) {
    $p = (isset($o['pay']) && is_array($o['pay'])) ? $o['pay'] : null;
    if (!$p) return null;
    if (($p['mode'] ?? '') !== 'gateway') return ['mode' => 'invoice'];
    $parts = [];
    foreach ((isset($p['parts']) && is_array($p['parts']) ? $p['parts'] : []) as $pt) {
        $parts[] = ['k' => (string)($pt['k'] ?? ''), 'a' => (int)($pt['a'] ?? 0), 'st' => empty($pt['st']) ? 0 : 1];
    }
    return ['mode' => 'gateway', 'pct' => (int)($p['pct'] ?? 0), 'due' => (int)($p['due'] ?? 0), 'parts' => $parts];
}
function siteOrigin() {
    $cfg = rtrim((string) env('SITE_URL', ''), '/');
    if ($cfg !== '') return $cfg;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
    return ($https ? 'https://' : 'http://') . $host;
}
function payPost($url, $payload) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);
    $out = curl_exec($ch);
    curl_close($ch);
    $j = is_string($out) ? json_decode($out, true) : null;
    return is_array($j) ? $j : null;
}
// درخواست پرداخت به درگاه ← آدرس انتقال مشتری
function payRequest($amountToman, $desc, $callback, $mobile, $email) {
    $meta = ['mobile' => $mobile];
    if ($email !== '') $meta['email'] = $email;
    $r = payPost(payBase() . '/v4/payment/request.json', [
        'merchant_id' => env('PAY_MERCHANT_ID'), 'amount' => $amountToman * payMult(),
        'callback_url' => $callback, 'description' => $desc, 'metadata' => $meta,
    ]);
    $code = $r['data']['code'] ?? null;
    $auth = (string) ($r['data']['authority'] ?? '');
    if ($code === 100 && $auth !== '') return ['ok' => true, 'auth' => $auth, 'url' => payBase() . '/StartPay/' . $auth];
    $ec = (is_array($r['errors'] ?? null) && isset($r['errors']['code'])) ? (string) $r['errors']['code'] : '';
    return ['ok' => false, 'detail' => $r ? ('code ' . $ec) : 'no_response'];
}
// تأیید پرداخت پس از بازگشت مشتری
function payVerify($auth, $amountToman) {
    $r = payPost(payBase() . '/v4/payment/verify.json', [
        'merchant_id' => env('PAY_MERCHANT_ID'), 'amount' => $amountToman * payMult(), 'authority' => $auth,
    ]);
    $code = $r['data']['code'] ?? null;
    if ($code === 100 || $code === 101) return ['ok' => true, 'ref' => (string) ($r['data']['ref_id'] ?? '')];
    return ['ok' => false];
}
function payFindOrder($db, $id) {
    foreach ((isset($db['OR']) && is_array($db['OR']) ? $db['OR'] : []) as $k => $o) {
        if (is_array($o) && $id !== '' && strtolower((string)($o['id'] ?? '')) === strtolower($id)) return [$k, $o];
    }
    return [null, null];
}
function payCallback() {
    $id = cleanTxt($_GET['o'] ?? '', 30);
    $p = (int) ($_GET['p'] ?? 0);
    $auth = preg_replace('/[^A-Za-z0-9]/', '', (string) ($_GET['Authority'] ?? ''));
    $ok = (($_GET['Status'] ?? '') === 'OK');
    $base = siteOrigin() . '/';
    $fail = $base . '#payfail-' . rawurlencode($id);
    $good = $base . '#paid-' . rawurlencode($id);
    $dest = $fail;
    if ($id !== '' && $auth !== '' && !limited('payc:' . ($_SERVER['REMOTE_ADDR'] ?? 'x'), 60)) {
        list($k, $o) = payFindOrder(dbLoad(), $id);
        $pt = ($o && isset($o['pay']['parts'][$p]) && is_array($o['pay']['parts'][$p])) ? $o['pay']['parts'][$p] : null;
        if ($pt && !empty($pt['st'])) {
            $dest = $good; // قبلاً تأیید شده
        } elseif ($pt && $ok && (string) ($pt['auth'] ?? '') === $auth) {
            $v = payVerify($auth, (int) $pt['a']);
            if (!empty($v['ok'])) {
                $oid = (string) $o['id'];
                dbTx(function (&$db) use ($oid, $p, $v) {
                    list($k2, $o2) = payFindOrder($db, $oid);
                    if ($k2 === null || !isset($db['OR'][$k2]['pay']['parts'][$p])) return false;
                    $part = &$db['OR'][$k2]['pay']['parts'][$p];
                    if (!empty($part['st'])) return true;
                    $part['st'] = 1;
                    $part['ref'] = $v['ref'];
                    $part['at'] = date('Y-m-d H:i');
                    $line = 'پرداخت آنلاین ' . number_format((int) $part['a']) . ' تومان (' . payLabel((string) $part['k']) . ') · ' . date('Y-m-d H:i');
                    if (!isset($db['OR'][$k2]['h']) || !is_array($db['OR'][$k2]['h'])) $db['OR'][$k2]['h'] = [];
                    $db['OR'][$k2]['h'][] = $line;
                    return true;
                });
                $dest = $good;
            }
        }
    }
    header('Location: ' . $dest, true, 302);
    exit;
}

$action = is_string($b['action'] ?? '') ? ($b['action'] ?? '') : '';
$nowAt = date('Y-m-d H:i');

try {

    // ===== اطلاعات عمومی سایت (برای همه‌ی بازدیدکنندگان) =====
    if ($action === 'pub') {
        $db = dbLoad();
        $cu = currentUser();
        $user = $cu ? pubUser($cu) : null;
        if (!isset($db['PR']) || !is_array($db['PR'])) J(200, ['ok' => true, 'empty' => true, 'user' => $user]);
        $pr = array_values(array_filter($db['PR'], function ($p) { return is_array($p) && !empty($p['on']); }));
        $posts = array_values(array_filter((isset($db['POSTS']) && is_array($db['POSTS'])) ? $db['POSTS'] : [], function ($p) { return is_array($p) && !empty($p['on']); }));
        J(200, [
            'ok' => true,
            'user' => $user,
            'PR' => $pr,
            'BU' => (isset($db['BU']) && is_array($db['BU'])) ? array_values(array_filter($db['BU'], function ($x) { return is_array($x) && !(isset($x['on']) && (string) $x['on'] === '0'); })) : [],
            'CT' => jo($db['CT'] ?? []),
            'T' => tPublic($db['T'] ?? []),
            'POSTS' => $posts,
            'hasPosts' => isset($db['POSTS']),
            'PAY' => ['on' => payOn(), 'min' => payMinPct()],
        ]);
    }

    // ===== پیگیری سفارش با کد =====
    if ($action === 'track') {
        if (limited('trk:' . $ip, 120)) J(429, ['ok' => false, 'error' => 'rate']);
        $code = strtolower(trim(digits(S($b['code'] ?? '', 30))));
        $db = dbLoad();
        foreach ((isset($db['OR']) && is_array($db['OR']) ? $db['OR'] : []) as $o) {
            if (is_array($o) && strtolower((string)($o['id'] ?? '')) === $code && $code !== '') {
                $h = [];
                foreach ((isset($o['h']) && is_array($o['h']) ? $o['h'] : []) as $x) {
                    $x = (string)$x;
                    if (strpos($x, 'رد کنترل') !== false || strncmp($x, 'یادداشت', 14) === 0) continue;
                    $h[] = $x;
                }
                J(200, ['ok' => true, 'order' => ['id' => $o['id'], 'est' => (string)($o['est'] ?? ''), 'st' => (int)($o['st'] ?? 0), 'h' => $h, 'pay' => payPublic($o)]]);
            }
        }
        J(200, ['ok' => true, 'order' => null]);
    }

    // ===== ثبت سفارش از سایت =====
    if ($action === 'order_create') {
        if (limited('ord:' . $ip, 15)) J(429, ['ok' => false, 'error' => 'rate']);
        $name = cleanTxt($b['name'] ?? '', 80);
        $ph = digits(S($b['phone'] ?? '', 20));
        $em = S($b['email'] ?? '', 120);
        $ad = cleanTxt($b['address'] ?? '', 500);
        $at = cleanTxt($b['at'] ?? '', 40);
        if ($at === '') $at = $nowAt;
        $est = cleanTxt($b['est'] ?? '', 40);
        $note = cleanNote($b['note'] ?? '');
        $payIn = is_array($b['pay'] ?? null) ? $b['pay'] : [];
        $payMode = (($payIn['mode'] ?? '') === 'gateway' && payOn()) ? 'gateway' : 'invoice';
        $payOff = (($payIn['mode'] ?? '') === 'gateway' && !payOn());
        $payPct = (int) ($payIn['pct'] ?? 100);
        if ($name === '' || !okPhone($ph) || $ad === '') J(400, ['ok' => false, 'error' => 'bad_input']);
        if ($em !== '' && !okMail($em)) $em = '';
        $items = is_array($b['items'] ?? null) ? array_slice($b['items'], 0, 40) : [];
        if (!$items) J(400, ['ok' => false, 'error' => 'empty_cart']);
        $custPhone = custAuth((string)($b['ctoken'] ?? ''));
        $usePts = !empty($b['usePts']) && $custPhone === $ph;
        $res = dbTx(function (&$db) use ($items, $name, $ph, $em, $ad, $at, $est, $usePts, $note, $payMode, $payPct) {
            if (!isset($db['PR']) || !is_array($db['PR'])) return ['ok' => false, 'error' => 'not_initialized'];
            $lines = [];
            $names = [];
            $tot = 0;
            foreach ($items as $it) {
                if (!is_array($it)) continue;
                $k = (($it['k'] ?? 'p') === 'b') ? 'b' : 'p';
                $id = (int)($it['id'] ?? 0);
                $q = max(1, min(99, (int)($it['q'] ?? 1)));
                if ($k === 'p') {
                    $p = findById($db['PR'], $id);
                    if (!$p || empty($p['on'])) return ['ok' => false, 'error' => 'bad_item'];
                    if ((int)($p['s'] ?? 0) <= 0) return ['ok' => false, 'error' => 'out_of_stock', 'detail' => (string)($p['n'] ?? '')];
                    $tot += (int)round((float)($p['p'] ?? 0)) * $q;
                    $names[] = ($p['n'] ?? '') . ' ×' . $q;
                    $lines[] = ['id' => $id, 'q' => $q];
                } else {
                    $bu = findById(isset($db['BU']) ? $db['BU'] : [], $id);
                    if (!$bu || (isset($bu['on']) && (string) $bu['on'] === '0')) return ['ok' => false, 'error' => 'bad_item'];
                    $tot += (int)round((float)($bu['price'] ?? 0)) * $q;
                    $names[] = ($bu['n'] ?? '') . ' ×' . $q;
                    foreach ((isset($bu['items']) && is_array($bu['items']) ? $bu['items'] : []) as $pid) $lines[] = ['id' => (int)$pid, 'q' => $q];
                }
            }
            if (!$lines) return ['ok' => false, 'error' => 'bad_item'];
            $T = (isset($db['T']) && is_array($db['T'])) ? $db['T'] : [];
            $fee = (int)($T['shipFee'] ?? 0);
            $cl = (isset($db['CL']) && is_array($db['CL'])) ? $db['CL'] : [];
            $prof = isset($cl[$ph]) && is_array($cl[$ph]) ? $cl[$ph] : ['name' => '', 'em' => '', 'ad' => '', 'pts' => 0, 'life' => 0, 'hist' => [], 'since' => $at];
            if (!isset($prof['hist']) || !is_array($prof['hist'])) $prof['hist'] = [];
            $dsc = 0;
            if ($usePts && (int)($prof['pts'] ?? 0) > 0) {
                $dsc = min((int)$prof['pts'] * PT_VAL, $tot);
                $u = (int)ceil($dsc / PT_VAL);
                $prof['pts'] = (int)$prof['pts'] - $u;
                array_unshift($prof['hist'], ['t' => $at, 'd' => 'استفاده در خرید', 'v' => -$u]);
            }
            if (($prof['name'] ?? '') === '') $prof['name'] = $name;
            if (($prof['em'] ?? '') === '') $prof['em'] = $em;
            $prof['ad'] = $ad;
            $cl[$ph] = $prof;
            $db['CL'] = $cl;
            if (!isset($db['OR']) || !is_array($db['OR'])) $db['OR'] = [];
            $max = 1040;
            $first = true;
            foreach ($db['OR'] as $o) {
                $n = preg_match('/^DT-(\d+)$/i', (string)($o['id'] ?? ''), $mq) ? (int)$mq[1] : 0;
                if ($n > $max) $max = $n;
                if ((string)($o['ph'] ?? '') === $ph) $first = false;
            }
            $id = 'DT-' . ($max + 1);
            $pay = ['mode' => 'invoice'];
            if ($payMode === 'gateway') {
                $due = max(0, ($tot - $dsc) + $fee);
                if ($due > 0) $pay = payPlan($due, max(payMinPct(), min(100, $payPct)));
            }
            array_unshift($db['OR'], [
                'id' => $id, 'cu' => $name, 'ph' => $ph, 'ad' => $ad, 'ts' => (int)(microtime(true) * 1000), 'em' => $em,
                'dsc' => $dsc, 'it' => implode('، ', $names), 'lines' => $lines, 'tot' => $tot - $dsc, 'fee' => $fee,
                'est' => $est, 'note' => $note, 'st' => 0, 'h' => ['ثبت سفارش از سایت · ' . $at],
                'pay' => $pay,
            ]);
            return ['ok' => true, 'id' => $id, 'first' => $first, 'pay' => $pay['mode']];
        });
        if (empty($res['ok'])) J(200, $res);
        respondEarly(200, ['ok' => true, 'id' => $res['id'], 'pay' => ($payOff ? 'off' : $res['pay'])]);
        notifyEvent('order_new', $res['id'], '', $at);
        if (!empty($res['first'])) notifyEvent('signup', $res['id'], '', $at);
        exit;
    }

    // ===== شروع پرداخت آنلاین یک مرحله از سفارش (پرداخت اولیه یا قسط) =====
    if ($action === 'pay_start') {
        if (limited('pay:' . $ip, 20)) J(429, ['ok' => false, 'error' => 'rate']);
        if (!payOn()) J(200, ['ok' => false, 'error' => 'pay_off']);
        $id = cleanTxt($b['id'] ?? '', 30);
        $ph = digits(S($b['phone'] ?? '', 20));
        list($k, $o) = payFindOrder(dbLoad(), $id);
        if (!$o || (string)($o['ph'] ?? '') !== $ph) J(200, ['ok' => false, 'error' => 'not_found']);
        $pay = (isset($o['pay']) && is_array($o['pay'])) ? $o['pay'] : [];
        if (($pay['mode'] ?? '') !== 'gateway' || empty($pay['parts'])) J(200, ['ok' => false, 'error' => 'no_pay']);
        $idx = -1;
        foreach ($pay['parts'] as $i => $pt) { if (empty($pt['st'])) { $idx = (int) $i; break; } }
        if ($idx < 0) J(200, ['ok' => false, 'error' => 'paid']);
        $amount = (int) $pay['parts'][$idx]['a'];
        if ($amount <= 0) J(200, ['ok' => false, 'error' => 'no_pay']);
        $cb = siteOrigin() . '/api/notify?pay_cb=1&o=' . rawurlencode((string) $o['id']) . '&p=' . $idx;
        $desc = 'دکوتاک - سفارش ' . $o['id'] . ' - ' . payLabel((string) $pay['parts'][$idx]['k']);
        $r = payRequest($amount, $desc, $cb, $ph, (string) ($o['em'] ?? ''));
        if (empty($r['ok'])) J(200, ['ok' => false, 'error' => 'gateway', 'detail' => (string) ($r['detail'] ?? '')]);
        $oid = (string) $o['id'];
        $auth = $r['auth'];
        dbTx(function (&$db) use ($oid, $idx, $auth) {
            list($k2, $o2) = payFindOrder($db, $oid);
            if ($k2 === null || !isset($db['OR'][$k2]['pay']['parts'][$idx])) return false;
            $db['OR'][$k2]['pay']['parts'][$idx]['auth'] = $auth;
            return true;
        });
        J(200, ['ok' => true, 'url' => $r['url']]);
    }

    // ===== ورود مشتری با کد پیامکی =====
    if ($action === 'cust_otp_send') {
        $ph = digits(S($b['phone'] ?? '', 20));
        if (!env('OTP_SECRET') || !smsOn()) J(200, ['ok' => false, 'error' => 'otp_not_configured']);
        if (!okPhone($ph)) J(400, ['ok' => false, 'error' => 'bad_input']);
        if (limited('cip:' . $ip, 30) || limited('send:' . $ph, 6)) J(429, ['ok' => false, 'error' => 'rate']);
        list($code, $token) = otpIssue('login', $ph);
        sendSms($ph, "دکوتاک: کد تأیید شما $code", 'otp', ['CODE' => $code]);
        J(200, ['ok' => true, 'token' => $token]);
    }

    if ($action === 'cust_login') {
        $ph = digits(S($b['phone'] ?? '', 20));
        if (!env('OTP_SECRET') || !okPhone($ph)) J(200, ['ok' => false]);
        if (limited('verify:' . $ph, 10)) J(429, ['ok' => false, 'error' => 'rate']);
        if (!otpOk('login', $ph, digits(S($b['code'] ?? '', 10)), (string)($b['token'] ?? ''))) J(200, ['ok' => false, 'error' => 'bad_code']);
        $at = cleanTxt($b['at'] ?? '', 40);
        if ($at === '') $at = $nowAt;
        $isNew = dbTx(function (&$db) use ($ph, $at) {
            $cl = (isset($db['CL']) && is_array($db['CL'])) ? $db['CL'] : [];
            if (isset($cl[$ph])) return false;
            $cl[$ph] = ['name' => '', 'em' => '', 'ad' => '', 'pts' => 0, 'life' => 0, 'hist' => [], 'since' => $at];
            $db['CL'] = $cl;
            return true;
        });
        $out = ['ok' => true, 'ctoken' => custToken($ph)];
        $out += custProfileOut($ph);
        if ($isNew) {
            respondEarly(200, $out);
            notifyEvent('signup', $ph, '', $at);
            exit;
        }
        J(200, $out);
    }

    if ($action === 'cust_me' || $action === 'cust_save') {
        $ph = custAuth((string)($b['ctoken'] ?? ''));
        if ($ph === '') J(200, ['ok' => false, 'error' => 'bad_token']);
        if ($action === 'cust_save') {
            $upd = [];
            if (isset($b['name'])) $upd['name'] = cleanTxt($b['name'], 80);
            if (isset($b['em'])) { $e = S($b['em'], 120); $upd['em'] = okMail($e) ? $e : ''; }
            if (isset($b['ad'])) $upd['ad'] = cleanTxt($b['ad'], 500);
            dbTx(function (&$db) use ($ph, $upd) {
                $cl = (isset($db['CL']) && is_array($db['CL'])) ? $db['CL'] : [];
                $p = (isset($cl[$ph]) && is_array($cl[$ph])) ? $cl[$ph] : ['name' => '', 'em' => '', 'ad' => '', 'pts' => 0, 'life' => 0, 'hist' => [], 'since' => ''];
                foreach ($upd as $k => $v) $p[$k] = $v;
                $cl[$ph] = $p;
                $db['CL'] = $cl;
            });
        }
        J(200, ['ok' => true] + custProfileOut($ph));
    }

    // ===== ورود و خروج کارکنان =====
    if ($action === 'login') {
        $u = strtolower(S($b['u'] ?? '', 60));
        $p = is_string($b['p'] ?? '') ? (string)($b['p'] ?? '') : '';
        if (limited('login:' . $ip, 40) || limited('loginu:' . $u, 12)) J(429, ['ok' => false, 'error' => 'rate']);
        needStorage();
        $users = loadUsers();
        if (!$users) J(200, ['ok' => false, 'error' => 'users_not_configured']);
        $x = isset($users[$u]) ? $users[$u] : null;
        if (!$x || !password_verify($p, (string)($x['h'] ?? ''))) {
            usleep(500000);
            J(200, ['ok' => false, 'error' => 'bad_login']);
        }
        sessStart($x['u']);
        J(200, ['ok' => true, 'user' => pubUser($x)]);
    }

    if ($action === 'logout') {
        $h = curHash();
        if ($h !== '' && dataDir() !== '') sessDrop('', '', $h);
        header('Set-Cookie: dts=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0');
        J(200, ['ok' => true]);
    }

    // ===== فراموشی رمز (کد به موبایل/ایمیل ثبت‌شده‌ی خود کاربر می‌رود) =====
    if ($action === 'pw_forgot_send') {
        $u = strtolower(S($b['u'] ?? '', 60));
        $ch = (($b['channel'] ?? '') === 'email') ? 'email' : 'sms';
        if (!env('OTP_SECRET') || ($ch === 'sms' ? !smsOn() : !mailOn())) J(200, ['ok' => false, 'error' => 'otp_not_configured']);
        if (limited('fp:' . $ip, 8) || limited('fpu:' . $u, 5)) J(429, ['ok' => false, 'error' => 'rate']);
        needStorage();
        $users = loadUsers();
        $x = isset($users[$u]) ? $users[$u] : null;
        $to = $x ? (string)($ch === 'sms' ? ($x['ph'] ?? '') : ($x['em'] ?? '')) : '';
        if ($to === '') J(200, ['ok' => false, 'error' => 'cannot_send']);
        list($code, $token) = otpIssue('pw:' . $u, $to);
        if ($ch === 'sms') sendSms($to, "دکوتاک: کد تأیید شما $code", 'otp', ['CODE' => $code]);
        else sendMail($to, 'کد تأیید دکوتاک', "کد تأیید شما: $code\nاین کد ۵ دقیقه اعتبار دارد.");
        J(200, ['ok' => true, 'token' => $token, 'to' => maskTo($to)]);
    }

    if ($action === 'pw_forgot_done') {
        $u = strtolower(S($b['u'] ?? '', 60));
        $pass = is_string($b['pass'] ?? '') ? (string)$b['pass'] : '';
        if (!env('OTP_SECRET') || strlen($pass) < 8 || strlen($pass) > 200) J(200, ['ok' => false, 'error' => 'bad_input']);
        if (limited('fv:' . $u, 10) || limited('fvi:' . $ip, 20)) J(429, ['ok' => false, 'error' => 'rate']);
        needStorage();
        $users = loadUsers();
        $x = isset($users[$u]) ? $users[$u] : null;
        $good = false;
        if ($x) {
            foreach ([(string)($x['ph'] ?? ''), (string)($x['em'] ?? '')] as $t) {
                if ($t !== '' && otpOk('pw:' . $u, $t, digits(S($b['code'] ?? '', 10)), (string)($b['token'] ?? ''))) { $good = true; break; }
            }
        }
        if (!$good) J(200, ['ok' => false, 'error' => 'bad_code']);
        usersUpdate(function (&$users) use ($u, $pass) {
            $users[$u]['h'] = password_hash($pass, PASSWORD_DEFAULT);
        });
        sessDrop($u);
        J(200, ['ok' => true]);
    }

    // ===== از اینجا به بعد فقط کارکنان واردشده =====
    if ($action === 'state') {
        $u = requireStaff();
        $db = dbLoad();
        // ورود یک‌باره‌ی کاتالوگ سرویس‌های خواب (غیرفعال) هنگام اولین باز شدن پنل توسط مدیر کل
        if ($u['r'] === 'admin' && empty($db['CAT_V1']) && is_file(__DIR__ . '/catalog-lib.php')) {
            require_once __DIR__ . '/catalog-lib.php';
            if (catAutoImport()) $db = dbLoad();
        }
        $users = ($u['r'] === 'admin') ? usersOut(loadUsers()) : [];
        if (!isset($db['PR']) || !is_array($db['PR'])) J(200, ['ok' => true, 'empty' => true, 'users' => $users]);
        $out = [
            'ok' => true,
            'PR' => array_values($db['PR']),
            'BU' => (isset($db['BU']) && is_array($db['BU'])) ? array_values($db['BU']) : [],
            'CT' => jo($db['CT'] ?? []),
            'T' => ($u['r'] === 'admin') ? jo($db['T'] ?? []) : tPublic($db['T'] ?? []),
            'POSTS' => (isset($db['POSTS']) && is_array($db['POSTS'])) ? array_values($db['POSTS']) : [],
            'OR' => (isset($db['OR']) && is_array($db['OR'])) ? array_values($db['OR']) : [],
            'users' => $users,
        ];
        if ($u['r'] === 'admin' || $u['r'] === 'prod') $out['IV'] = (isset($db['IV']) && is_array($db['IV'])) ? array_values($db['IV']) : [];
        if ($u['r'] === 'admin' || $u['r'] === 'sales') $out['CL'] = jo($db['CL'] ?? []);
        if ($u['r'] === 'admin') $out['LOG'] = (isset($db['LOG']) && is_array($db['LOG'])) ? array_values($db['LOG']) : [];
        J(200, $out);
    }

    if ($action === 'save') {
        $u = requireStaff();
        needStorage();
        $data = is_array($b['data'] ?? null) ? $b['data'] : [];
        $deleted = is_array($b['deleted'] ?? null) ? $b['deleted'] : [];
        $allowed = roleKeys($u['r']);
        $lists = ['PR', 'BU', 'POSTS', 'IV', 'OR'];
        foreach ($data as $k => $v) {
            if (!in_array($k, $allowed, true)) J(403, ['ok' => false, 'error' => 'forbidden', 'detail' => (string)$k]);
            if (!is_array($v)) J(400, ['ok' => false, 'error' => 'bad_input']);
        }
        $changedImg = [];
        foreach (['PR', 'BU', 'T', 'POSTS'] as $k) {
            if (isset($data[$k])) {
                $conv = convertImages($data[$k]);
                if ($conv != $data[$k]) $changedImg[] = $k;
                $data[$k] = $conv;
            }
        }
        $delIds = [];
        if (in_array($u['r'], ['admin', 'sales'], true) && is_array($deleted['OR'] ?? null)) {
            foreach ($deleted['OR'] as $d) $delIds[(string)$d] = true;
        }
        $out = dbTx(function (&$db) use ($data, $delIds, $lists, $changedImg) {
            foreach ($data as $k => $v) {
                if (in_array($k, $lists, true) && $k !== 'OR') {
                    $db[$k] = array_values($v);
                } elseif ($k === 'CT' || $k === 'T') {
                    $db[$k] = $v;
                }
            }
            if (isset($data['OR']) || $delIds) {
                $inc = [];
                $new = [];
                foreach ((isset($data['OR']) ? $data['OR'] : []) as $o) {
                    if (!is_array($o) || !isset($o['id'])) continue;
                    $id = (string)$o['id'];
                    $inc[$id] = true;
                    if (!isset($delIds[$id])) $new[] = $o;
                }
                $keep = [];
                foreach ((isset($db['OR']) && is_array($db['OR']) ? $db['OR'] : []) as $o) {
                    $id = (string)($o['id'] ?? '');
                    if (isset($delIds[$id])) continue;
                    if (isset($data['OR']) && isset($inc[$id])) continue;
                    $keep[] = $o;
                }
                $db['OR'] = array_merge($keep, $new);
            }
            if (isset($data['CL'])) {
                $cl = (isset($db['CL']) && is_array($db['CL'])) ? $db['CL'] : [];
                foreach ($data['CL'] as $ph => $p) {
                    if (is_array($p)) $cl[(string)$ph] = $p;
                }
                $db['CL'] = $cl;
            }
            $o = [];
            $o['OR'] = (isset($db['OR']) && is_array($db['OR'])) ? array_values($db['OR']) : [];
            if (isset($data['CL'])) $o['CL'] = jo($db['CL']);
            foreach ($changedImg as $k) $o[$k] = ($k === 'T') ? jo($db[$k]) : $db[$k];
            return $o;
        });
        $res = ['ok' => true, 'data' => $out];
        if ($u['r'] === 'admin') {
            $db2 = dbLoad();
            $res['log'] = (isset($db2['LOG']) && is_array($db2['LOG'])) ? array_values($db2['LOG']) : [];
        }
        J(200, $res);
    }

    if ($action === 'upload') {
        requireStaff();
        $d = $b['data'] ?? '';
        $url = saveDataImage($d);
        if (!is_string($url) || strncmp($url, '/uploads/', 9) !== 0) J(200, ['ok' => false, 'error' => 'bad_image']);
        J(200, ['ok' => true, 'url' => $url]);
    }

    // سفارش حضوری (شماره‌ی سفارش را سرور می‌دهد تا با سفارش‌های سایت تکراری نشود)
    if ($action === 'order_add_staff') {
        $u = requireStaff(['admin', 'sales']);
        $name = cleanTxt($b['name'] ?? '', 80);
        $ph = digits(S($b['phone'] ?? '', 20));
        $em = S($b['email'] ?? '', 120);
        $at = cleanTxt($b['at'] ?? '', 40);
        if ($at === '') $at = $nowAt;
        if ($name === '') J(400, ['ok' => false, 'error' => 'bad_input']);
        $note = cleanNote($b['note'] ?? '');
        if ($ph !== '' && !okPhone($ph)) $ph = '';
        if ($em !== '' && !okMail($em)) $em = '';
        $manualCode = preg_replace('/[^A-Za-z0-9_\/-]/', '', digits(S($b['code'] ?? '', 30)));
        $lines = is_array($b['lines'] ?? null) ? array_slice($b['lines'], 0, 40) : [];
        $res = dbTx(function (&$db) use ($lines, $name, $ph, $em, $at, $note, $manualCode) {
            $names = [];
            $L = [];
            $tot = 0;
            foreach ($lines as $l) {
                if (!is_array($l)) continue;
                $p = findById(isset($db['PR']) ? $db['PR'] : [], (int)($l['id'] ?? 0));
                if (!$p) continue;
                $q = max(1, min(999, (int)($l['q'] ?? 1)));
                $tot += (int)round((float)($p['p'] ?? 0)) * $q;
                $names[] = ($p['n'] ?? '') . ' × ' . $q;
                $L[] = ['id' => (int)$p['id'], 'q' => $q];
            }
            if (!$L) return ['ok' => false, 'error' => 'bad_item'];
            if (!isset($db['OR']) || !is_array($db['OR'])) $db['OR'] = [];
            $max = 1040;
            foreach ($db['OR'] as $o) {
                $n = preg_match('/^DT-(\d+)$/i', (string)($o['id'] ?? ''), $mq) ? (int)$mq[1] : 0;
                if ($n > $max) $max = $n;
            }
            $newId = 'DT-' . ($max + 1);
            if ($manualCode !== '') {
                foreach ($db['OR'] as $o) {
                    if (is_array($o) && strtolower((string)($o['id'] ?? '')) === strtolower($manualCode)) return ['ok' => false, 'error' => 'dup_code'];
                }
                $newId = $manualCode;
            }
            $order = [
                'id' => $newId, 'cu' => $name, 'ph' => $ph, 'ts' => (int)(microtime(true) * 1000), 'em' => $em,
                'it' => implode('، ', $names), 'lines' => $L, 'tot' => $tot, 'note' => $note, 'st' => 0, 'h' => ['ثبت سفارش حضوری · ' . $at],
            ];
            array_unshift($db['OR'], $order);
            return ['ok' => true, 'order' => $order];
        });
        J(200, $res);
    }

    if ($action === 'event') {
        $u = requireStaff();
        if (limited('ev:' . $u['u'], 300)) J(429, ['ok' => false, 'error' => 'rate']);
        $ev = preg_replace('/[^a-z_]/', '', strtolower((string)($b['ev'] ?? '')));
        $defs = eventsDef();
        if (!isset($defs[$ev])) J(400, ['ok' => false, 'error' => 'bad_event']);
        $at = cleanTxt($b['at'] ?? '', 40);
        notifyEvent($ev, cleanTxt($b['code'] ?? '', 80), cleanTxt($b['date'] ?? '', 60), $at !== '' ? $at : $nowAt);
        $db = dbLoad();
        J(200, ['ok' => true, 'log' => ($u['r'] === 'admin' && isset($db['LOG']) && is_array($db['LOG'])) ? array_values($db['LOG']) : []]);
    }

    if ($action === 'status') {
        $u = requireStaff();
        J(200, [
            'ok' => true,
            'sms' => smsOn(),
            'line' => lineOn(),
            'email' => mailOn(),
            'otp' => (bool) env('OTP_SECRET'),
            'provider' => 'sms.ir',
            'templates' => count($TEMPLATES),
            'storage' => dataDir() !== '',
            'users' => dataDir() !== '' ? count(loadUsers()) : 0,
            'otpWeak' => (bool) env('OTP_SECRET') && strlen((string) env('OTP_SECRET')) < 20,
        ]);
    }

    if ($action === 'sms') {
        $u = requireStaff();
        if (limited('ssms:' . $u['u'], 120)) J(429, ['ok' => false, 'error' => 'rate']);
        $to = digits(S($b['to'] ?? '', 20));
        $text = S($b['text'] ?? '', 500);
        if (!okPhone($to) || $text === '') J(400, ['ok' => false, 'error' => 'bad_input']);
        sendSms($to, $text, null, []);
        J(200, ['ok' => true]);
    }

    if ($action === 'email') {
        $u = requireStaff();
        if (limited('semail:' . $u['u'], 120)) J(429, ['ok' => false, 'error' => 'rate']);
        if (!mailOn()) J(200, ['ok' => false, 'error' => 'email_not_configured']);
        $to = S($b['to'] ?? '', 120);
        $text = S($b['text'] ?? '', 2000);
        if (!okMail($to) || $text === '') J(400, ['ok' => false, 'error' => 'bad_input']);
        sendMail($to, S($b['subject'] ?? 'Decotak', 120), $text);
        J(200, ['ok' => true]);
    }

    // ===== مدیریت رمز و مشخصات کاربران =====
    if ($action === 'pw_change') {
        $u = requireStaff();
        $old = is_string($b['old'] ?? '') ? (string)($b['old'] ?? '') : '';
        $pass = is_string($b['pass'] ?? '') ? (string)($b['pass'] ?? '') : '';
        if (limited('pwc:' . $u['u'], 10)) J(429, ['ok' => false, 'error' => 'rate']);
        if (strlen($pass) < 8 || strlen($pass) > 200) J(200, ['ok' => false, 'error' => 'weak']);
        if (!password_verify($old, (string)($u['h'] ?? ''))) J(200, ['ok' => false, 'error' => 'bad_old']);
        $me = $u['u'];
        usersUpdate(function (&$users) use ($me, $pass) {
            $users[$me]['h'] = password_hash($pass, PASSWORD_DEFAULT);
        });
        sessDrop($me, curHash());
        J(200, ['ok' => true]);
    }

    if ($action === 'pw_set_staff') {
        $u = requireStaff(['admin']);
        $t = strtolower(S($b['u'] ?? '', 60));
        $pass = is_string($b['pass'] ?? '') ? (string)($b['pass'] ?? '') : '';
        if (strlen($pass) < 8 || strlen($pass) > 200) J(200, ['ok' => false, 'error' => 'weak']);
        $users = loadUsers();
        if (!isset($users[$t]) || !in_array($users[$t]['r'], ['sales', 'prod'], true)) J(200, ['ok' => false, 'error' => 'not_allowed']);
        usersUpdate(function (&$users) use ($t, $pass) {
            $users[$t]['h'] = password_hash($pass, PASSWORD_DEFAULT);
        });
        sessDrop($t);
        J(200, ['ok' => true]);
    }

    if ($action === 'user_contact') {
        $u = requireStaff(['admin']);
        $t = strtolower(S($b['u'] ?? '', 60));
        $ph = digits(S($b['ph'] ?? '', 20));
        $em = S($b['em'] ?? '', 120);
        if (($ph !== '' && !okPhone($ph)) || ($em !== '' && !okMail($em)) || ($ph === '' && $em === '')) J(200, ['ok' => false, 'error' => 'bad_input']);
        $res = usersUpdate(function (&$users) use ($t, $ph, $em) {
            if (!isset($users[$t])) return false;
            $users[$t]['ph'] = $ph;
            $users[$t]['em'] = $em;
            return true;
        });
        J(200, ['ok' => (bool)$res]);
    }

    // ===== هوش مصنوعی =====
    if ($action === 'ai_status') {
        $out = ['ok' => true, 'chat' => aiOn(), 'studio' => aiOn() && aiCanImage() && dataDir() !== '', 'perDay' => (int) env('AI_STUDIO_PER_DAY', 3)];
        $cu = currentUser();
        if ($cu && ($cu['r'] ?? '') === 'admin') {
            $out['admin'] = [
                'provider' => aiProvider(), 'base' => aiBase(), 'chatModel' => aiChatModel(), 'imageModel' => aiImageModel(),
                'key' => (bool) env('AI_API_KEY'), 'customChatPrompt' => (bool) env('AI_CHAT_PROMPT'), 'customStudioPrompt' => (bool) env('AI_STUDIO_PROMPT'),
                'storage' => dataDir() !== '', 'image' => aiCanImage(),
            ];
        }
        J(200, $out);
    }

    if ($action === 'ai_test') {
        requireStaff(['admin']);
        if (!aiOn()) J(200, ['ok' => false, 'error' => 'ai_off']);
        try {
            $r = aiChatCall('You are a connection test. Reply in one short Persian sentence.', [['role' => 'user', 'content' => 'سلام']], 80);
            J(200, ['ok' => $r !== '', 'reply' => mb_substr($r, 0, 300, 'UTF-8')]);
        } catch (NotifyError $e) {
            J(200, ['ok' => false, 'error' => 'ai_failed', 'detail' => $e->detail]);
        }
    }

    if ($action === 'ai_chat') {
        if (!aiOn()) J(200, ['ok' => false, 'error' => 'ai_off']);
        if (limited('aichat:' . $ip, (int) env('AI_CHAT_PER_HOUR', 40))) J(429, ['ok' => false, 'error' => 'rate']);
        if (dayLimited('aichat:all', (int) env('AI_CHAT_GLOBAL_DAY', 500))) J(200, ['ok' => false, 'error' => 'busy']);
        $in = is_array($b['messages'] ?? null) ? array_slice($b['messages'], -10) : [];
        $msgs = [];
        foreach ($in as $m) {
            if (!is_array($m)) continue;
            $c = S($m['content'] ?? '', 800);
            if ($c === '') continue;
            $msgs[] = ['role' => (($m['role'] ?? '') === 'assistant') ? 'assistant' : 'user', 'content' => $c];
        }
        while ($msgs && $msgs[0]['role'] !== 'user') array_shift($msgs);
        if (!$msgs || $msgs[count($msgs) - 1]['role'] !== 'user') J(400, ['ok' => false, 'error' => 'bad_input']);
        try {
            $reply = aiChatCall(aiChatSystem(S($b['page'] ?? '', 60)), $msgs, 500);
        } catch (NotifyError $e) {
            J(200, ['ok' => false, 'error' => 'ai_failed', 'detail' => env('DEBUG') ? $e->detail : '']);
        }
        if ($reply === '') J(200, ['ok' => false, 'error' => 'empty']);
        J(200, ['ok' => true, 'reply' => mb_substr($reply, 0, 2500, 'UTF-8')]);
    }

    if ($action === 'ai_room') {
        if (!aiOn() || !aiCanImage()) J(200, ['ok' => false, 'error' => 'ai_off']);
        if (dataDir() === '' || aiJobDir() === '') J(200, ['ok' => false, 'error' => 'storage']);
        if (env('AI_STUDIO_NEED_LOGIN') && !custAuth((string) ($b['ctoken'] ?? ''))) J(200, ['ok' => false, 'error' => 'login']);
        $perDay = (int) env('AI_STUDIO_PER_DAY', 3);
        if (limited('aiimgh:' . $ip, 8)) J(429, ['ok' => false, 'error' => 'rate']);
        $room = aiDecodeImage($b['image'] ?? '');
        if (!$room) J(400, ['ok' => false, 'error' => 'bad_image']);
        $db = dbLoad();
        $items = [];
        $refs = [];
        foreach (array_slice(is_array($b['items'] ?? null) ? $b['items'] : [], 0, 5) as $it) {
            if (!is_array($it)) continue;
            $p = findById(isset($db['PR']) ? $db['PR'] : [], (int) ($it['id'] ?? 0));
            if (!$p || empty($p['on'])) continue;
            $cols = array_values(array_filter(array_map('trim', preg_split('/[،,]/u', (string) ($p['col'] ?? '')))));
            $c = S($it['color'] ?? '', 40);
            if (!$cols) $c = '';
            elseif (!in_array($c, $cols, true)) $c = $cols[0];
            $items[] = ['n' => cleanTxt($p['n'] ?? '', 80), 'color' => $c, 'dim' => cleanTxt($p['dim'] ?? '', 50), 'mat' => cleanTxt($p['mat'] ?? '', 60)];
            $img = (string) ($p['img'] ?? '');
            if (count($refs) < 4 && strncmp($img, '/uploads/', 9) === 0) {
                $f = uploadDir() . '/' . basename($img);
                if (is_file($f) && filesize($f) <= 3 * 1024 * 1024) {
                    $inf = @getimagesize($f);
                    if ($inf && in_array($inf[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
                        $refs[] = ['mime' => $inf['mime'], 'data' => (string) file_get_contents($f)];
                    }
                }
            }
        }
        if (!$items) J(400, ['ok' => false, 'error' => 'no_items']);
        if (dayLimited('aiimg:' . $ip, $perDay)) J(200, ['ok' => false, 'error' => 'limit_day', 'perDay' => $perDay]);
        if (dayLimited('aiimg:all', (int) env('AI_STUDIO_GLOBAL_DAY', 120))) J(200, ['ok' => false, 'error' => 'busy']);
        $wall = S($b['wall'] ?? '', 30);
        $note = preg_replace('/[\x00-\x1F]+/u', ' ', S($b['note'] ?? '', 200));
        $r = $room['w'] / max(1, $room['h']);
        $size = (string) env('AI_IMAGE_SIZE', '');
        if ($size === '') $size = ($r > 1.2) ? '1536x1024' : (($r < 0.83) ? '1024x1536' : '1024x1024');
        $jobId = bin2hex(random_bytes(8));
        aiJobWrite($jobId, ['status' => 'pending', 't' => time()]);
        respondEarly(200, ['ok' => true, 'job' => $jobId]);
        @set_time_limit(200);
        try {
            $bytes = aiImageCall(aiStudioPrompt($items, $wall, $note, count($refs) > 0), $room, $refs, $size);
            aiJobWrite($jobId, ['status' => 'done', 'url' => aiSaveResult($bytes), 't' => time()]);
        } catch (NotifyError $e) {
            aiJobWrite($jobId, ['status' => 'error', 'error' => 'provider', 'detail' => $e->detail, 't' => time()]);
        } catch (Throwable $e) {
            aiJobWrite($jobId, ['status' => 'error', 'error' => 'server', 'detail' => $e->getMessage(), 't' => time()]);
        }
        exit;
    }

    if ($action === 'ai_job') {
        if (limited('aijob:' . $ip, 600)) J(429, ['ok' => false, 'error' => 'rate']);
        $id = preg_replace('/[^a-f0-9]/', '', strtolower((string) ($b['job'] ?? '')));
        if (strlen($id) !== 16) J(400, ['ok' => false, 'error' => 'bad_input']);
        $j = aiJobRead($id);
        if (!$j) J(200, ['ok' => false, 'error' => 'not_found']);
        if (($j['status'] ?? '') === 'pending' && time() - (int) ($j['t'] ?? 0) > 260) $j = ['status' => 'error', 'error' => 'timeout', 'detail' => 'max_execution_time'];
        $out = ['ok' => true, 'status' => (string) ($j['status'] ?? 'error')];
        if ($out['status'] === 'done') $out['url'] = (string) ($j['url'] ?? '');
        if ($out['status'] === 'error') {
            $out['error'] = (string) ($j['error'] ?? 'server');
            if (currentUser() || env('DEBUG')) $out['detail'] = (string) ($j['detail'] ?? '');
        }
        J(200, $out);
    }

    J(400, ['ok' => false, 'error' => 'bad_action']);

} catch (NotifyError $e) {
    $known = ['sms_not_configured', 'email_not_configured', 'otp_not_configured', 'line_required', 'storage', 'not_initialized'];
    if (in_array($e->errCode, $known, true)) J(200, ['ok' => false, 'error' => $e->errCode, 'detail' => env('DEBUG') ? $e->detail : '']);
    J(502, ['ok' => false, 'error' => 'provider_failed', 'detail' => env('DEBUG') ? $e->detail : '']);
} catch (Throwable $e) {
    J(500, ['ok' => false, 'error' => 'server_error', 'detail' => env('DEBUG') ? $e->getMessage() : '']);
}

// نمایه و سفارش‌های یک مشتری برای صفحه‌ی «حساب کاربری»
function custProfileOut($ph) {
    $db = dbLoad();
    $p = (isset($db['CL'][$ph]) && is_array($db['CL'][$ph])) ? $db['CL'][$ph] : [];
    $orders = [];
    foreach ((isset($db['OR']) && is_array($db['OR']) ? $db['OR'] : []) as $o) {
        if (is_array($o) && (string)($o['ph'] ?? '') === $ph) {
            $orders[] = ['id' => $o['id'], 'it' => (string)($o['it'] ?? ''), 'st' => (int)($o['st'] ?? 0), 'tot' => (int)($o['tot'] ?? 0)];
        }
    }
    return [
        'profile' => [
            'ph' => $ph,
            'name' => (string)($p['name'] ?? ''),
            'em' => (string)($p['em'] ?? ''),
            'ad' => (string)($p['ad'] ?? ''),
            'pts' => (int)($p['pts'] ?? 0),
            'life' => (int)($p['life'] ?? 0),
            'hist' => (isset($p['hist']) && is_array($p['hist'])) ? array_values($p['hist']) : [],
            'since' => (string)($p['since'] ?? ''),
        ],
        'orders' => $orders,
    ];
}
