# Display Antrian Poliklinik — SIMRS Khanza

Layar display antrian per poliklinik untuk SIMRS Khanza. Satu layar (TV/monitor) menampilkan
sampai 4 panel poli: nomor yang sedang dipanggil dalam ukuran besar, daftar pasien yang belum
dipanggil di bawahnya, running text, dan pengumuman suara Bahasa Indonesia lewat Web Speech API.

Aplikasi ini hanya **membaca** data registrasi SIMRS dan **menulis satu baris** ke
`antrian_panggil_ralan` saat operator menekan Panggil — tabel yang sama yang sudah dipakai
aplikasi Kasir Ralan (`simrskhanza`, `DlgKasirRalan.java`).

## Fitur

- 1–4 panel poli per layar, ukuran huruf menyesuaikan otomatis.
- Nomor panggilan besar + nama pasien, daftar tunggu di bawah (maks. 10 baris; lebih dari itu
  daftar bergerak sendiri dan berhenti saat kursor di atasnya).
- Panggilan suara: bel, nomor dibaca per digit, nama diucapkan, diulang 2x (bisa diatur).
- Panggil pasien berikutnya dari layar (tombol Panggil atau tombol angka `1`–`4`), atau panggil
  ulang pasien yang terlewat dengan mengklik namanya.
- Polling 3 detik, jadi panggilan dari Kasir Ralan (aplikasi Java) ikut tampil dan diumumkan.
- Nama rumah sakit + logo diambil langsung dari tabel `setting` SIMRS, running text dari `runtext`.
- Login operator untuk aksi panggil (layar tetap bisa menampilkan tanpa login).
- Halaman `mapping.php` untuk mengatur area display dan poli mana masuk ke area mana.
- Kiosk: layar penuh (`F`), header menghilang saat idle, Wake Lock agar layar tidak tidur.
- Jejak audit panggilan (operator, IP, poli, pasien) ke `antrian_panggil_audit`.

## Struktur repositori

| Berkas | Keterangan |
|---|---|
| `prototype/index.html` | Layar display (HTML+CSS+JS satu berkas). Dibuka lewat `file://` = mode contoh dengan data mock; lewat web server = mode SIMRS. |
| `prototype/api.php` | Endpoint JSON: `meta`, `status`, `session`, `panggil`. |
| `prototype/login.php` | Form login operator (POST + CSRF, pembatas percobaan per IP). |
| `prototype/logout.php` | Hapus sesi operator (POST + CSRF). |
| `prototype/mapping.php` | Kelola area display & mapping poli → display. Wajib login. |
| `prototype/config.php` | Semua pengaturan: interval polling, jumlah panel, suara, akun operator, keamanan. |
| `prototype/inc/bootstrap.php` | Fondasi: session, header keamanan, koneksi DB, helper JSON/CSRF/throttle/audit. |
| `prototype/.htaccess` | Header keamanan untuk berkas statis; blokir `config.php`, `*.sql`, `*.md`. |
| `prototype/conf.local.php` | Koneksi DB untuk uji lokal saja. **Jangan diunggah ke server.** |
| `prototype/sql/local-fixture.sql` | Data uji lokal (DROP + CREATE `antrianpoli_test`). **Jangan dijalankan di database produksi.** |
| `sql/production.sql` | Tambahan untuk server: tabel `antrian_panggil_audit` + index opsional. |
| `prototype/README.md` | Catatan ringkas lama; dokumen utama ada di berkas ini. |

## Kebutuhan

- PHP 8.1+ (diuji pada PHP 8.4) dengan ekstensi `mysqli` dan `session` — biasanya sudah ada di
  paket Laragon/XAMPP yang dipakai SIMRS.
- MySQL/MariaDB milik SIMRS Khanza.
- Apache dengan `mod_headers` (opsional; kalau tidak ada, header keamanan tetap dikirim oleh
  `api.php`/`login.php`/`mapping.php`, hanya berkas statis yang tidak).
- Browser: Chrome/Edge terbaru. Untuk suara perlu paket suara **Bahasa Indonesia** terpasang di
  sistem operasi (Windows: Settings → Time & language → Speech → Add voices).

## Cara kerja

1. `index.html` memanggil `api.php?action=meta` (identitas RS, logo, setting) dan
   `api.php?action=status` (poli, panggilan terakhir, daftar tunggu) lalu mengulanginya tiap
   3 detik.
2. Data poli diambil dari `antrian_poli_display` → `poliklinik`, daftar tunggu dari
   `reg_periksa` + `pasien` dengan `tgl_registrasi = CURDATE()` dan `stts = 'Belum'`.
