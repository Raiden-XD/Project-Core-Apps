-- Tabel tambahan untuk hosting stateless (Vercel/Docker). Aman dijalankan berulang.
-- Jalankan SEKALI pada database aplikasi, setelah crm_mro_ticketing (1).sql diimpor.

-- Session login (SESSION_DRIVER=db)
CREATE TABLE IF NOT EXISTS `app_sessions` (
  `id`         VARCHAR(128)  NOT NULL,
  `data`       MEDIUMBLOB    NOT NULL,
  `expires_at` INT UNSIGNED  NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_app_sessions_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Lampiran tiket (pengganti folder uploads/)
CREATE TABLE IF NOT EXISTS `uploaded_files` (
  `filename`    VARCHAR(255)  NOT NULL,
  `mime_type`   VARCHAR(127)  NOT NULL,
  `size_bytes`  INT UNSIGNED  NOT NULL,
  `uploaded_by` INT           NULL,
  `content`     MEDIUMBLOB    NOT NULL,
  `created_at`  TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`filename`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
