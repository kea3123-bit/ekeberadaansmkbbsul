-- Additive only. Does not modify/drop existing users, attendance, or public holidays.
CREATE TABLE IF NOT EXISTS cuti_sekolah (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tarikh_mula DATE NOT NULL,
  tarikh_akhir DATE NOT NULL,
  nama VARCHAR(160) NOT NULL,
  aktif TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY(id),
  KEY ix_cuti_sekolah_range(aktif,tarikh_mula,tarikh_akhir)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
