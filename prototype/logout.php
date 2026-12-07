<?php
/**
 * Keluar dari sesi operator. Hanya menerima POST + token CSRF.
 */
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST', true, 405);
    header('Location: index.html');
    exit;
}

$display = strtoupper(trim((string)($_POST['display'] ?? '')));
$back = 'index.html' . (preg_match('/^[A-Z0-9_-]{1,10}$/', $display) ? '?display=' . rawurlencode($display) : '');

if (!csrf_valid()) {
    header('Location: ' . $back);
    exit;
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', (bool)$p['secure'], (bool)$p['httponly']);
}
session_destroy();

header('Location: ' . $back);
exit;
