<?php
/**
 * API display antrian poli.
 * Produksi : letakkan folder ini di webapps/antrianpoli/  -> memakai ../conf/conf.php
 * Uji lokal: prototype/conf.local.php (dibuat otomatis, jangan diunggah ke server)
 *
 * Panggilan pasien memakai mekanisme yang sama dengan
 * src/simrskhanza/DlgKasirRalan.java -> BtnPanggilPasienActionPerformed():
 *   1. ambil no_reg / nm_pasien / nm_poli dari reg_periksa + pasien
 *   2. cari kd_display dari antrian_poli_display berdasarkan kd_poli
 *   3. INSERT INTO antrian_panggil_ralan
 *
 * GET  api.php?action=meta&display=D01
 * GET  api.php?action=status&display=D01
 * POST api.php?action=panggil   {"no_rawat":"2026/12/07/000005","display":"D01"}
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Jakarta');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

$prodConf = __DIR__ . '/../conf/conf.php';
if (is_file($prodConf)) {
    require_once $prodConf;
} else {
    require_once __DIR__ . '/conf.local.php';
}

$config = is_file(__DIR__ . '/config.php') ? (array)require __DIR__ . '/config.php' : [];

function out(array $payload, int $code = 200): void {
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(string $message, int $code = 400, string $errorCode = ''): void {
    out(['ok' => false, 'error' => $message, 'code' => $errorCode], $code);
}

try {
    $kon = bukakoneksi();
} catch (Throwable $e) {
    fail('Koneksi database gagal: ' . $e->getMessage(), 500);
}
mysqli_set_charset($kon, 'utf8mb4');

/* ---------- parameter display ---------- */
$display = strtoupper(trim((string)($_GET['display'] ?? $_POST['display'] ?? '')));
if ($display === '') {
    $display = strtoupper(trim((string)($config['display'] ?? '')));
}
if ($display === '' || !preg_match('/^[A-Z0-9_-]{1,10}$/', $display)) {
    fail('Kode display belum diatur. Isi "display" di config.php atau buka dengan ?display=D01.', 400, 'display_missing');
}
$dEsc = mysqli_real_escape_string($kon, $display);
$res  = mysqli_query($kon, "SELECT kd_display, nm_display FROM antrian_display WHERE kd_display='$dEsc'");
if (!$res || mysqli_num_rows($res) === 0) {
    fail("Display '$display' belum terdaftar. Tambahkan lebih dulu di mapping.php.", 404, 'display_unknown');
}
$displayRow = mysqli_fetch_assoc($res);

$action = (string)($_GET['action'] ?? 'status');

/* ---------- meta: identitas RS, running text ---------- */
if ($action === 'meta') {
    $hospital = ['name' => '', 'logo' => ''];
    $r = mysqli_query($kon, "SELECT nama_instansi, logo FROM setting LIMIT 1");
    if ($r && ($row = mysqli_fetch_assoc($r))) {
        $hospital['name'] = (string)$row['nama_instansi'];
        if (!empty($row['logo'])) {
            $info = @getimagesizefromstring($row['logo']);
            $mime = $info['mime'] ?? 'image/png';
            $hospital['logo'] = 'data:' . $mime . ';base64,' . base64_encode($row['logo']);
        }
    }
    $runtext = '';
    $r = @mysqli_query($kon, "SELECT teks FROM runtext WHERE aktifkan='Yes' LIMIT 1");
    if ($r && ($row = mysqli_fetch_assoc($r))) {
        $runtext = trim((string)$row['teks']);
    }
    out([
        'ok' => true,
        'display' => $displayRow,
        'hospital' => $hospital,
        'runtext' => $runtext,
        'settings' => [
            'poll_ms' => max(1000, (int)($config['poll_ms'] ?? 3000)),
            'max_poli' => max(1, min(4, (int)($config['max_poli'] ?? 4))),
            'max_rows' => max(1, min(20, (int)($config['max_rows'] ?? 10))),
            'scroll_row_ms' => max(600, min(6000, (int)($config['scroll_row_ms'] ?? 1500))),
            'default_poli' => array_values(array_filter((array)($config['default_poli'] ?? []), 'is_string')),
            'speech' => [
                'rate'   => isset($config['speech']['rate']) ? (float)$config['speech']['rate'] : 0.92,
                'repeat' => max(1, min(3, (int)($config['speech']['repeat'] ?? 2))),
                'chime'  => !isset($config['speech']['chime']) || (bool)$config['speech']['chime'],
            ],
            'accents' => array_values((array)($config['accents'] ?? [])),
            'ticker_fallback' => (string)($config['ticker_fallback'] ?? ''),
        ],
    ]);
}

