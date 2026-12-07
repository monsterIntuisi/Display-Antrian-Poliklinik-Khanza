<?php
/**
 * Konfigurasi database HANYA untuk uji lokal (php -S / Laragon).
 * Di server, api.php otomatis memakai ../conf/conf.php milik SIMRS
 * sehingga file ini tidak terpakai. Jangan diunggah ke hosting produksi.
 *
 * Bisa dioverride lewat environment variable:
 *   ANTRIAN_DB_HOST, ANTRIAN_DB_USER, ANTRIAN_DB_PASS, ANTRIAN_DB_NAME
 */
function bukakoneksi()
{
    $host = getenv('ANTRIAN_DB_HOST') ?: '127.0.0.1';
    $user = getenv('ANTRIAN_DB_USER') ?: 'root';
    $pass = getenv('ANTRIAN_DB_PASS') ?: '';
    $name = getenv('ANTRIAN_DB_NAME') ?: 'antrianpoli_test';

    $k = @mysqli_connect($host, $user, $pass, $name);
    if (!$k) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Koneksi DB lokal gagal: ' . mysqli_connect_error()]);
        exit;
    }
    return $k;
}
