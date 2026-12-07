-- Khanna Travels — MariaDB Database Schema
-- Version: 1.0.0
-- Target Engine: MariaDB 10.11+ / MySQL 8.0+
-- Collation: utf8mb4_unicode_ci

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ── 1. COMPANIES ─────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `companies` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `company_name` VARCHAR(150) NOT NULL UNIQUE,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_companies_active_name` (`is_active`, `company_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 2. PLANS ─────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `plans` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `company_id` INT UNSIGNED NOT NULL,
  `plan_name` VARCHAR(150) NOT NULL,
  `product_line` VARCHAR(100) NOT NULL DEFAULT 'Standard',
  `medical_cover` TINYINT(1) NOT NULL DEFAULT 0,
  `policy_type` VARCHAR(50) NOT NULL DEFAULT 'new',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uk_company_plan_name` (`company_id`, `plan_name`),
  INDEX `idx_plans_active_company` (`company_id`, `is_active`),
  CONSTRAINT `fk_plans_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 3. RATES (CRITICAL FOR /api/compare QUERY PERFORMANCE) ────────────────────
-- Amendment 1: Use VARCHAR(40) for region (no ENUM). Add UNIQUE on (plan_id, coverage, region, age_from, age_to, days_from, days_to).
CREATE TABLE IF NOT EXISTS `rates` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `plan_id` INT UNSIGNED NOT NULL,
  `coverage` INT UNSIGNED NOT NULL,
  `region` VARCHAR(40) NOT NULL,
  `age_from` SMALLINT UNSIGNED NOT NULL,
  `age_to` SMALLINT UNSIGNED NOT NULL,
  `days_from` SMALLINT UNSIGNED NOT NULL,
  `days_to` SMALLINT UNSIGNED NOT NULL,
  `premium` DECIMAL(10, 2) NOT NULL,
  `currency` VARCHAR(10) NOT NULL DEFAULT 'INR',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uk_rates_slab` (`plan_id`, `coverage`, `region`, `age_from`, `age_to`, `days_from`, `days_to`),
  INDEX `idx_rates_compare` (`region`, `age_from`, `age_to`, `days_from`, `days_to`, `coverage`),
  INDEX `idx_rates_plan_cov` (`plan_id`, `coverage`, `region`),
  CONSTRAINT `fk_rates_plan` FOREIGN KEY (`plan_id`) REFERENCES `plans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 4. ATOMIC QUOTE REFERENCE SEQUENCE COUNTER ───────────────────────────────
