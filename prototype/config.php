<?php
/**
 * Konfigurasi display antrian poli.
 * Ubah nilai di sini; tidak perlu menyentuh api.php atau index.html.
 */
return [
    /* Kode display yang dipakai bila URL dibuka tanpa ?display=... */
    'display' => 'D01',

    /* Interval pengambilan data ke server (milidetik). 3000 = 3 detik. */
    'poll_ms' => 3000,

    /* Jumlah panel poli maksimum yang bisa ditampilkan (1-4). */
    'max_poli' => 4,

    /* Maksimal baris nama yang tampil sekaligus. Lebih dari ini daftar bergerak (loop). */
    'max_rows' => 10,

    /* Waktu per baris saat daftar bergerak (milidetik). */
    'scroll_row_ms' => 1500,

    /*
     * Poli yang dipilih otomatis saat layar pertama kali dibuka.
     * Kode poli mengikuti tabel poliklinik (kd_poli).
     * Kosongkan [] untuk memakai 4 poli pertama yang dipetakan ke display.
     */
    'default_poli' => ['INT', 'U0002', 'U0004', 'U0006'],

    /* Pengaturan suara panggilan (Web Speech API di Chrome). */
    'speech' => [
        'rate'   => 0.92,   // kecepatan bicara
        'repeat' => 2,      // berapa kali nomor diulang
        'chime'  => true,   // bunyi bel sebelum pengumuman
    ],

    /* Warna panel, dipakai bergiliran sesuai urutan poli. */
    'accents' => ['#34d399', '#38bdf8', '#fbbf24', '#c084fc', '#fb7185', '#22d3ee', '#a3e635', '#f97316'],

    /* Teks berjalan bila tabel runtext kosong atau tidak aktif. */
    'ticker_fallback' => 'Selamat datang, mohon menunggu nomor antrian Anda dipanggil.',

    /* ================= KEAMANAN ================= */
    'security' => [
        /* Panggilan dari layar wajib login operator (disarankan true). */
        'require_login' => true,

        /* Izinkan panggilan dari layar. false = layar hanya menampilkan,
           panggilan hanya dari Kasir Ralan (aplikasi Java). */
        'allow_display_call' => true,

        'session_name' => 'antrianpoli_sid',
        'session_idle_min' => 480,          // sesi kedaluwarsa setelah 8 jam diam
        'call_min_interval_ms' => 1200,     // jeda minimum antar panggilan
        'calls_per_min' => 30,              // batas panggilan per menit per sesi
        'login_max_attempts' => 5,
        'login_window_s' => 300,
        'audit' => true,                    // catat panggilan ke antrian_panggil_audit

        /*
         * Akun operator. Password WAJIB dibuat dengan password_hash().
         * Ganti sebelum dipakai di produksi:
         *   php -r "echo password_hash('password-baru', PASSWORD_DEFAULT);"
         *
         * Kosongkan [] untuk mematikan login (layar hanya menampilkan).
         */
        'operators' => [
            'operator' => [
                'password' => '$2y$12$HRvtTr8Q/VndRlFXCFyAZOD2fMERA4Gyo3uLOFtJdoh3xpDn2o.I6',
                'nama' => 'Operator Poli',
            ],
        ],
    ],
];
