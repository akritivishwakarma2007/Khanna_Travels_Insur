-- Khanna Travels — Personal Insurance Renewal Records Table
-- Standalone migration for phpMyAdmin (safe to run repeatedly).
-- Target Engine: MariaDB 10.11+ / MySQL 8.0+

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `insurance_records` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `type` ENUM('vehicle', 'health') NOT NULL,
  `full_name` VARCHAR(150) NOT NULL,
  `email` VARCHAR(191) NOT NULL DEFAULT '',
  `phone` VARCHAR(40) NOT NULL DEFAULT '',
  `policy_number` VARCHAR(100) NOT NULL DEFAULT '',
  `insurer` VARCHAR(150) NOT NULL DEFAULT '',
  `vehicle_number` VARCHAR(50) NOT NULL DEFAULT '',
  `issue_date` DATE NOT NULL,
  `expiry_date` DATE NOT NULL,
  `reminders` JSON NOT NULL,
  `notify_customer_care` TINYINT(1) NOT NULL DEFAULT 1,
  `notify_customer` TINYINT(1) NOT NULL DEFAULT 0,
  `customer_consent` TINYINT(1) NOT NULL DEFAULT 0,
  `notes` TEXT NULL,
  `documents` JSON NOT NULL,
  `status` ENUM('active', 'renewed', 'expired') NOT NULL DEFAULT 'active',
  `reminders_sent` JSON NOT NULL,
  `log` JSON NOT NULL,
  `created_by` VARCHAR(150) NOT NULL DEFAULT 'admin',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_insurance_type_status_exp` (`type`, `status`, `expiry_date`),
  INDEX `idx_insurance_status_exp` (`status`, `expiry_date`),
  INDEX `idx_insurance_name_policy` (`full_name`, `policy_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
