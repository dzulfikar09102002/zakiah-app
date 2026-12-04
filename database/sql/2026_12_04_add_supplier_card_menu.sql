-- =============================================================================
-- Menu "Kartu Supplier" (Laporan > Stok) + Hak Akses-nya.
-- Target : MySQL 8.4, dijalankan manual setelah 2026_11_06_create_menu_access_tables.sql.
-- Aman dijalankan ulang (INSERT ... SELECT ... WHERE NOT EXISTS).
--
-- Hak Akses yang sudah ada TIDAK otomatis mendapat menu ini; centang di Kelola Akses.
-- Pemilik Usaha selalu bisa membuka (MenuAccessService::isOwner).
-- =============================================================================

INSERT INTO `menu_submenus` (`code`, `name`, `route_name`)
SELECT 'supplier-cards', 'Kartu Supplier', 'supplier-cards.index'
WHERE NOT EXISTS (SELECT 1 FROM `menu_submenus` WHERE `code` = 'supplier-cards');

INSERT INTO `menu_header_details` (`menu_header_id`, `menu_submenu_id`, `menu_group_id`, `seq`)
SELECT h.`id`, s.`id`, g.`id`, 80
FROM `menu_headers` h
JOIN `menu_submenus` s ON s.`code` = 'supplier-cards'
LEFT JOIN `menu_groups` g ON g.`code` = 'laporan-stok'
WHERE h.`code` = 'laporan'
  AND NOT EXISTS (SELECT 1 FROM `menu_header_details` d WHERE d.`menu_submenu_id` = s.`id`);

INSERT INTO `menu_actions` (`menu_submenu_id`, `code`, `name`, `seq`)
SELECT s.`id`, a.`code`, a.`name`, a.`seq`
FROM `menu_submenus` s
JOIN (SELECT 'view' AS `code`, 'Lihat' AS `name`, 10 AS `seq`
      UNION ALL SELECT 'export', 'Cetak / Export', 20) a
WHERE s.`code` = 'supplier-cards'
  AND NOT EXISTS (SELECT 1 FROM `menu_actions` x WHERE x.`menu_submenu_id` = s.`id` AND x.`code` = a.`code`);

INSERT INTO `menu_action_routes` (`menu_action_id`, `route_name`)
SELECT a.`id`, r.`route_name`
FROM `menu_actions` a
JOIN `menu_submenus` s ON s.`id` = a.`menu_submenu_id` AND s.`code` = 'supplier-cards'
JOIN (SELECT 'view' AS `action_code`, 'supplier-cards.index' AS `route_name`
      UNION ALL SELECT 'view', 'supplier-cards.show'
      UNION ALL SELECT 'export', 'supplier-cards.pdf'
      UNION ALL SELECT 'export', 'supplier-cards.export'
      UNION ALL SELECT 'export', 'supplier-cards.show-pdf'
      UNION ALL SELECT 'export', 'supplier-cards.show-export') r ON r.`action_code` = a.`code`
WHERE NOT EXISTS (SELECT 1 FROM `menu_action_routes` x WHERE x.`route_name` = r.`route_name`);

-- =============================================================================
-- ROLLBACK: hapus tanda komentar bila perlu.
-- =============================================================================
-- DELETE ram FROM `access_role_menu_actions` ram
--   JOIN `menu_actions` a ON a.`id` = ram.`menu_action_id`
--   JOIN `menu_submenus` s ON s.`id` = a.`menu_submenu_id` WHERE s.`code` = 'supplier-cards';
-- DELETE r FROM `menu_action_routes` r
--   JOIN `menu_actions` a ON a.`id` = r.`menu_action_id`
--   JOIN `menu_submenus` s ON s.`id` = a.`menu_submenu_id` WHERE s.`code` = 'supplier-cards';
-- DELETE a FROM `menu_actions` a
--   JOIN `menu_submenus` s ON s.`id` = a.`menu_submenu_id` WHERE s.`code` = 'supplier-cards';
-- DELETE d FROM `menu_header_details` d
--   JOIN `menu_submenus` s ON s.`id` = d.`menu_submenu_id` WHERE s.`code` = 'supplier-cards';
-- DELETE FROM `menu_submenus` WHERE `code` = 'supplier-cards';
