-- Khanna Travels — Agency Profile Settings Table
-- Standalone migration for phpMyAdmin (safe to run repeatedly).
-- Target Engine: MariaDB 10.11+ / MySQL 8.0+

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `agency_profile` (
  `id` TINYINT UNSIGNED NOT NULL PRIMARY KEY DEFAULT 1,
  `contact_number` VARCHAR(60) NOT NULL DEFAULT '',
  `email` VARCHAR(191) NOT NULL DEFAULT '',
  `address` TEXT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
