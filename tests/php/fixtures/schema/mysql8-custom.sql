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
  FULLTEXT KEY `body` (`body`),
  KEY `parent_id` (`parent_id`),
  CONSTRAINT `wp_custom_parent` FOREIGN KEY (`parent_id`) REFERENCES `wp_custom` (`id`) ON DELETE SET NULL
) ENGINE=MyISAM AUTO_INCREMENT=42 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci ROW_FORMAT=COMPACT COMMENT='Custom; table (it''s)'
/*!50100 PARTITION BY HASH (`id`)
PARTITIONS 4 */
