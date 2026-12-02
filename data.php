<?php
/**
 * Decotak — ذخیره‌سازی داده‌های سایت روی سرور
 * مسیر: POST /api/data  یا data.php
 * فایل داده ترجیحاً خارج از public_html قرار می‌گیرد.
 */
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function J($code, $obj) {
    http_response_code($code);
    echo json_encode($obj, JSON_UNESCAPED_UNICODE);
    exit;
}

// تنظیمات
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

// مسیر فایل داده (خارج از public اگر ممکن باشد)
$dataFileCandidates = [
    dirname(__DIR__) . '/decotak_data.json',
    __DIR__ . '/data/decotak_data.json',
    sys_get_temp_dir() . '/decotak_data_' . md5(__DIR__) . '.json',
];
$dataFile = null;
foreach ($dataFileCandidates as $cand) {
    $dir = dirname($cand);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (is_dir($dir) && (is_writable($dir) || is_writable($cand))) {
        $dataFile = $cand;
        break;
    }
}
if (!$dataFile) J(500, ['ok' => false, 'error' => 'no_writable_storage']);

function loadData($file) {
    if (!is_file($file)) return null;
    $raw = @file_get_contents($file);
    if ($raw === false) return null;
    $j = json_decode($raw, true);
    return is_array($j) ? $j : null;
}

function saveData($file, $data) {
    $tmp = $file . '.tmp.' . getmypid();
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    if ($json === false) return false;
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) return false;
    return @rename($tmp, $file);
}

function verifyAdmin($data, $u, $p) {
    if (!is_array($data) || empty($data['US']) || !is_array($data['US'])) return false;
    foreach ($data['US'] as $x) {
        if (($x['u'] ?? '') === $u && !empty($x['h']) && !empty($x['s'])) {
            $calc = hash('sha256', $x['s'] . ':' . $p);
            if (hash_equals($x['h'], $calc)) return $x;
        }
    }
    return false;
}

$raw = file_get_contents('php://input');
if (strlen($raw) > 8 * 1024 * 1024) J(413, ['ok' => false, 'error' => 'too_large']); // max 8MB
$b = json_decode($raw ?: '{}', true);
if (!is_array($b)) J(400, ['ok' => false]);

$action = $b['action'] ?? '';

// CORS ساده
$origins = env('ALLOWED_ORIGINS');
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origins && $origin) {
    $allowed = array_map('trim', explode(',', $origins));
    if (in_array($origin, $allowed, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
    }
}

try {
    if ($action === 'load') {
        $data = loadData($dataFile);
        if ($data === null) {
            J(200, ['ok' => true, 'empty' => true, 'data' => null]);
        }
        // حذف فیلدهای حساس از پاسخ عمومی؟ برای این اپ، کل داده لازم است چون کلاینت با هش کار می‌کند
        J(200, ['ok' => true, 'empty' => false, 'data' => $data]);
    }

    if ($action === 'save') {
        $incoming = $b['data'] ?? null;
        if (!is_array($incoming)) J(400, ['ok' => false, 'error' => 'bad_data']);

        $current = loadData($dataFile);
        $u = (string)($b['u'] ?? '');
        $p = (string)($b['p'] ?? '');
        $setupKey = (string)($b['setup_key'] ?? '');

        $isFirst = ($current === null || empty($current['US']));

        if ($isFirst) {
            // راه‌اندازی اولیه: یا SETUP_KEY یا اگر هیچ کاربری نباشد و داده کاربران داشته باشد
            $cfgKey = (string) env('SETUP_KEY');
            if ($cfgKey !== '') {
                if (!hash_equals($cfgKey, $setupKey)) {
                    J(200, ['ok' => false, 'error' => 'setup_key_required']);
                }
            }
            // اجازه ذخیره اولیه
            if (!saveData($dataFile, $incoming)) J(500, ['ok' => false, 'error' => 'write_failed']);
            J(200, ['ok' => true, 'first' => true]);
        }

        // برای ذخیره‌های بعدی باید احراز هویت شود
        $admin = verifyAdmin($current, $u, $p);
        if (!$admin) {
            J(200, ['ok' => false, 'error' => 'auth_failed']);
        }

        // فقط نقش‌های مجاز می‌توانند ذخیره کنند
        $role = $admin['r'] ?? '';
        if (!in_array($role, ['admin', 'prod', 'sales'], true)) {
            J(200, ['ok' => false, 'error' => 'role_denied']);
        }

        // حفظ US اگر فرستاده نشده
        if (empty($incoming['US']) && !empty($current['US'])) {
            $incoming['US'] = $current['US'];
        }

        if (!saveData($dataFile, $incoming)) J(500, ['ok' => false, 'error' => 'write_failed']);
        J(200, ['ok' => true]);
    }

    if ($action === 'status') {
        $data = loadData($dataFile);
        J(200, [
            'ok' => true,
            'has_data' => $data !== null,
            'users' => is_array($data) && isset($data['US']) ? count($data['US']) : 0,
            'writable' => is_writable(dirname($dataFile)) || (is_file($dataFile) && is_writable($dataFile)),
        ]);
    }

    J(400, ['ok' => false, 'error' => 'unknown_action']);
} catch (Throwable $e) {
    J(500, ['ok' => false, 'error' => 'server_error']);
}
