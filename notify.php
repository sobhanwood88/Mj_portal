<?php
/**
 * Decotak — درگاه پیامک sms.ir و ایمیل برای هاست PHP  (نسخه‌ی بازبینی‌شده)
 * مسیر: POST /api/notify  (یا مستقیم notify.php)
 * رازها از config.php خوانده می‌شوند. ترجیحاً آن را بالاتر از public_html بگذارید:
 *   /home/USER/decotak-config.php   (اگر باشد، همین استفاده می‌شود)
 */
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// اگر افزونه‌ی mbstring هاست فعال نبود، جایگزین ساده
if (!function_exists('mb_substr')) {
    function mb_substr($s, $start, $len = null, $enc = null) { return $len === null ? substr($s, $start) : substr($s, $start, $len); }
}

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
    echo json_encode($obj, JSON_UNESCAPED_UNICODE);
    exit;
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

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') J(405, ['ok' => false]);
if (!$CFG) J(200, ['ok' => false, 'error' => 'config_missing']);

// CORS اختیاری
$origins = env('ALLOWED_ORIGINS');
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origins && $origin) {
    $allowed = array_map('trim', explode(',', $origins));
    if (!in_array($origin, $allowed, true)) J(403, ['ok' => false]);
    header('Access-Control-Allow-Origin: ' . $origin);
}

$raw = file_get_contents('php://input');
if (strlen($raw) > 20000) J(413, ['ok' => false]);
$b = json_decode($raw ?: '{}', true);
if (!is_array($b)) J(400, ['ok' => false]);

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
$TEMPLATE_PARAMS = [
    'otp' => ['CODE'],
    'signup' => ['NAME'],
    'order_confirmed' => ['CODE', 'DATE'],
    'ready' => ['CODE'],
    'wh' => ['CODE'],
    'survey' => ['CODE'],
    'order_new' => ['CODE'],
    'low_stock' => ['CODE'],
];
// اگر مقدار یک متغیر خالی بود، sms.ir خطا می‌دهد؛ مقدار پیش‌فرض می‌گذاریم
$PARAM_DEFAULT = ['CODE' => '-', 'DATE' => 'به‌زودی', 'NAME' => 'مشتری'];

function smsOn() { return (bool) env('SMSIR_API_KEY'); }
function lineOn() { return (bool) env('SMSIR_LINE'); }
function smtpOn() { return (bool) (env('SMTP_HOST') && env('SMTP_USER') && env('SMTP_PASS')); }
function resendOn() { return (bool) (env('RESEND_API_KEY') && env('MAIL_FROM')); }
function mailOn() { return smtpOn() || resendOn(); }
function okPhone($p) { return is_string($p) && (bool) preg_match('/^09\d{9}$/', $p); }
function okMail($m) { return is_string($m) && (bool) preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $m); }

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
    return $t;
}

function templateParams($ev, $params) {
    global $TEMPLATE_PARAMS, $PARAM_DEFAULT;
    $out = [];
    foreach (($TEMPLATE_PARAMS[$ev] ?? []) as $name) {
        $v = (is_array($params) && isset($params[$name])) ? (string)$params[$name] : '';
        if ($v === '') $v = $PARAM_DEFAULT[$name] ?? '-';
        $out[] = ['name' => $name, 'value' => mb_substr($v, 0, 100, 'UTF-8')];
    }
    return $out;
}

