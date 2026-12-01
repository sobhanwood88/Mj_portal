<?php
declare(strict_types=1);

/*
 * Decotak PHP notification API.
 * Keeps the same endpoint actions and payload fields as notify.js.
 * Required: PHP 7.4+, cURL, OpenSSL.
 */

header('Content-Type: application/json; charset=utf-8');

class NotifyException extends Exception {
    public string $detail = '';
}

function load_env_file(): void {
    $file = __DIR__ . '/.env';
    if (!is_file($file) || !is_readable($file)) return;
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if ($key === '') continue;
        if (strlen($value) >= 2 && (($value[0] === '"' && substr($value, -1) === '"') || ($value[0] === "'" && substr($value, -1) === "'"))) {
            $value = substr($value, 1, -1);
        }
        if (getenv($key) === false) {
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }
}
load_env_file();

function envv(string $key): string {
    $v = getenv($key);
    return $v === false ? '' : (string)$v;
}
function respond(int $status, array $data): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function sms_templates(): array {
    return [
        'otp' => 792122,
        'signup' => 659677,
        'order_confirmed' => 421284,
        'ready' => 604420,
        'survey' => 159632,
        'order_new' => 691928,
        'low_stock' => 159632
    ];
}
function template_params(string $event, array $params): array {
    $allowed = [
        'otp' => ['CODE'], 'signup' => ['NAME'],
        'order_confirmed' => ['CODE', 'DATE'], 'ready' => ['CODE'],
        'survey' => ['CODE'], 'order_new' => ['CODE'], 'low_stock' => ['CODE']
    ];
    $out = [];
    foreach (($allowed[$event] ?? []) as $name) {
        if (isset($params[$name]) && (string)$params[$name] !== '') {
            $out[] = ['name' => $name, 'value' => substr((string)$params[$name], 0, 100)];
        }
    }
    return $out;
}
function post_json(string $url, array $headers, array $body): string {
    if (!function_exists('curl_init')) throw new Exception('PHP cURL extension is required');
    $ch = curl_init($url);
    $allHeaders = array_merge(['Content-Type: application/json', 'Accept: application/json'], $headers);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $allHeaders,
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 25
    ]);
    $response = curl_exec($ch);
    $curlError = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($response === false) {
        $e = new NotifyException('Network request failed');
        $e->detail = $curlError;
        throw $e;
    }
    if ($status < 200 || $status >= 300) {
        $decoded = json_decode($response, true);
        $detail = is_array($decoded) ? ($decoded['message'] ?? $decoded['Message'] ?? '') : '';
        $e = new NotifyException('Provider rejected request');
        $e->detail = substr((string)($detail ?: ('HTTP ' . $status)), 0, 180);
        throw $e;
    }
    return $response;
}
function send_sms(string $to, string $text, ?string $event, array $params = []): string {
    if (envv('SMSIR_API_KEY') === '') throw new Exception('sms_not_configured');
    $templates = sms_templates();
    if ($event !== null && isset($templates[$event])) {
        return post_json('https://api.sms.ir/v1/send/verify', ['x-api-key: ' . envv('SMSIR_API_KEY')], [
            'mobile' => $to,
            'templateId' => (int)$templates[$event],
            'parameters' => template_params($event, $params)
        ]);
    }
    if (envv('SMSIR_LINE') === '') throw new Exception('line_required');
    return post_json('https://api.sms.ir/v1/send/bulk', ['x-api-key: ' . envv('SMSIR_API_KEY')], [
        'lineNumber' => (int)envv('SMSIR_LINE'),
        'messageText' => substr($text, 0, 500),
        'mobiles' => [$to]
    ]);
}
function smtp_read($socket): string {
    $data = '';
    while (($line = fgets($socket, 515)) !== false) {
        $data .= $line;
        if (strlen($line) < 4 || $line[3] === ' ') break;
    }
    return $data;
}
function smtp_command($socket, string $command, array $expected): string {
    fwrite($socket, $command . "\r\n");
    $reply = smtp_read($socket);
    $code = (int)substr($reply, 0, 3);
    if (!in_array($code, $expected, true)) throw new Exception('SMTP error: ' . trim($reply));
    return $reply;
}
function send_smtp_mail(string $to, string $subject, string $body): void {
    $host = envv('SMTP_HOST');
    $port = (int)(envv('SMTP_PORT') ?: '465');
    $secure = envv('SMTP_SECURE') !== '0';
    $user = envv('SMTP_USER');
    $pass = envv('SMTP_PASS');
    $target = ($secure && $port === 465 ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $socket = @stream_socket_client($target, $errno, $errstr, 15, STREAM_CLIENT_CONNECT);
    if (!$socket) throw new Exception('SMTP connection failed: ' . $errstr);
    stream_set_timeout($socket, 15);
    try {
        $greeting = smtp_read($socket);
        if ((int)substr($greeting, 0, 3) !== 220) throw new Exception('SMTP greeting failed');
        smtp_command($socket, 'EHLO decotak.com', [250]);
        if ($secure && $port !== 465) {
            smtp_command($socket, 'STARTTLS', [220]);
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new Exception('SMTP TLS failed');
            smtp_command($socket, 'EHLO decotak.com', [250]);
        }
        smtp_command($socket, 'AUTH LOGIN', [334]);
        smtp_command($socket, base64_encode($user), [334]);
        smtp_command($socket, base64_encode($pass), [235]);
        $from = envv('MAIL_FROM') ?: $user;
        if (preg_match('/<([^>]+)>/', $from, $m)) $fromAddress = $m[1]; else $fromAddress = $from;
        smtp_command($socket, 'MAIL FROM:<' . $fromAddress . '>', [250]);
        smtp_command($socket, 'RCPT TO:<' . $to . '>', [250, 251]);
        smtp_command($socket, 'DATA', [354]);
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $headers = 'From: ' . $from . "\r\n" .
            'To: ' . $to . "\r\n" .
            'Subject: ' . $encodedSubject . "\r\n" .
            "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n" .
            "Content-Transfer-Encoding: base64\r\n";
        $message = $headers . "\r\n" . chunk_split(base64_encode($body));
        $message = preg_replace('/(?m)^\./', '..', $message);
        fwrite($socket, $message . "\r\n.\r\n");
        $reply = smtp_read($socket);
        if ((int)substr($reply, 0, 3) !== 250) throw new Exception('SMTP send failed');
        smtp_command($socket, 'QUIT', [221]);
    } finally {
        fclose($socket);
    }
}
function send_mail_message(string $to, string $subject, string $body): void {
    $smtp = envv('SMTP_HOST') !== '' && envv('SMTP_USER') !== '' && envv('SMTP_PASS') !== '';
    $resend = envv('RESEND_API_KEY') !== '' && envv('MAIL_FROM') !== '';
    if ($smtp) {
        send_smtp_mail($to, $subject, $body);
        return;
    }
    if (!$resend) throw new Exception('email_not_configured');
    post_json('https://api.resend.com/emails', ['Authorization: Bearer ' . envv('RESEND_API_KEY')], [
        'from' => envv('MAIL_FROM'), 'to' => [$to], 'subject' => $subject, 'text' => $body
    ]);
}
function is_limited(string $ip): bool {
    $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'decotak_notify_limits';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $file = $dir . DIRECTORY_SEPARATOR . hash('sha256', $ip) . '.json';
    $fp = @fopen($file, 'c+');
    if (!$fp) return false;
    flock($fp, LOCK_EX);
    $raw = stream_get_contents($fp);
    $hits = json_decode($raw ?: '[]', true);
    if (!is_array($hits)) $hits = [];
    $now = (int)(microtime(true) * 1000);
    $hits = array_values(array_filter($hits, fn($t) => $now - (int)$t < 3600000));
    $hits[] = $now;
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($hits));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return count($hits) > 30;
}
function valid_phone($p): bool { return is_string($p) && preg_match('/^09\d{9}$/', $p) === 1; }
function valid_email($m): bool { return is_string($m) && filter_var($m, FILTER_VALIDATE_EMAIL) !== false; }
function otp_sign(string $value): string { return hash_hmac('sha256', $value, envv('OTP_SECRET')); }

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'POST') respond(405, ['ok' => false]);

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowed = envv('ALLOWED_ORIGINS');
if ($allowed !== '' && $origin !== '') {
    $origins = array_map('trim', explode(',', $allowed));
    if (!in_array($origin, $origins, true)) respond(403, ['ok' => false]);
}

