CREATE TABLE `wp_custom` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(255) COLLATE utf8mb4_unicode_520_ci NOT NULL,
  `title` varchar(250) CHARACTER SET utf8 COLLATE utf8_general_ci NOT NULL DEFAULT '',
  `body` text COLLATE utf8mb4_unicode_520_ci NOT NULL,
  `notes` mediumtext COLLATE utf8mb4_unicode_520_ci,
  `parent_id` bigint unsigned DEFAULT NULL,
  `data` longblob,
  `status` enum('draft','publish, scheduled') NOT NULL DEFAULT 'draft',
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`(191)),
  KEY `title_slug` (`title`, `slug`(191)),
  FULLTEXT KEY `body` (`body`),
  KEY `parent_id` (`parent_id`)
) ENGINE=InnoDB AUTO_INCREMENT=42 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci COMMENT='Custom; table (it''s)' ROW_FORMAT=DYNAMIC;
-- warning: wp_custom: collation utf8mb4_0900_ai_ci is not available on MariaDB 10.1.48; using utf8mb4_unicode_520_ci.
-- warning: wp_custom.body: removed a default value, which MariaDB 10.1.48 does not allow on TEXT columns.
-- warning: wp_custom: the unique index on slug now compares only the first 191 characters, the most MariaDB 10.1.48 allows.
-- warning: wp_custom: shortened index prefixes to fit the 767-byte key limit of MariaDB 10.1.48.
-- warning: wp_custom: dropped a foreign key. The rows are all there; the database just no longer checks the link between the tables.
-- warning: wp_custom: converted from ENGINE=MyISAM to InnoDB.
-- warning: wp_custom: removed table partitioning; the data is kept in one partition.