function sendSms($to, $text, $ev, $params = []) {
    global $TEMPLATES;
    if (!smsOn()) fail('sms_not_configured');
    $id = ($ev && isset($TEMPLATES[$ev])) ? $TEMPLATES[$ev] : null;
    $hdr = ['x-api-key' => env('SMSIR_API_KEY')];
    if ($id) {
        return postJson('https://api.sms.ir/v1/send/verify', $hdr, [
            'mobile' => $to,
            'templateId' => (int)$id,
            'parameters' => templateParams($ev, $params),
        ]);
    }
    if (!lineOn()) fail('line_required');
    return postJson('https://api.sms.ir/v1/send/bulk', $hdr, [
        'lineNumber' => (int) env('SMSIR_LINE'),
        'messageText' => mb_substr((string)($text ?: ''), 0, 500, 'UTF-8'),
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
    return hash_hmac('sha256', $s, env('OTP_SECRET'));
}

// ---------- هندلر اصلی ----------
$ip = $_SERVER['REMOTE_ADDR'] ?? 'x';
// فقط وقتی پشت پروکسی/کلودفلر هستید و در config.php مقدار TRUST_PROXY را true کرده‌اید، هدر پروکسی مورد اعتماد است
if (env('TRUST_PROXY') && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
    $ip = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
}
$action = $b['action'] ?? '';

try {
    if ($action === 'status') {
        J(200, [
            'ok' => true,
            'sms' => smsOn(),
            'line' => lineOn(),
            'email' => mailOn(),
            'otp' => (bool) env('OTP_SECRET'),
            'provider' => 'sms.ir',
            'templates' => count($TEMPLATES),
            'setup' => (bool) env('SETUP_KEY'),
            'otpWeak' => (bool) env('OTP_SECRET') && strlen((string) env('OTP_SECRET')) < 20,
        ]);
    }

    if (limited('ip:' . $ip, 30)) J(429, ['ok' => false, 'error' => 'rate']);

    // کلید راه‌اندازی اولیه‌ی پنل مدیریت (فقط مالک سایت می‌داند)
    if ($action === 'setup_verify') {
        $k = (string) env('SETUP_KEY');
        if ($k === '') J(200, ['ok' => false, 'error' => 'setup_not_configured']);
        if (limited('setup:' . $ip, 8)) J(429, ['ok' => false, 'error' => 'rate']);
        J(200, ['ok' => hash_equals($k, (string)($b['key'] ?? ''))]);
    }

    if ($action === 'sms') {
        $ev = preg_replace('/[^a-z_]/', '', strtolower((string)($b['event'] ?? '')));
        if (!okPhone($b['to'] ?? '') || empty($b['text']) || strlen((string)$b['text']) > 500) J(400, ['ok' => false]);
        sendSms($b['to'], (string)$b['text'], $ev ?: null, is_array($b['params'] ?? null) ? $b['params'] : []);
        J(200, ['ok' => true]);
    }

    if ($action === 'email') {
        if (!mailOn()) J(200, ['ok' => false, 'error' => 'email_not_configured']);
        if (!okMail($b['to'] ?? '') || empty($b['text']) || strlen((string)$b['text']) > 2000) J(400, ['ok' => false]);
        sendMail($b['to'], mb_substr((string)($b['subject'] ?? 'Decotak'), 0, 120, 'UTF-8'), (string)$b['text']);
        J(200, ['ok' => true]);
    }

    if ($action === 'otp_send') {
        $ch = (($b['channel'] ?? $b['kind'] ?? '') === 'email') ? 'email' : 'sms';
        $to = (string)($b['to'] ?? $b['phone'] ?? '');
        if (!env('OTP_SECRET') || ($ch === 'sms' ? !smsOn() : !mailOn())) J(200, ['ok' => false, 'error' => 'otp_not_configured']);
        if ($ch === 'sms' ? !okPhone($to) : !okMail($to)) J(400, ['ok' => false]);
        // هر شماره/ایمیل در ساعت حداکثر ۶ کد (جلوگیری از اسپم پیامک)
        if (limited('send:' . $to, 6)) J(429, ['ok' => false, 'error' => 'rate']);
        $code = (string) random_int(10000, 99999);
        $exp = (int)(microtime(true) * 1000) + 5 * 60 * 1000;
        if ($ch === 'sms') {
            sendSms($to, "دکوتاک: کد تأیید شما $code", 'otp', ['CODE' => $code]);
        } else {
            sendMail($to, 'کد تأیید دکوتاک', "کد تأیید شما: $code\nاین کد ۵ دقیقه اعتبار دارد.");
        }
        J(200, ['ok' => true, 'token' => $exp . '.' . sign("$to:$code:$exp")]);
    }

    if ($action === 'otp_verify') {
        if (!env('OTP_SECRET')) J(200, ['ok' => false]);
        $to = (string)($b['to'] ?? $b['phone'] ?? '');
        // حداکثر ۱۰ حدس در ساعت برای هر شماره/ایمیل (جلوگیری از حدس زدن کد)
        if (limited('verify:' . $to, 10)) J(429, ['ok' => false, 'error' => 'rate']);
        $parts = explode('.', (string)($b['token'] ?? ''), 2);
        $exp = $parts[0] ?? '';
        $sig = $parts[1] ?? '';
        $code = (string)($b['code'] ?? '');
        $good = ctype_digit($exp) && (float)$exp > microtime(true) * 1000
            && $sig !== '' && hash_equals(sign("$to:$code:$exp"), $sig);
        J(200, ['ok' => (bool)$good]);
    }

    J(400, ['ok' => false]);

} catch (NotifyError $e) {
    $known = ['sms_not_configured', 'email_not_configured', 'otp_not_configured', 'line_required'];
    if (in_array($e->errCode, $known, true)) J(200, ['ok' => false, 'error' => $e->errCode]);
    J(502, ['ok' => false, 'error' => 'provider_failed', 'detail' => env('DEBUG') ? $e->detail : '']);
} catch (Throwable $e) {
    J(500, ['ok' => false, 'error' => 'server_error']);
}