$raw = file_get_contents('php://input');
$b = json_decode($raw ?: '{}', true);
if (!is_array($b)) respond(400, ['ok' => false]);

$ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['HTTP_X_REAL_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? 'x';
$ip = trim(explode(',', $ip)[0]);
$action = $b['action'] ?? '';

try {
    if ($action === 'status') {
        respond(200, [
            'ok' => true,
            'sms' => envv('SMSIR_API_KEY') !== '',
            'line' => envv('SMSIR_LINE') !== '',
            'email' => (envv('SMTP_HOST') !== '' && envv('SMTP_USER') !== '' && envv('SMTP_PASS') !== '') || (envv('RESEND_API_KEY') !== '' && envv('MAIL_FROM') !== ''),
            'otp' => envv('OTP_SECRET') !== '',
            'provider' => 'sms.ir',
            'templates' => count(sms_templates())
        ]);
    }
    if (is_limited($ip)) respond(429, ['ok' => false, 'error' => 'rate']);

    if ($action === 'sms') {
        $to = $b['to'] ?? null;
        $text = $b['text'] ?? null;
        if (!valid_phone($to) || !$text || strlen((string)$text) > 500) respond(400, ['ok' => false]);
        send_sms($to, (string)$text, isset($b['event']) ? (string)$b['event'] : null, is_array($b['params'] ?? null) ? $b['params'] : []);
        respond(200, ['ok' => true]);
    }
    if ($action === 'email') {
        $mailOn = (envv('SMTP_HOST') !== '' && envv('SMTP_USER') !== '' && envv('SMTP_PASS') !== '') || (envv('RESEND_API_KEY') !== '' && envv('MAIL_FROM') !== '');
        if (!$mailOn) respond(200, ['ok' => false, 'error' => 'email_not_configured']);
        $to = $b['to'] ?? null;
        $text = $b['text'] ?? null;
        if (!valid_email($to) || !$text || strlen((string)$text) > 2000) respond(400, ['ok' => false]);
        send_mail_message($to, substr((string)($b['subject'] ?? 'Decotak'), 0, 120), (string)$text);
        respond(200, ['ok' => true]);
    }
    if ($action === 'otp_send') {
        $channel = (($b['channel'] ?? $b['kind'] ?? '') === 'email') ? 'email' : 'sms';
        $to = $b['to'] ?? $b['phone'] ?? null;
        $smsOn = envv('SMSIR_API_KEY') !== '';
        $mailOn = (envv('SMTP_HOST') !== '' && envv('SMTP_USER') !== '' && envv('SMTP_PASS') !== '') || (envv('RESEND_API_KEY') !== '' && envv('MAIL_FROM') !== '');
        if (envv('OTP_SECRET') === '' || ($channel === 'sms' ? !$smsOn : !$mailOn)) respond(200, ['ok' => false, 'error' => 'otp_not_configured']);
        if ($channel === 'sms' ? !valid_phone($to) : !valid_email($to)) respond(400, ['ok' => false]);
        $code = (string)random_int(10000, 99998);
        $exp = (int)(microtime(true) * 1000) + 300000;
        if ($channel === 'sms') send_sms($to, 'Decotak: کد تأیید شما ' . $code, 'otp', ['CODE' => $code]);
        else send_mail_message($to, 'کد تأیید Decotak', "کد تأیید شما: {$code}\nاین کد ۵ دقیقه اعتبار دارد.");
        respond(200, ['ok' => true, 'token' => $exp . '.' . otp_sign($to . ':' . $code . ':' . $exp)]);
    }
    if ($action === 'otp_verify') {
        if (envv('OTP_SECRET') === '') respond(200, ['ok' => false]);
        $token = (string)($b['token'] ?? '');
        $parts = explode('.', $token, 2);
        $exp = $parts[0] ?? '';
        $sig = $parts[1] ?? '';
        $to = (string)($b['to'] ?? $b['phone'] ?? '');
        $code = (string)($b['code'] ?? '');
        $good = ctype_digit($exp) && (int)$exp > (int)(microtime(true) * 1000) && $sig !== '' &&
            hash_equals(otp_sign($to . ':' . $code . ':' . $exp), $sig);
        respond(200, ['ok' => $good]);
    }
    respond(400, ['ok' => false]);
} catch (Throwable $e) {
    $message = $e->getMessage();
    if (in_array($message, ['sms_not_configured', 'email_not_configured', 'otp_not_configured', 'line_required'], true)) {
        respond(200, ['ok' => false, 'error' => $message]);
    }
    respond(502, ['ok' => false, 'error' => 'provider_failed', 'detail' => substr(($e instanceof NotifyException ? $e->detail : ''), 0, 180)]);
}