/* ---------- status: poli + panggilan terakhir + daftar menunggu ---------- */
if ($action === 'status') {
    $polis = [];
    $order = [];
    $sql = "SELECT pk.kd_poli, pk.nm_poli,
                   GROUP_CONCAT(DISTINCT d.nm_dokter ORDER BY d.nm_dokter SEPARATOR ', ') AS dokter
            FROM antrian_poli_display apd
            JOIN poliklinik pk ON pk.kd_poli = apd.kd_poli
            LEFT JOIN reg_periksa r ON r.kd_poli = pk.kd_poli
                 AND r.tgl_registrasi = CURDATE() AND r.stts = 'Belum'
            LEFT JOIN dokter d ON d.kd_dokter = r.kd_dokter
            WHERE apd.kd_display = '$dEsc'
            GROUP BY pk.kd_poli, pk.nm_poli
            ORDER BY pk.nm_poli";
    $r = mysqli_query($kon, $sql);
    if (!$r) fail('Query daftar poli gagal: ' . mysqli_error($kon), 500);
    while ($row = mysqli_fetch_assoc($r)) {
        $kd = $row['kd_poli'];
        $order[] = $kd;
        $polis[$kd] = [
            'kd' => $kd,
            'nm' => $row['nm_poli'],
            'dokter' => trim((string)$row['dokter']),
            'called' => null,
            'waiting' => [],
        ];
    }
    if (!$polis) {
        out(['ok' => true, 'polis' => [], 'server' => date('Y-m-d H:i:s')]);
    }

    /* panggilan terakhir per poli, hanya untuk display ini, hari ini */
    $sql = "SELECT t.id, t.no_rawat, t.no_reg, t.nm_pasien, t.nm_poli, t.waktu_panggil
            FROM antrian_panggil_ralan t
            JOIN (
                SELECT nm_poli AS nm, MAX(id) AS mid
                FROM antrian_panggil_ralan
                WHERE kd_display = '$dEsc' AND DATE(waktu_panggil) = CURDATE()
                GROUP BY nm_poli
            ) m ON m.mid = t.id";
    $r = mysqli_query($kon, $sql);
    if (!$r) fail('Query panggilan gagal: ' . mysqli_error($kon), 500);
    while ($row = mysqli_fetch_assoc($r)) {
        foreach ($polis as $kd => $p) {
            if ($p['nm'] === $row['nm_poli']) {
                $polis[$kd]['called'] = [
                    'id' => (int)$row['id'],
                    'no' => $row['no_reg'],
                    'nm' => $row['nm_pasien'],
                    'no_rawat' => $row['no_rawat'],
                    'waktu' => $row['waktu_panggil'],
                ];
            }
        }
    }

    /* daftar menunggu: stts Belum; yang sudah dipanggil tetap tampil
       sampai statusnya diubah menjadi Sudah di Kasir Ralan.
       Hanya pasien yang sedang tampil di nomor besar yang tidak diulang. */
    $in = implode(',', array_map(
        fn($kd) => "'" . mysqli_real_escape_string($kon, $kd) . "'",
        array_keys($polis)
    ));
    $sql = "SELECT r.kd_poli, r.no_rawat, r.no_reg, r.jam_reg, p.nm_pasien,
                   EXISTS (
                       SELECT 1 FROM antrian_panggil_ralan a
                       WHERE a.no_rawat = r.no_rawat AND DATE(a.waktu_panggil) = CURDATE()
                   ) AS sudah_dipanggil
            FROM reg_periksa r
            JOIN pasien p ON p.no_rkm_medis = r.no_rkm_medis
            WHERE r.tgl_registrasi = CURDATE()
              AND r.stts = 'Belum'
              AND r.kd_poli IN ($in)
            ORDER BY r.kd_poli, r.no_reg + 0, r.jam_reg
            LIMIT 1000";
    $r = mysqli_query($kon, $sql);
    if (!$r) fail('Query daftar tunggu gagal: ' . mysqli_error($kon), 500);
    while ($row = mysqli_fetch_assoc($r)) {
        $kd = $row['kd_poli'];
        if (!isset($polis[$kd])) continue;
        $cur = $polis[$kd]['called'];
        if ($cur !== null && $cur['no_rawat'] === $row['no_rawat']) continue;
        $polis[$kd]['waiting'][] = [
            'no_rawat' => $row['no_rawat'],
            'no' => $row['no_reg'],
            'nm' => $row['nm_pasien'],
            'jam' => substr((string)$row['jam_reg'], 0, 5),
            'dipanggil' => (int)$row['sudah_dipanggil'] === 1,
        ];
    }

    $list = [];
    foreach ($order as $kd) $list[] = $polis[$kd];
    out(['ok' => true, 'polis' => $list, 'server' => date('Y-m-d H:i:s')]);
}

