# Prototype → lihat README utama

Dokumentasi lengkap aplikasi ada di [`../README.md`](../README.md): fitur, cara kerja, endpoint
API, pasang di server SIMRS, uji lokal, konfigurasi, keamanan, dan troubleshooting.

Catatan singkat untuk folder ini:

- `index.html` dibuka lewat `file://` = mode contoh (data mock); lewat web server = mode SIMRS.
- `conf.local.php` hanya untuk uji lokal (database `antrianpoli_test`), jangan diunggah.
- `sql/local-fixture.sql` melakukan DROP + CREATE `antrianpoli_test`, jangan dijalankan di
  database produksi.
- Untuk server, salin semua berkas PHP/HTML di folder ini ke `webapps/antrianpoli/`, kecuali
  `conf.local.php` dan folder `sql/`.
