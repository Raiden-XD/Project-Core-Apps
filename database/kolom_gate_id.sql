-- OPSIONAL: hanya untuk database LAMA yang dibuat dari dump sebelum kolom ini ada (dump terbaru sudah memuatnya).
-- Kode aplikasi (ticket_form.php, mro_workspace.php) memakai kolom crm_tickets.gate_id,
-- tetapi dump crm_mro_ticketing.sql belum memilikinya. Skrip ini menambahkannya HANYA bila belum ada,
-- jadi aman dijalankan pada database yang sudah punya kolom itu, dan berjalan di MySQL 8 maupun MariaDB.

SET @has_gate := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'crm_tickets' AND COLUMN_NAME = 'gate_id'
);
SET @ddl := IF(@has_gate = 0,
  'ALTER TABLE `crm_tickets` ADD COLUMN `gate_id` INT(11) NULL DEFAULT NULL AFTER `engine_scope`, ADD KEY `idx_crm_tickets_gate` (`gate_id`)',
  'SELECT ''kolom gate_id sudah ada'' AS info');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
