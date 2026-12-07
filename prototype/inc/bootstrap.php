<?php
/**
 * Fondasi aplikasi: konfigurasi, session, header keamanan, koneksi DB,
 * helper JSON/CSRF/auth/rate-limit/audit.
 *
 * Dipakai oleh api.php, login.php, logout.php.
 */
declare(strict_types=1);

/* jangan izinkan file ini diakses langsung lewat URL */
if (PHP_SAPI !== 'cli' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'bootstrap.php') {
    http_response_code(404);
    exit;
}

date_default_timezone_set('Asia/Jakarta');
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

$ROOT   = dirname(__DIR__);
$CONFIG = require $ROOT . '/config.php';
$SEC    = is_array($CONFIG['security'] ?? null) ? $CONFIG['security'] : [];

/* Koneksi SIMRS: conf.php HARUS di-include di scope global,
   karena bukakoneksi() membaca variabel $db_* sebagai global. */
$prodConf = $ROOT . '/../conf/conf.php';
if (is_file($prodConf)) {
    require_once $prodConf;
} else {
    require_once $ROOT . '/conf.local.php'; // hanya untuk uji lokal
}

/* ---------------- header keamanan ---------------- */
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cross-Origin-Opener-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; "
     . "style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; "
     . "font-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

/* ---------------- session ---------------- */
$cookiePath = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/';
if ($cookiePath === '//') $cookiePath = '/';

session_name((string)($SEC['session_name'] ?? 'antrianpoli_sid'));
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => $cookiePath,
    'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    'httponly' => true,
    'samesite' => 'Strict',
]);
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_start();

$idleMin = max(5, (int)($SEC['session_idle_min'] ?? 480));
if (isset($_SESSION['last_seen']) && (time() - (int)$_SESSION['last_seen']) > $idleMin * 60) {
    $_SESSION = [];
    session_regenerate_id(true);
}
$_SESSION['last_seen'] = time();

/* ---------------- koneksi database ---------------- */
function db(): mysqli
{
    static $k = null;
    if ($k instanceof mysqli) return $k;

    if (!function_exists('bukakoneksi')) {
        throw new RuntimeException('Fungsi bukakoneksi() tidak ditemukan.');
    }
    $k = bukakoneksi();
    mysqli_set_charset($k, 'utf8mb4');
    return $k;
}

/* ---------------- helper JSON ---------------- */
function json_out(array $payload, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function json_fail(string $message, int $code = 400, string $errorCode = ''): void
{
    json_out(['ok' => false, 'error' => $message, 'code' => $errorCode], $code);
}
function log_error(string $message): void
{
    error_log('[antrianpoli] ' . $message);
}

/* ---------------- CSRF ---------------- */
function csrf_token(): string
{
    if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}
function csrf_valid(): bool
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf'] ?? '';
    return is_string($sent) && $sent !== '' && hash_equals(csrf_token(), $sent);
}
function require_csrf(): void
{
    if (!csrf_valid()) {
        json_fail('Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.', 419, 'csrf');
    }
}

/* ---------------- operator ---------------- */
function operator(): ?array
{
    $op = $_SESSION['operator'] ?? null;
    return is_array($op) && !empty($op['user']) ? $op : null;
}
function require_operator(): array
{
    $op = operator();
    if ($op === null) {
        json_fail('Sesi operator berakhir. Silakan masuk kembali.', 401, 'auth');
    }
    return $op;
}
function verify_operator(string $user, string $pass): ?array
{
    global $CONFIG;
    $ops = $CONFIG['security']['operators'] ?? [];
    if (!is_array($ops) || $user === '' || !isset($ops[$user])) return null;

    $entry = $ops[$user];
    $hash  = is_array($entry) ? (string)($entry['password'] ?? '') : (string)$entry;
    $nama  = is_array($entry) ? (string)($entry['nama'] ?? $user) : $user;
    if ($hash === '' || !password_verify($pass, $hash)) return null;

    return ['user' => $user, 'nama' => $nama];
}

/* ---------------- pembatas percobaan login (per IP) ---------------- */
function login_file(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'antrianpoli-login-' . sha1($ip);
}
function login_blocked_seconds(): int
{
    $f = login_file();
    if (!is_file($f)) return 0;
    $d = json_decode((string)@file_get_contents($f), true) ?: [];
    return max(0, (int)($d['until'] ?? 0) - time());
}
function login_note_failure(): void
{
    global $SEC;
    $max    = max(3, (int)($SEC['login_max_attempts'] ?? 5));
    $window = max(60, (int)($SEC['login_window_s'] ?? 300));

    $f  = login_file();
    $fp = @fopen($f, 'c+');
    if (!$fp) return;
    if (!flock($fp, LOCK_EX)) { fclose($fp); return; }

    $raw = stream_get_contents($fp);
    $d   = json_decode($raw !== false ? $raw : '', true) ?: [];
    $now = time();
    $first = (int)($d['first'] ?? $now);
    $count = (int)($d['count'] ?? 0);
    if ($now - $first > $window) { $first = $now; $count = 0; }
    $count++;

    $out = ['count' => $count, 'first' => $first, 'until' => $count >= $max ? $now + $window : 0];
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($out));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
}
function login_clear_failures(): void
{
    @unlink(login_file());
}

/* ---------------- pembatas panggilan ---------------- */
function throttle_call(string $display): void
{
    global $SEC;
    $minMs = max(500, (int)($SEC['call_min_interval_ms'] ?? 1200));
    $now   = (int)round(microtime(true) * 1000);
    $key   = 'last_call_' . $display;
    if (isset($_SESSION[$key]) && ($now - (int)$_SESSION[$key]) < $minMs) {
        json_fail('Panggilan terlalu cepat. Tunggu sebentar.', 429, 'too_fast');
    }

    $maxPerMin = max(5, (int)($SEC['calls_per_min'] ?? 30));
    $times = is_array($_SESSION['call_times'] ?? null) ? $_SESSION['call_times'] : [];
    $times = array_values(array_filter($times, fn($t) => is_int($t) && $t > time() - 60));
    if (count($times) >= $maxPerMin) {
        json_fail('Terlalu banyak panggilan dalam satu menit.', 429, 'rate_limited');
    }

    $times[] = time();
    $_SESSION['call_times'] = $times;
    $_SESSION[$key] = $now;
}

/* ---------------- audit ---------------- */
function audit_available(): bool
{
    static $has = null;
    if ($has !== null) return $has;
    try {
        $r = db()->query("SHOW TABLES LIKE 'antrian_panggil_audit'");
        $has = $r instanceof mysqli_result && $r->num_rows > 0;
    } catch (Throwable $e) {
        $has = false;
    }
    return $has;
}
function audit_call(array $row, string $display, string $oleh): void
{
    if (!audit_available()) return;
    try {
        $stmt = db()->prepare(
            "INSERT INTO antrian_panggil_audit
                (kd_display, kd_poli, no_rawat, no_reg, nm_pasien, oleh, ip)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        $stmt->bind_param(
            'ssssss' . 's',
            $display,
            $row['kd_poli'],
            $row['no_rawat'],
            $row['no_reg'],
            $row['nm_pasien'],
            $oleh,
            $ip
        );
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        log_error('audit gagal: ' . $e->getMessage());
    }
}

/* ---------------- util ---------------- */
function str_or(string $value, string $fallback = ''): string
{
    $v = trim($value);
    return $v !== '' ? $v : $fallback;
}
