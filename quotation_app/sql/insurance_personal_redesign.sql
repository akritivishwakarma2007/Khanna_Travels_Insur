-- Migration for Personal Page Redesign: add 'other' insurance type and JSON extra_details column
ALTER TABLE `insurance_records`
  MODIFY COLUMN `type` ENUM('vehicle', 'health', 'other') NOT NULL,
  ADD COLUMN `extra_details` JSON NULL AFTER `notes`;