CREATE TABLE IF NOT EXISTS `quote_counters` (
  `date_key` VARCHAR(8) NOT NULL PRIMARY KEY, -- e.g. '20261124'
  `last_seq` INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── 5. HISTORICAL QUOTES ─────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `quotes` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `quote_reference` VARCHAR(30) NOT NULL UNIQUE,
  `customer_name` VARCHAR(150) NOT NULL DEFAULT 'Customer',
  `dob` DATE NOT NULL,
  `age` SMALLINT UNSIGNED NOT NULL,
  `departure_country` VARCHAR(100) NOT NULL DEFAULT 'India',
  `arrival_country` VARCHAR(100) NOT NULL DEFAULT '',
  `travelling_country` VARCHAR(100) NOT NULL DEFAULT '',
  `departure_date` DATE NOT NULL,
  `return_date` DATE NOT NULL,
  `travel_days` SMALLINT UNSIGNED NOT NULL,
  `coverage_requested` INT UNSIGNED NOT NULL DEFAULT 50000,
  `region` VARCHAR(40) NOT NULL,
  `medical_option` VARCHAR(50) NOT NULL DEFAULT 'all',
  `duration_option` VARCHAR(50) NOT NULL DEFAULT 'all',
  `status` ENUM('Compared', 'Selected') NOT NULL DEFAULT 'Compared',
  `results_summary` JSON NULL,
  `selected_plan` JSON NULL,
  `selected_plans` JSON NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_quotes_created` (`created_at`),
  INDEX `idx_quotes_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 6. 24-HOUR SAVED QUOTE DRAFTS ───────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `saved_quotes` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `quote_id` VARCHAR(50) NOT NULL UNIQUE,
  `agent_id` VARCHAR(150) NOT NULL,
  `status` ENUM('saved', 'applied') NOT NULL DEFAULT 'saved',
  `flow_step` VARCHAR(50) NOT NULL DEFAULT 'quotes',
  `extended_once` TINYINT(1) NOT NULL DEFAULT 0,
  `quote_data` JSON NOT NULL,
  `customer_data` JSON NOT NULL,
  `passport_encrypted` LONGTEXT NULL,
  `group_travellers_encrypted` LONGTEXT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at` DATETIME NOT NULL,
  INDEX `idx_saved_quotes_agent_exp` (`agent_id`, `expires_at`, `created_at`),
  INDEX `idx_saved_quotes_exp` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 7. ISSUED POLICIES ───────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `policies` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `policy_number` VARCHAR(60) NOT NULL UNIQUE,
  `agent_id` VARCHAR(150) NOT NULL,
  `saved_quote_id` VARCHAR(50) NULL,
  `quote_details` JSON NOT NULL,
  `traveller_summary` JSON NOT NULL,
  `proposer` JSON NULL,
  `nominee` JSON NULL,
  `contact` JSON NOT NULL,
  `address` JSON NOT NULL,
  `document_url` VARCHAR(500) NULL,
  `entry_method` ENUM('ocr', 'manual') NOT NULL DEFAULT 'ocr',
  `overrides` JSON NULL,
  `travellers_encrypted` LONGTEXT NOT NULL,
  -- Primary passport for search (matches Node Policy.js travellerSummary.passportNumber)
  `primary_passport` VARCHAR(30) NULL,
  -- Blind index HMAC-SHA256 for exact hash search if raw column is masked in strict privacy modes
  `passport_blind_index` CHAR(64) NULL,
  `primary_name` VARCHAR(150) NULL,
  `mobile_search` VARCHAR(20) NULL,
  `issued_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_policies_agent_issued` (`agent_id`, `issued_at`),
  INDEX `idx_policies_primary_passport` (`primary_passport`),
  INDEX `idx_policies_blind_passport` (`passport_blind_index`),
  INDEX `idx_policies_name_search` (`primary_name`),
  INDEX `idx_policies_mobile` (`mobile_search`),
  INDEX `idx_policies_issued_at` (`issued_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 8. OFFICIAL VISA LINKS DIRECTORY ─────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `visa_links` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `title` VARCHAR(255) NOT NULL,
  `url` VARCHAR(500) NOT NULL,
  `country` VARCHAR(100) NOT NULL DEFAULT '',
  `category` VARCHAR(100) NOT NULL DEFAULT 'Official Portal',
  `notes` TEXT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_visa_country_title` (`country`, `title`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 9. AUDIT LOGS ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `action` VARCHAR(50) NOT NULL,
  `record_type` VARCHAR(50) NOT NULL,
  `record_id` VARCHAR(100) NOT NULL,
  `agent_id` VARCHAR(150) NOT NULL,
  `timestamp` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_audit_rec` (`record_type`, `record_id`, `timestamp`),
  INDEX `idx_audit_agent` (`agent_id`, `timestamp`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 10. RATE LIMITS (AMENDMENT 6) ───────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `rate_limits` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `identifier` VARCHAR(191) NOT NULL,
  `action` VARCHAR(50) NOT NULL,
  `hits` INT UNSIGNED NOT NULL DEFAULT 1,
  `reset_time` INT UNSIGNED NOT NULL,
  INDEX `idx_rate_limit_lookup` (`identifier`, `action`, `reset_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 11. PERSONAL INSURANCE RENEWAL RECORDS ──────────────────────────────────
CREATE TABLE IF NOT EXISTS `insurance_records` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `type` ENUM('vehicle', 'health', 'other') NOT NULL,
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
  `extra_details` JSON NULL,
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

-- ── 12. AGENCY PROFILE (DEFAULT CONTACT DETAILS) ────────────────────────────
CREATE TABLE IF NOT EXISTS `agency_profile` (
  `id` TINYINT UNSIGNED NOT NULL PRIMARY KEY DEFAULT 1,
  `contact_number` VARCHAR(60) NOT NULL DEFAULT '',
  `email` VARCHAR(191) NOT NULL DEFAULT '',
  `address` TEXT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
