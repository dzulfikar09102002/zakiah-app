-- =============================================================================
-- Menu "Rekonsiliasi Stok" (header Stok): monitoring selisih stok vs riwayat pergerakan.
-- Hanya membaca, tanpa tabel baru. Target: MySQL 8, dijalankan manual. Aman dijalankan ulang.
-- Hak Akses lama tidak otomatis dapat; centang di Kelola Akses.
-- =============================================================================

INSERT INTO `menu_submenus` (`code`, `name`, `route_name`)
SELECT 'stock-reconciliation', 'Rekonsiliasi Stok', 'stock-reconciliations.index'
WHERE NOT EXISTS (SELECT 1 FROM `menu_submenus` WHERE `code` = 'stock-reconciliation');

INSERT INTO `menu_header_details` (`menu_header_id`, `menu_submenu_id`, `menu_group_id`, `seq`)
SELECT h.`id`, s.`id`, NULL, 40
FROM `menu_headers` h
JOIN `menu_submenus` s ON s.`code` = 'stock-reconciliation'
WHERE h.`code` = 'stok'
  AND NOT EXISTS (SELECT 1 FROM `menu_header_details` d WHERE d.`menu_submenu_id` = s.`id`);

INSERT INTO `menu_actions` (`menu_submenu_id`, `code`, `name`, `seq`)
SELECT s.`id`, 'view', 'Lihat', 10
FROM `menu_submenus` s
WHERE s.`code` = 'stock-reconciliation'
  AND NOT EXISTS (SELECT 1 FROM `menu_actions` x WHERE x.`menu_submenu_id` = s.`id` AND x.`code` = 'view');

INSERT INTO `menu_action_routes` (`menu_action_id`, `route_name`)
SELECT a.`id`, r.`route_name`
FROM `menu_actions` a
JOIN `menu_submenus` s ON s.`id` = a.`menu_submenu_id` AND s.`code` = 'stock-reconciliation'
JOIN (SELECT 'stock-reconciliations.index' AS `route_name`
      UNION ALL SELECT 'stock-reconciliations.logs') r
WHERE a.`code` = 'view'
  AND NOT EXISTS (SELECT 1 FROM `menu_action_routes` x WHERE x.`route_name` = r.`route_name`);

-- =============================================================================
-- ROLLBACK: hapus tanda komentar bila perlu.
-- =============================================================================
-- DELETE ram FROM `access_role_menu_actions` ram
--   JOIN `menu_actions` a ON a.`id` = ram.`menu_action_id`
--   JOIN `menu_submenus` s ON s.`id` = a.`menu_submenu_id` WHERE s.`code` = 'stock-reconciliation';
-- DELETE r FROM `menu_action_routes` r
--   JOIN `menu_actions` a ON a.`id` = r.`menu_action_id`
--   JOIN `menu_submenus` s ON s.`id` = a.`menu_submenu_id` WHERE s.`code` = 'stock-reconciliation';
-- DELETE a FROM `menu_actions` a
--   JOIN `menu_submenus` s ON s.`id` = a.`menu_submenu_id` WHERE s.`code` = 'stock-reconciliation';
-- DELETE d FROM `menu_header_details` d
--   JOIN `menu_submenus` s ON s.`id` = d.`menu_submenu_id` WHERE s.`code` = 'stock-reconciliation';
-- DELETE FROM `menu_submenus` WHERE `code` = 'stock-reconciliation';
