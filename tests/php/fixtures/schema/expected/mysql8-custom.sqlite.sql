CREATE TABLE `wp_custom` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(255) COLLATE utf8mb4_0900_ai_ci NOT NULL,
  `title` varchar(250) CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL DEFAULT '',
  `body` text COLLATE utf8mb4_0900_ai_ci NOT NULL DEFAULT (_utf8mb4''),
  `notes` mediumtext COLLATE utf8mb4_0900_ai_ci,
  `parent_id` bigint unsigned DEFAULT NULL,
  `data` longblob,
  `status` enum('draft','publish, scheduled') NOT NULL DEFAULT 'draft',
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`),
  KEY `title_slug` (`title`,`slug`(250)),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB AUTO_INCREMENT=42 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Custom; table (it''s)';
-- warning: wp_custom: dropped a FULLTEXT index, which SQLite does not support. Searches still work, just without that index.
-- warning: wp_custom: dropped a foreign key. The rows are all there; the database just no longer checks the link between the tables.
-- warning: wp_custom: removed table partitioning; the data is kept in one partition.
