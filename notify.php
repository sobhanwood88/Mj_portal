<?php
/**
 * Decotak — درگاه پیامک sms.ir و ایمیل برای هاست PHP
 * مسیر: POST /api/notify  (یا مستقیم notify.php)
 * رازها از فایل config.php کنار همین فایل خوانده می‌شوند.
 */
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}

// بارگذاری تنظیمات
$configFile = __DIR__ . '/config.php';
if (!is_file($configFile)) {
    echo json_encode(['ok' => false, 'error' => 'config_missing']);
    exit;
}
$CFG = require $configFile;

// CORS اختیاری
$origins = $CFG['ALLOWED_ORIGINS'] ?? '';
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origins && $origin) {
    $allowed = array_map('trim', explode(',', $origins));
    if (!in_array($origin, $allowed, true)) {
        http_response_code(403);
        echo json_encode(['ok' => false]);
        exit;
    }
    header('Access-Control-Allow-Origin: ' . $origin);
}

$raw = file_get_contents('php://input');
$b = json_decode($raw ?: '{}', true);
if (!is_array($b)) {
    http_response_code(400);
    echo json_encode(['ok' => false]);
    exit;
}

// قالب‌های تأییدشده sms.ir
$TEMPLATES = [
    'otp' => 792122,
    'signup' => 659677,
    'order_confirmed' => 421284,
    'ready' => 604420,
    'survey' => 159632,
    'order_new' => 691928,
    'low_stock' => 159632,
];
$TEMPLATE_PARAMS = [
    'otp' => ['CODE'],
    'signup' => ['NAME'],
    'order_confirmed' => ['CODE', 'DATE'],
    'ready' => ['CODE'],
    'survey' => ['CODE'],
    'order_new' => ['CODE'],
    'low_stock' => ['CODE'],
];

function env($key, $default = '') {
    global $CFG;
    return isset($CFG[$key]) && $CFG[$key] !== '' ? $CFG[$key] : $default;
}

function smsOn() { return (bool) env('SMSIR_API_KEY'); }
function lineOn() { return (bool) env('SMSIR_LINE'); }
function smtpOn() { return env('SMTP_HOST') && env('SMTP_USER') && env('SMTP_PASS'); }
function resendOn() { return env('RESEND_API_KEY') && env('MAIL_FROM'); }
function mailOn() { return smtpOn() || resendOn(); }
function okPhone($p) { return (bool) preg_match('/^09\d{9}$/', $p ?? ''); }
function okMail($m) { return (bool) preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $m ?? ''); }

function J($code, $obj) {
    http_response_code($code);
    echo json_encode($obj, JSON_UNESCAPED_UNICODE);
    exit;
}

// Rate limit ساده بر اساس IP (فایل موقت)
function limited($ip) {
    $dir = sys_get_temp_dir() . '/decotak_rl';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $file = $dir . '/' . md5($ip) . '.json';
    $now = time();
    $hits = [];
    if (is_file($file)) {
        $hits = json_decode(file_get_contents($file), true) ?: [];
        $hits = array_filter($hits, function ($t) use ($now) { return ($now - $t) < 3600; });
    }
    $hits[] = $now;
    file_put_contents($file, json_encode(array_values($hits)));
    return count($hits) > 30;
}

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
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($t === false) {
        $e = new Exception('sms');
        $e->detail = substr($err ?: 'curl failed', 0, 180);
        throw $e;
    }
    $msg = '';
    $j = json_decode($t, true);
    if (is_array($j)) $msg = $j['message'] ?? $j['Message'] ?? '';
    else $msg = $t;
    if ($status < 200 || $status >= 300) {
        $e = new Exception('sms');
        $e->detail = substr((string)($msg ?: ('HTTP ' . $status)), 0, 180);
        throw $e;
    }
    return $t;
}

function templateParams($ev, $params) {
    global $TEMPLATE_PARAMS;
    $allow = $TEMPLATE_PARAMS[$ev] ?? [];
    $out = [];
    foreach ($allow as $name) {
        if (isset($params[$name]) && (string)$params[$name] !== '') {
            $out[] = ['name' => $name, 'value' => substr((string)$params[$name], 0, 100)];
        }
    }
    return $out;
}

function sendSms($to, $text, $ev, $params = []) {
    global $TEMPLATES;
    if (!smsOn()) {
        $e = new Exception('config');
        $e->code = 'sms_not_configured';
        throw $e;
    }
    $id = $ev && isset($TEMPLATES[$ev]) ? $TEMPLATES[$ev] : null;
    if ($id) {
        return postJson('https://api.sms.ir/v1/send/verify', [
            'x-api-key' => env('SMSIR_API_KEY')
        ], [
            'mobile' => $to,
            'templateId' => (int)$id,
            'parameters' => templateParams($ev, $params)
        ]);
    }
    if (!lineOn()) {
        $e = new Exception('config');
        $e->code = 'line_required';
        throw $e;
    }
    return postJson('https://api.sms.ir/v1/send/bulk', [
        'x-api-key' => env('SMSIR_API_KEY')
    ], [
        'lineNumber' => (int) env('SMSIR_LINE'),
        'messageText' => substr((string)($text ?: ''), 0, 500),
        'mobiles' => [$to]
    ]);
}

