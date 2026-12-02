-- CampusPulse: GPS attendance fields and student review-decision notices
-- Target: XAMPP / local MariaDB
-- Database: database_project
-- Safe to re-import: existing columns are not duplicated and existing records are preserved.
-- Required existing tables: attendance, attendance_checkin_requests, users.

USE `database_project`;

ALTER TABLE `attendance`
    ADD COLUMN IF NOT EXISTS `distance_from_school_m` DECIMAL(10,2) NULL AFTER `location_accuracy_m`,
    ADD COLUMN IF NOT EXISTS `location_recorded_at` DATETIME NULL AFTER `distance_from_school_m`;

ALTER TABLE `attendance_checkin_requests`
    ADD COLUMN IF NOT EXISTS `location_recorded_at` DATETIME NULL AFTER `distance_from_school_m`;

CREATE TABLE IF NOT EXISTS `attendance_checkin_notifications` (
    `notification_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `request_id` BIGINT UNSIGNED NOT NULL,
    `recipient_user_id` BIGINT UNSIGNED NOT NULL,
    `notification_type` ENUM('approved', 'rejected') NOT NULL,
    `title` VARCHAR(150) NOT NULL,
    `message` VARCHAR(500) NOT NULL,
    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
    `read_at` DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`notification_id`),
    UNIQUE KEY `uq_attendance_checkin_notice` (`request_id`, `notification_type`),
    KEY `idx_attendance_checkin_notice_user_read` (`recipient_user_id`, `is_read`, `created_at`),
    CONSTRAINT `fk_attendance_checkin_notice_request`
        FOREIGN KEY (`request_id`) REFERENCES `attendance_checkin_requests` (`request_id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_attendance_checkin_notice_user`
        FOREIGN KEY (`recipient_user_id`) REFERENCES `users` (`user_id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
