-- Jalankan SEKALI di database SIMRS (opsional tetapi disarankan).
-- Audit panggilan: mencatat operator, IP, poli, dan pasien untuk setiap panggilan dari layar.
CREATE TABLE IF NOT EXISTS antrian_panggil_audit (
  id int(11) NOT NULL AUTO_INCREMENT,
  waktu datetime NOT NULL DEFAULT current_timestamp(),
  kd_display varchar(10) NOT NULL,
  kd_poli varchar(10) NOT NULL,
  no_rawat varchar(20) NOT NULL,
  no_reg varchar(20) NOT NULL,
  nm_pasien varchar(100) NOT NULL,
  oleh varchar(50) NOT NULL,
  ip varchar(45) NOT NULL,
  PRIMARY KEY (id),
  KEY idx_waktu (waktu),
  KEY idx_display (kd_display, waktu)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Index untuk query panggilan harian. Jalankan manual bila belum ada;
-- ALTER akan gagal jika index dengan nama sama sudah terpasang.
-- ALTER TABLE antrian_panggil_ralan
--   ADD INDEX idx_kd_display_waktu (kd_display, waktu_panggil);