3. Tombol **Panggil** mengirim `POST api.php?action=panggil` berisi `no_rawat` pasien berikutnya.
   `api.php` menjalankan urutan yang sama dengan `BtnPanggilPasienActionPerformed()` di
   `DlgKasirRalan.java`:
   - ambil `no_reg`, `nm_pasien`, `nm_poli` dari `reg_periksa` + `pasien` untuk hari ini;
   - cari `kd_display` di `antrian_poli_display` berdasarkan `kd_poli`
     (bila belum dipetakan: "Poli ini belum dikonfigurasi ke display manapun…");
   - `INSERT INTO antrian_panggil_ralan (no_rawat, nm_pasien, no_reg, nm_poli, kd_display)`.
4. Layar mendeteksi baris baru dan mengumumkannya. Pasien tetap ada di daftar dengan tanda
   "sudah dipanggil" selama `stts` masih `Belum`; nama hilang setelah Kasir Ralan mengubah
   `stts` menjadi `Sudah`.

### Endpoint API

| Permintaan | Fungsi |
|---|---|
| `GET api.php?action=meta[&display=D01]` | Identitas RS, logo (base64), running text, setting tampilan, status login + token CSRF. |
| `GET api.php?action=status[&display=D01]` | Daftar poli untuk display ini + panggilan terakhir + daftar menunggu. |
| `GET api.php?action=session` | Status login operator + token CSRF. |
| `POST api.php?action=panggil` | Panggil pasien (`no_rawat`). Wajib login + CSRF bila diaktifkan di config. |

### Tabel yang dipakai

| Tabel | Akses |
|---|---|
| `reg_periksa`, `pasien`, `poliklinik`, `dokter` | baca (data registrasi hari ini) |
| `setting` | baca (`nama_instansi`, `logo`) |
| `runtext` | baca (teks berjalan bila `aktifkan = 'Yes'`) |
| `antrian_display` | baca + tulis (dari `mapping.php`) |
| `antrian_poli_display` | baca + tulis (dari `mapping.php`) |
| `antrian_panggil_ralan` | tulis (`INSERT` saat panggil), baca (panggilan terakhir) |
| `antrian_panggil_audit` | tulis; opsional, dibuat oleh `sql/production.sql` |

## Pasang di server SIMRS

1. Salin isi folder `prototype/` ke `<webroot-simrs>/webapps/antrianpoli/`.
   Jangan salin `conf.local.php` dan folder `sql/`.
2. Pastikan `../conf/conf.php` milik SIMRS ada (dipakai untuk koneksi DB lewat `bukakoneksi()`).
3. Jalankan `sql/production.sql` sekali di database SIMRS untuk membuat tabel audit.
4. Buat hash password operator baru, lalu ganti nilai `security.operators` di `config.php`:
   `php -r "echo password_hash('password-baru', PASSWORD_DEFAULT), PHP_EOL;"`
5. Sesuaikan `display` di `config.php` (kode area default layar ini) dan — bila perlu —
   `default_poli`, `poll_ms`, `max_poli`, `max_rows`, `speech`.
6. Buka `https://<server>/webapps/antrianpoli/mapping.php`, masuk sebagai operator, tambahkan
   area display (mis. `D01` — `Display Poli Lantai 1`), lalu petakan setiap poli ke area.
7. Buka `https://<server>/webapps/antrianpoli/index.html?display=D01` di browser layar, tekan `F`
   untuk layar penuh, lalu masuk sebagai operator bila panggilan dari layar diizinkan.
8. Uji satu panggilan, lalu pastikan barisnya masuk:
   `SELECT * FROM antrian_panggil_ralan ORDER BY id DESC LIMIT 3;`

## Uji lokal

1. Import data uji: `mysql -uroot < prototype/sql/local-fixture.sql`
2. Jalankan server dari folder `prototype/`: `php -S 127.0.0.1:8099 -t .`
3. Buka `http://127.0.0.1:8099/index.html?display=D01`
4. Masuk lewat `login.php` (akun di `config.php`), lalu klik **Panggil** pada salah satu panel:
   nomor pindah ke atas, daftar menunggu berkurang, suara berbunyi.
5. Periksa baris baru: `SELECT * FROM antrian_panggil_ralan ORDER BY id DESC LIMIT 3;`
6. Untuk sekadar melihat desain tanpa database, buka `prototype/index.html` langsung lewat
   `file://` — layar memakai data contoh dan tombol Panggil hanya mengubah tampilan.

