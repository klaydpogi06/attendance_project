-- CampusPulse: Safe, repeatable migration for per-administrator instructor activity alerts.
-- Target database: database_project
-- Select this database in XAMPP phpMyAdmin before importing.
-- This migration creates the table only if it does not already exist.
-- It does not drop or delete existing tables or records.

USE `database_project`;

CREATE TABLE IF NOT EXISTS `admin_activity_notifications` (
    `notification_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `recipient_user_id` BIGINT UNSIGNED NOT NULL,
    `actor_user_id` BIGINT UNSIGNED NULL,
    `event_key` VARCHAR(120) NOT NULL,
    `activity_type` ENUM('schedule_created', 'attendance_started') NOT NULL,
    `title` VARCHAR(150) NOT NULL,
    `message` VARCHAR(500) NOT NULL,
    `related_schedule_id` BIGINT UNSIGNED NULL,
    `related_session_id` BIGINT UNSIGNED NULL,
    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
    `read_at` DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`notification_id`),
    UNIQUE KEY `uq_admin_activity_user_event` (`recipient_user_id`, `event_key`),
    KEY `idx_admin_activity_user_unread` (`recipient_user_id`, `is_read`, `notification_id`),
    CONSTRAINT `fk_admin_activity_recipient`
        FOREIGN KEY (`recipient_user_id`) REFERENCES `users` (`user_id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_admin_activity_actor`
        FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`user_id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_admin_activity_schedule`
        FOREIGN KEY (`related_schedule_id`) REFERENCES `schedules` (`schedule_id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_admin_activity_session`
        FOREIGN KEY (`related_session_id`) REFERENCES `attendance_sessions` (`session_id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
