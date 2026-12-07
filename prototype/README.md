# Display Antrian Poliklinik

> Versi produksi ada di `C:\laragon\www\webapps\antrianpoli` (index.html + api.php + config.php).
> Folder ini dipakai untuk desain/mock (`file://`) dan uji lokal dengan database `antrianpoli_test`.

Layar display antrian per poli untuk SIMRS Khanza: maksimal 4 panel, nomor besar di atas,
daftar nama yang belum dipanggil di bawah, panggilan suara Web Speech API.

## Isi folder

| Berkas | Keterangan |
|---|---|
| `index.html` | Layar display. Dibuka `file://` = mode contoh (data mock). Dibuka lewat web server = mode SIMRS. |
| `api.php` | Endpoint `meta`, `status`, dan `panggil`. Di server memakai `../conf/conf.php` milik SIMRS. |
| `conf.local.php` | Koneksi database untuk uji lokal saja. Tidak dipakai di server, jangan diunggah. |
| `sql/local-fixture.sql` | Data uji lokal (DROP + CREATE `antrianpoli_test`). Jangan dijalankan di database produksi. |

## Uji lokal

1. Import data uji: `mysql -uroot < sql/local-fixture.sql`
2. Jalankan server: `php -S 127.0.0.1:8099 -t .`
3. Buka `http://127.0.0.1:8099/index.html?display=D01`
4. Klik **Panggil** pada salah satu panel; nomor pindah ke atas, daftar menunggu berkurang.
5. Periksa baris baru: `SELECT * FROM antrian_panggil_ralan ORDER BY id DESC LIMIT 3;`

## Pasang di SIMRS

1. Salin `index.html` dan `api.php` ke `webapps/antrianpoli/`.
2. Pastikan tabel `antrian_display`, `antrian_poli_display`, dan `antrian_panggil_ralan` sudah ada (lihat `sik_alter.sql`).
3. Daftarkan display dan mapping poli di `webapps/antrian_kasir_ralan/mapping.php` (contoh kode `D01`).
4. Buka `https://<server>/webapps/antrianpoli/index.html?display=D01`.
5. Jangan menyalin `conf.local.php` dan folder `sql/` ke server.

## Mekanisme panggilan (sama dengan DlgKasirRalan.java)

Tombol **Panggil** mengirim `POST api.php?action=panggil` dengan `no_rawat` pasien berikutnya.
`api.php` menjalankan urutan yang sama dengan `BtnPanggilPasienActionPerformed()`:

1. Ambil `no_reg`, `nm_pasien`, `nm_poli` dari `reg_periksa` + `pasien` untuk hari ini.
2. Cari `kd_display` di `antrian_poli_display` berdasarkan `kd_poli`.
   Bila belum dipetakan: "Poli ini belum dikonfigurasi ke display manapun...".
3. `INSERT INTO antrian_panggil_ralan (no_rawat, nm_pasien, no_reg, nm_poli, kd_display)`.

Layar melakukan polling `status` tiap 3 detik, sehingga panggilan yang dibuat dari
Kasir Ralan (aplikasi Java) ikut tampil dan diumumkan di layar ini.

Pasien yang sudah dipanggil tetap berada di daftar (bertanda “sudah dipanggil”) selama
`stts` masih `Belum`. Tombol Panggil mengambil pasien berikutnya yang belum pernah
dipanggil; klik nama pada daftar untuk memanggil ulang pasien yang terlewat. Nama baru
hilang setelah `stts` diubah menjadi `Sudah` di Kasir Ralan.

Daftar dibatasi 10 baris (config `max_rows`). Bila pasien menunggu lebih banyak, daftar
bergerak sendiri (loop) dengan kecepatan `scroll_row_ms`; ukuran huruf tetap dan daftar
berhenti sementara saat kursor di atasnya.

## Catatan

- Suara: Web Speech API `id-ID`, angka dibaca per digit, nama di-lowercase agar tidak dieja.
  Chrome butuh paket suara Bahasa Indonesia; bila tidak ada, panel pengaturan menampilkan
  peringatan dan tombol Tes suara.
- `antrian_panggil_ralan` sudah dipakai display lama (`antrian_kasir_ralan`). Jalankan
  hanya satu layar per ruangan agar pengumuman tidak dobel.
