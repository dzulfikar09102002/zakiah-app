-- =============================================================================
-- Rekon stok saat hitung fisik (opname / penyesuaian / sesi SO).
-- system_correction = drift kolom product_location_stocks.stock terhadap riwayat
-- product_stock_movements yang ikut dibereskan saat dokumen disetujui.
-- Pergerakan stok = difference_stock + system_correction.
-- Target: MySQL 8, dijalankan manual SEBELUM deploy kode. Aman dijalankan ulang.
-- =============================================================================

SET @db = DATABASE();

SET @sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'product_opname_service_details' AND COLUMN_NAME = 'system_correction') = 0,
  'ALTER TABLE `product_opname_service_details` ADD COLUMN `system_correction` INT NOT NULL DEFAULT 0 COMMENT ''Koreksi drift stok vs riwayat saat disetujui'' AFTER `difference_stock`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'product_adjustment_stock_details' AND COLUMN_NAME = 'system_correction') = 0,
  'ALTER TABLE `product_adjustment_stock_details` ADD COLUMN `system_correction` INT NOT NULL DEFAULT 0 COMMENT ''Koreksi drift stok vs riwayat saat disetujui'' AFTER `difference_stock`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- =============================================================================
-- ROLLBACK: hapus tanda komentar bila perlu.
-- =============================================================================
-- ALTER TABLE `product_opname_service_details` DROP COLUMN `system_correction`;
-- ALTER TABLE `product_adjustment_stock_details` DROP COLUMN `system_correction`;