function sendMail($to, $subject, $text) {
    if (smtpOn()) {
        // ساده با mail() یا نیاز به PHPMailer؛ برای سازگاری بیشتر از Resend یا SMTP خام
        // اگر PHPMailer نصب نیست، از mail داخلی استفاده می‌کنیم (ممکن است محدود باشد)
        $from = env('MAIL_FROM') ?: env('SMTP_USER');
        $headers = "From: $from\r\nContent-Type: text/plain; charset=utf-8\r\n";
        if (!@mail($to, $subject, $text, $headers)) {
            // تلاش با cURL به SMTP پیچیده است؛ کاربر را به Resend توصیه می‌کنیم
            $e = new Exception('config');
            $e->code = 'email_not_configured';
            throw $e;
        }
        return;
    }
    if (!resendOn()) {
        $e = new Exception('config');
        $e->code = 'email_not_configured';
        throw $e;
    }
    postJson('https://api.resend.com/emails', [
        'Authorization' => 'Bearer ' . env('RESEND_API_KEY')
    ], [
        'from' => env('MAIL_FROM'),
        'to' => [$to],
        'subject' => $subject,
        'text' => $text
    ]);
}

function sign($s) {
    return hash_hmac('sha256', $s, env('OTP_SECRET'));
}

// --- هندلر اصلی ---
$ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['HTTP_X_REAL_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? 'x';
$ip = trim(explode(',', $ip)[0]);

try {
    if (($b['action'] ?? '') === 'status') {
        J(200, [
            'ok' => true,
            'sms' => smsOn(),
            'line' => lineOn(),
            'email' => mailOn(),
            'otp' => (bool) env('OTP_SECRET'),
            'provider' => 'sms.ir',
            'templates' => count($TEMPLATES)
        ]);
    }

    if (limited($ip)) {
        J(429, ['ok' => false, 'error' => 'rate']);
    }

    $action = $b['action'] ?? '';

    if ($action === 'sms') {
        if (!okPhone($b['to'] ?? '') || empty($b['text']) || strlen((string)$b['text']) > 500) {
            J(400, ['ok' => false]);
        }
        sendSms($b['to'], (string)$b['text'], $b['event'] ?? null, $b['params'] ?? []);
        J(200, ['ok' => true]);
    }

    if ($action === 'email') {
        if (!mailOn()) J(200, ['ok' => false, 'error' => 'email_not_configured']);
        if (!okMail($b['to'] ?? '') || empty($b['text']) || strlen((string)$b['text']) > 2000) {
            J(400, ['ok' => false]);
        }
        sendMail($b['to'], substr((string)($b['subject'] ?? 'Decotak'), 0, 120), (string)$b['text']);
        J(200, ['ok' => true]);
    }

    if ($action === 'otp_send') {
        $ch = (($b['channel'] ?? $b['kind'] ?? '') === 'email') ? 'email' : 'sms';
        $to = $b['to'] ?? $b['phone'] ?? '';
        if (!env('OTP_SECRET') || ($ch === 'sms' ? !smsOn() : !mailOn())) {
            J(200, ['ok' => false, 'error' => 'otp_not_configured']);
        }
        if ($ch === 'sms' ? !okPhone($to) : !okMail($to)) {
            J(400, ['ok' => false]);
        }
        $code = (string) random_int(10000, 99999);
        $exp = (int)(microtime(true) * 1000) + 5 * 60 * 1000;
        if ($ch === 'sms') {
            sendSms($to, "Decotak: کد تأیید شما $code", 'otp', ['CODE' => $code]);
        } else {
            sendMail($to, 'کد تأیید Decotak', "کد تأیید شما: $code\nاین کد ۵ دقیقه اعتبار دارد.");
        }
        $token = $exp . '.' . sign("$to:$code:$exp");
        J(200, ['ok' => true, 'token' => $token]);
    }

    if ($action === 'otp_verify') {
        if (!env('OTP_SECRET')) J(200, ['ok' => false]);
        $parts = explode('.', (string)($b['token'] ?? ''), 2);
        $exp = $parts[0] ?? '';
        $sig = $parts[1] ?? '';
        $to = $b['to'] ?? $b['phone'] ?? '';
        $code = $b['code'] ?? '';
        $good = is_numeric($exp) && (int)$exp > (int)(microtime(true) * 1000)
            && $sig && hash_equals(sign("$to:$code:$exp"), $sig);
        J(200, ['ok' => (bool)$good]);
    }

    J(400, ['ok' => false]);

} catch (Exception $e) {
    $code = $e->code ?? '';
    if (in_array($code, ['sms_not_configured', 'email_not_configured', 'otp_not_configured', 'line_required'], true)) {
        J(200, ['ok' => false, 'error' => $code]);
    }
    J(502, ['ok' => false, 'error' => 'provider_failed', 'detail' => $e->detail ?? '']);
}