Langkah 2–5 sudah diuji: `php -l` bersih untuk semua berkas PHP, `api.php?action=meta` dan
`api.php?action=status` mengembalikan data display `D01` beserta daftar poli dari database uji.

## Konfigurasi (`prototype/config.php`)

| Kunci | Arti |
|---|---|
| `display` | Kode area default bila URL dibuka tanpa `?display=`. |
| `poll_ms` | Interval polling status ke server (ms). Default 3000. |
| `max_poli` | Jumlah panel maksimum (1–4). |
| `max_rows` | Baris nama yang tampil sekaligus; lebih dari ini daftar bergerak. |
| `scroll_row_ms` | Kecepatan daftar bergerak (ms per baris). |
| `default_poli` | Poli yang dipilih otomatis saat layar pertama dibuka (kosongkan `[]` = 4 poli pertama yang dipetakan). |
| `speech` | `rate` (kecepatan bicara), `repeat` (jumlah ulangan), `chime` (bel sebelum pengumuman). |
| `accents` | Daftar warna panel, dipakai bergiliran. |
| `ticker_fallback` | Teks berjalan bila `runtext` kosong/tidak aktif. |
| `security.require_login` | Panggilan dari layar wajib login operator. |
| `security.allow_display_call` | `false` = layar hanya menampilkan, panggilan hanya dari Kasir Ralan. |
| `security.session_idle_min` | Sesi operator kedaluwarsa setelah N menit diam. |
| `security.call_min_interval_ms` | Jeda minimum antar panggilan. |
| `security.calls_per_min` | Batas panggilan per menit per sesi. |
| `security.login_max_attempts` / `login_window_s` | Pembatas percobaan login per IP. |
| `security.audit` | Catat setiap panggilan ke `antrian_panggil_audit` bila tabelnya ada. |
| `security.operators` | Daftar akun operator: `user => ['password' => hash, 'nama' => ...]`. Password wajib dari `password_hash()`. |

## Keamanan

- Session cookie `HttpOnly`, `SameSite=Strict`, `Secure` otomatis di HTTPS; sesi kedaluwarsa
  setelah idle.
- Semua aksi tulis (`panggil`, `save_map`, `add_area`, login, logout) memakai POST + token CSRF.
- Header `CSP`, `X-Frame-Options: DENY`, `nosniff`, `Referrer-Policy`, `Permissions-Policy`
  dikirim dari PHP dan dari `.htaccess`.
- `.htaccess` menolak akses langsung ke `config.php`, `*.sql`, dan `*.md`.
- `no_rawat` divalidasi dengan pola `dddd/dd/dd/dddddd` dan hanya pasien hari ini berstatus
  `Belum` yang bisa dipanggil.
- Query memakai `mysqli_real_escape_string` / prepared statement; pesan error SQL tidak pernah
  dikirim ke browser (hanya ke `error_log`).
- Catatan: `config.php` ikut tersimpan di repo ini dan berisi hash password bawaan
  (`Antrian#2026`). Ganti hash-nya sebelum dipakai di produksi — halaman login menampilkan
  peringatan selama hash bawaan masih dipakai.

## Panggilan dari Kasir Ralan

Layar tidak wajib dipakai untuk memanggil. Panggilan dari `DlgKasirRalan.java` menulis ke tabel
`antrian_panggil_ralan` yang sama, dan layar menampilkannya pada polling berikutnya.
Karena itu jalankan **satu layar per ruangan**: dua layar di ruangan yang sama akan
mengumumkan pasien yang sama dua kali.

## Troubleshooting

1. **"Display 'D01' belum terdaftar"** — buka `mapping.php`, tambahkan area dengan kode tersebut.
2. **"Poli ini belum dikonfigurasi ke display manapun"** — petakan poli ke area di `mapping.php`.
3. **Tombol Panggil tidak ada / "Hanya tampilan"** — `security.allow_display_call` bernilai
   `false`; ubah ke `true` bila panggilan dari layar diinginkan.
4. **"Sesi operator berakhir"** — login ulang lewat `login.php`; sesi habis karena idle.
5. **Tidak ada suara** — pastikan paket suara Bahasa Indonesia terpasang, buka panel pengaturan
   (ikon roda gigi) dan tekan **Tes suara**; browser juga butuh satu interaksi pengguna sebelum
   boleh bersuara.
6. **"Koneksi database gagal"** — `../conf/conf.php` tidak ditemukan atau kredensialnya salah;
   untuk uji lokal pakai `conf.local.php`.
7. **Layar menampilkan "offline"/"stale"** — cek akses ke `api.php` dari browser layar; status
   koneksi muncul di kiri bawah.