/* ---------- panggil: replika BtnPanggilPasienActionPerformed ---------- */
if ($action === 'panggil') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        fail('Gunakan POST untuk memanggil pasien.', 405);
    }
    $body = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($body)) $body = $_POST;
    $noRawat = trim((string)($body['no_rawat'] ?? ''));
    if (!preg_match('#^\d{4}/\d{2}/\d{2}/\d{6}$#', $noRawat)) {
        fail('no_rawat tidak valid.', 400, 'bad_no_rawat');
    }
    $e = mysqli_real_escape_string($kon, $noRawat);
    $r = mysqli_query($kon, "SELECT r.no_rawat, r.no_reg, r.kd_poli, r.kd_dokter, r.stts,
                                    p.nm_pasien, pk.nm_poli
                             FROM reg_periksa r
                             JOIN pasien p ON p.no_rkm_medis = r.no_rkm_medis
                             JOIN poliklinik pk ON pk.kd_poli = r.kd_poli
                             WHERE r.no_rawat = '$e' AND r.tgl_registrasi = CURDATE()
                             LIMIT 1");
    if (!$r || !($reg = mysqli_fetch_assoc($r))) {
        fail('Pasien tidak ditemukan pada registrasi hari ini.', 404, 'reg_not_found');
    }
    if ($reg['stts'] !== 'Belum') {
        fail("Pasien sudah berstatus '{$reg['stts']}', tidak bisa dipanggil.", 409, 'not_waiting');
    }

    /* kd_display dari mapping poli — persis seperti aplikasi kasir */
    $ke = mysqli_real_escape_string($kon, (string)$reg['kd_poli']);
    $r = mysqli_query($kon, "SELECT kd_display FROM antrian_poli_display WHERE kd_poli='$ke' LIMIT 1");
    $kdDisplay = ($r && ($row = mysqli_fetch_assoc($r))) ? (string)$row['kd_display'] : '';
    if ($kdDisplay === '') {
        fail('Poli ini belum dikonfigurasi ke display manapun. Silahkan atur di mapping.php terlebih dahulu.',
             409, 'no_mapping');
    }

    $stmt = mysqli_prepare($kon,
        "INSERT INTO antrian_panggil_ralan (no_rawat, nm_pasien, no_reg, nm_poli, kd_display)
         VALUES (?, ?, ?, ?, ?)");
    $nmPasien = (string)$reg['nm_pasien'];
    $noReg    = (string)$reg['no_reg'];
    $nmPoli   = (string)$reg['nm_poli'];
    mysqli_stmt_bind_param($stmt, 'sssss', $noRawat, $nmPasien, $noReg, $nmPoli, $kdDisplay);
    if (!mysqli_stmt_execute($stmt)) {
        fail('Gagal menyimpan panggilan: ' . mysqli_stmt_error($stmt), 500);
    }
    $id = mysqli_insert_id($kon);
    mysqli_stmt_close($stmt);

    out([
        'ok' => true,
        'id' => (int)$id,
        'no' => $noReg,
        'nm' => $nmPasien,
        'nm_poli' => $nmPoli,
        'kd_display' => $kdDisplay,
        'warning' => $kdDisplay === $display
            ? null
            : "Poli ini terhubung ke display $kdDisplay, bukan $display.",
    ]);
}

fail('Aksi tidak dikenal: ' . $action, 400, 'bad_action');
