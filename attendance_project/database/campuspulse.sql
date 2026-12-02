-- CampusPulse fresh-install script for XAMPP and phpMyAdmin.
-- WARNING: This drops and recreates database_project, deleting all its data.
-- Back up the database before importing this file.
-- This file creates the schema and adds fictional demo records; do not use it to upgrade an existing database.
-- Demo account password: Password123! Change it before using the system for real accounts.
-- The campus boundary is an estimate. Have school staff verify it on site before enabling GPS attendance.

DROP DATABASE IF EXISTS database_project;

CREATE DATABASE IF NOT EXISTS database_project
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE database_project;

-- 1. User accounts and roles
CREATE TABLE IF NOT EXISTS users (
    user_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    username VARCHAR(100) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('admin', 'teacher', 'student') NOT NULL,
    account_status ENUM('active', 'inactive', 'locked') NOT NULL DEFAULT 'active',
    failed_login_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    last_login_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_users_username (username),
    KEY idx_users_role_status (role, account_status)
) ENGINE=InnoDB;

-- 2. School programs, sections, and subjects
CREATE TABLE IF NOT EXISTS academic_programs (
    program_id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    program_code VARCHAR(12) NOT NULL,
    program_name VARCHAR(180) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (program_id),
    UNIQUE KEY uq_program_code (program_code),
    UNIQUE KEY uq_program_name (program_name)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS grade_levels (
    grade_level_id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    grade_name VARCHAR(50) NOT NULL,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (grade_level_id),
    UNIQUE KEY uq_grade_levels_name (grade_name)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sections (
    section_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    program_id SMALLINT UNSIGNED NOT NULL,
    grade_level_id SMALLINT UNSIGNED NOT NULL,
    section_name VARCHAR(80) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (section_id),
    UNIQUE KEY uq_sections_grade_name (grade_level_id, section_name),
    CONSTRAINT fk_sections_grade_level
        FOREIGN KEY (grade_level_id) REFERENCES grade_levels (grade_level_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sections_program
        FOREIGN KEY (program_id) REFERENCES academic_programs (program_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS subjects (
    subject_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    subject_code VARCHAR(30) NOT NULL,
    subject_name VARCHAR(120) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (subject_id),
    UNIQUE KEY uq_subjects_code (subject_code),
    UNIQUE KEY uq_subjects_name (subject_name)
) ENGINE=InnoDB;

-- 3. Students, teachers, and enrollment
CREATE TABLE IF NOT EXISTS students (
    student_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    program_id SMALLINT UNSIGNED NOT NULL,
    college_year_level TINYINT UNSIGNED NOT NULL DEFAULT 1,
    student_number VARCHAR(40) NOT NULL,
    first_name VARCHAR(80) NOT NULL,
    middle_name VARCHAR(80) NULL,
    last_name VARCHAR(80) NOT NULL,
    gender ENUM('female', 'male', 'other', 'prefer_not_to_say') NULL,
    enrollment_status ENUM('enrolled', 'transferred', 'graduated', 'withdrawn', 'inactive') NOT NULL DEFAULT 'enrolled',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (student_id),
    UNIQUE KEY uq_students_user (user_id),
    UNIQUE KEY uq_students_number (student_number),
    KEY idx_students_name (last_name, first_name),
    KEY idx_students_status (enrollment_status),
    CONSTRAINT fk_students_user
        FOREIGN KEY (user_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_students_program
        FOREIGN KEY (program_id) REFERENCES academic_programs (program_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS teachers (
    teacher_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    employee_number VARCHAR(40) NULL,
    first_name VARCHAR(80) NOT NULL,
    last_name VARCHAR(80) NOT NULL,
    contact_information VARCHAR(150) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (teacher_id),
    UNIQUE KEY uq_teachers_user (user_id),
    UNIQUE KEY uq_teachers_employee_number (employee_number),
    KEY idx_teachers_name (last_name, first_name),
    CONSTRAINT fk_teachers_user
        FOREIGN KEY (user_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- Sign-up requests stay inactive until an administrator approves them.
CREATE TABLE IF NOT EXISTS registration_requests (
    request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    role ENUM('student', 'teacher') NOT NULL,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    rejection_reason VARCHAR(500) NULL,
    PRIMARY KEY (request_id),
    UNIQUE KEY uq_registration_requests_user (user_id),
    KEY idx_registration_status_role_date (status, role, submitted_at),
    KEY idx_registration_reviewer_date (reviewed_by_user_id, reviewed_at),
    CONSTRAINT fk_registration_request_user
        FOREIGN KEY (user_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_registration_request_reviewer
        FOREIGN KEY (reviewed_by_user_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- Keep enrollment history so old attendance remains linked to the right section.
-- PHP sets active_student_id to the student ID for the current enrollment and
-- NULL for past enrollments. The unique key allows only one current section per student.
CREATE TABLE IF NOT EXISTS student_section_enrollments (
    enrollment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_id BIGINT UNSIGNED NOT NULL,
    section_id BIGINT UNSIGNED NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NULL,
    active_student_id BIGINT UNSIGNED NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (enrollment_id),
    UNIQUE KEY uq_one_active_section_per_student (active_student_id),
    KEY idx_enrollment_student_dates (student_id, start_date, end_date),
    KEY idx_enrollment_section_dates (section_id, start_date, end_date),
    CONSTRAINT fk_enrollments_student
        FOREIGN KEY (student_id) REFERENCES students (student_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_enrollments_section
        FOREIGN KEY (section_id) REFERENCES sections (section_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_enrollments_created_by
        FOREIGN KEY (created_by_user_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- 4. Teaching assignments and schedules
CREATE TABLE IF NOT EXISTS teacher_assignments (
    assignment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    teacher_id BIGINT UNSIGNED NOT NULL,
    subject_id BIGINT UNSIGNED NOT NULL,
    section_id BIGINT UNSIGNED NOT NULL,
    assignment_status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (assignment_id),
    UNIQUE KEY uq_teacher_subject_section (teacher_id, subject_id, section_id),
    -- Lets each attendance session verify that its teacher matches the assignment.
    UNIQUE KEY uq_assignment_teacher (assignment_id, teacher_id),
    KEY idx_assignments_section_subject (section_id, subject_id),
    CONSTRAINT fk_assignments_teacher
        FOREIGN KEY (teacher_id) REFERENCES teachers (teacher_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_assignments_subject
        FOREIGN KEY (subject_id) REFERENCES subjects (subject_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_assignments_section
        FOREIGN KEY (section_id) REFERENCES sections (section_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- Weekdays use 1 for Monday through 7 for Sunday.
CREATE TABLE IF NOT EXISTS schedules (
    schedule_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    assignment_id BIGINT UNSIGNED NOT NULL,
    class_name VARCHAR(120) NOT NULL DEFAULT 'Class Session',
    day_of_week TINYINT UNSIGNED NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    room VARCHAR(50) NULL,
    is_cancelled TINYINT(1) NOT NULL DEFAULT 0,
    active_slot_key TINYINT NULL DEFAULT 1,
    cancelled_at DATETIME NULL,
    cancelled_by_user_id BIGINT UNSIGNED NULL,
    cancellation_reason VARCHAR(500) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (schedule_id),
    UNIQUE KEY uq_schedule_start (assignment_id, day_of_week, start_time, active_slot_key),
    UNIQUE KEY uq_schedule_assignment_pair (schedule_id, assignment_id),
    KEY idx_schedules_day_time (day_of_week, start_time, end_time),
    KEY idx_schedules_cancelled (is_cancelled, day_of_week, start_time),
    CONSTRAINT fk_schedules_assignment
        FOREIGN KEY (assignment_id) REFERENCES teacher_assignments (assignment_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
 ) ENGINE=InnoDB;

-- Keep one schedule notice per student; schedule changes update it instead of adding another.
CREATE TABLE IF NOT EXISTS student_notifications (
    notification_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    notification_type ENUM('schedule') NOT NULL DEFAULT 'schedule',
    title VARCHAR(150) NOT NULL,
    message VARCHAR(500) NOT NULL,
    related_schedule_id BIGINT UNSIGNED NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    read_at DATETIME NULL,
    deleted_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (notification_id),
    UNIQUE KEY uq_student_notification_schedule (user_id, related_schedule_id),
    KEY idx_student_notifications_user_read_date (user_id, is_read, created_at),
    CONSTRAINT fk_student_notifications_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_student_notifications_schedule FOREIGN KEY (related_schedule_id) REFERENCES schedules (schedule_id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS schedule_issue_reports (
    issue_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    schedule_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    teacher_id BIGINT UNSIGNED NOT NULL,
    issue_type ENUM('incorrect_details','wrong_course','wrong_section','wrong_time','cancelled_class','other') NOT NULL DEFAULT 'other',
    description VARCHAR(800) NOT NULL,
    status ENUM('pending','reviewed','resolved','dismissed') NOT NULL DEFAULT 'pending',
    instructor_response VARCHAR(500) NULL,
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (issue_id),
    KEY idx_schedule_issue_teacher_status (teacher_id, status, created_at),
    KEY idx_schedule_issue_student (student_id, created_at),
    KEY idx_schedule_issue_schedule (schedule_id, status),
    CONSTRAINT fk_schedule_issue_schedule FOREIGN KEY (schedule_id) REFERENCES schedules(schedule_id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_schedule_issue_student FOREIGN KEY (student_id) REFERENCES students(student_id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_schedule_issue_teacher FOREIGN KEY (teacher_id) REFERENCES teachers(teacher_id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_schedule_issue_reviewer FOREIGN KEY (reviewed_by_user_id) REFERENCES users(user_id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- 5. School settings (the single row has setting_id = 1)
CREATE TABLE IF NOT EXISTS school_settings (
    setting_id TINYINT UNSIGNED NOT NULL DEFAULT 1,
    school_name VARCHAR(180) NOT NULL,
    school_latitude DECIMAL(10,7) NULL,
    school_longitude DECIMAL(10,7) NULL,
    campus_geofence_polygon_json JSON NULL,
    allowed_radius_m INT UNSIGNED NOT NULL DEFAULT 100,
    attendance_mode ENUM('daily', 'per_subject', 'both') NOT NULL DEFAULT 'per_subject',
    late_grace_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 15,
    qr_default_lifetime_seconds SMALLINT UNSIGNED NOT NULL DEFAULT 300,
    max_gps_accuracy_m INT UNSIGNED NOT NULL DEFAULT 100,
    gps_required TINYINT(1) NOT NULL DEFAULT 1,
    timezone_name VARCHAR(64) NOT NULL DEFAULT 'Asia/Manila',
    additional_rules JSON NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (setting_id)
) ENGINE=InnoDB;

-- 6. Attendance sessions
-- Store only a SHA-256 hash of each QR token, never the token itself.
-- Daily sessions are school-wide; subject sessions belong to an assigned teacher.
CREATE TABLE IF NOT EXISTS attendance_sessions (
    session_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    assignment_id BIGINT UNSIGNED NULL,
    teacher_id BIGINT UNSIGNED NULL,
    schedule_id BIGINT UNSIGNED NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    session_type ENUM('daily', 'subject') NOT NULL,
    attendance_date DATE NOT NULL,
    start_time DATETIME NOT NULL,
    late_cutoff_at DATETIME NULL,
    qr_expires_at DATETIME NOT NULL,
    session_expires_at DATETIME NOT NULL,
    closed_at DATETIME NULL,
    qr_token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    qr_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    session_status ENUM('open', 'closed', 'expired', 'cancelled') NOT NULL DEFAULT 'open',
    -- PHP fills these date keys when it creates a session.
    -- Daily: daily_session_date matches attendance_date; scheduled_subject_date is NULL.
    -- Scheduled subject: scheduled_subject_date matches attendance_date; the other key is NULL.
    -- Ad-hoc subject: both date keys are NULL.
    daily_session_date DATE NULL,
    scheduled_subject_date DATE NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (session_id),
    UNIQUE KEY uq_session_qr_hash (qr_token_hash),
    UNIQUE KEY uq_one_daily_session_per_date (daily_session_date),
    KEY idx_sessions_schedule_date (schedule_id, scheduled_subject_date, session_status),
    KEY idx_sessions_date_status (attendance_date, session_status),
    KEY idx_sessions_assignment_date (assignment_id, attendance_date),
    KEY idx_sessions_teacher_date (teacher_id, attendance_date),
    KEY idx_attendance_sessions_expiry_status (session_status, session_expires_at),
    CONSTRAINT fk_sessions_assignment_teacher
        FOREIGN KEY (assignment_id, teacher_id)
        REFERENCES teacher_assignments (assignment_id, teacher_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sessions_schedule_assignment
        FOREIGN KEY (schedule_id, assignment_id)
        REFERENCES schedules (schedule_id, assignment_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sessions_created_by
        FOREIGN KEY (created_by_user_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS admin_activity_notifications (
    notification_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    recipient_user_id BIGINT UNSIGNED NOT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    event_key VARCHAR(120) NOT NULL,
    activity_type ENUM('schedule_created', 'attendance_started') NOT NULL,
    title VARCHAR(150) NOT NULL,
    message VARCHAR(500) NOT NULL,
    related_schedule_id BIGINT UNSIGNED NULL,
    related_session_id BIGINT UNSIGNED NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    read_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (notification_id),
    UNIQUE KEY uq_admin_activity_user_event (recipient_user_id, event_key),
    KEY idx_admin_activity_user_unread (recipient_user_id, is_read, notification_id),
    CONSTRAINT fk_admin_activity_recipient
        FOREIGN KEY (recipient_user_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_admin_activity_actor
        FOREIGN KEY (actor_user_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_admin_activity_schedule
        FOREIGN KEY (related_schedule_id) REFERENCES schedules (schedule_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_admin_activity_session
        FOREIGN KEY (related_session_id) REFERENCES attendance_sessions (session_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- 7. Attendance records
-- Each student has one record per session. Closing a session creates absences;
-- present and late records are saved after the server checks the submission.
CREATE TABLE IF NOT EXISTS attendance (
    attendance_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_id BIGINT UNSIGNED NOT NULL,
    session_id BIGINT UNSIGNED NOT NULL,
    time_in DATETIME NULL,
    status ENUM('present', 'late', 'absent', 'excused') NOT NULL,
    latitude DECIMAL(10,7) NULL,
    longitude DECIMAL(10,7) NULL,
    location_accuracy_m DECIMAL(8,2) NULL,
    distance_from_school_m DECIMAL(10,2) NULL,
    location_recorded_at DATETIME NULL,
    verification_status ENUM('verified', 'manual_override', 'not_required') NOT NULL DEFAULT 'verified',
    marked_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (attendance_id),
    UNIQUE KEY uq_attendance_student_session (student_id, session_id),
    KEY idx_attendance_session_status (session_id, status),
    KEY idx_attendance_student_time (student_id, time_in),
    KEY idx_attendance_status (status),
    CONSTRAINT fk_attendance_student
        FOREIGN KEY (student_id) REFERENCES students (student_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_attendance_session
        FOREIGN KEY (session_id) REFERENCES attendance_sessions (session_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_attendance_marked_by
        FOREIGN KEY (marked_by_user_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- An excuse request labels an existing absence; it does not change attendance status.
CREATE TABLE IF NOT EXISTS absence_excuse_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_id BIGINT UNSIGNED NOT NULL,
    attendance_id BIGINT UNSIGNED NOT NULL,
    subject_id BIGINT UNSIGNED NOT NULL,
    instructor_id BIGINT UNSIGNED NOT NULL,
    reason VARCHAR(2000) NOT NULL,
    attachment_path VARCHAR(255) NOT NULL,
    attachment_original_name VARCHAR(255) NOT NULL,
    attachment_mime VARCHAR(100) NOT NULL,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    active_attendance_id BIGINT UNSIGNED
        GENERATED ALWAYS AS (CASE WHEN status IN ('pending', 'approved') THEN attendance_id ELSE NULL END) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_absence_excuse_active_attendance (active_attendance_id),
    KEY idx_absence_excuse_student_date (student_id, submitted_at),
    KEY idx_absence_excuse_instructor_status (instructor_id, status, submitted_at),
    KEY idx_absence_excuse_attendance (attendance_id),
    CONSTRAINT fk_absence_excuse_student FOREIGN KEY (student_id) REFERENCES students (student_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_absence_excuse_attendance FOREIGN KEY (attendance_id) REFERENCES attendance (attendance_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_absence_excuse_subject FOREIGN KEY (subject_id) REFERENCES subjects (subject_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_absence_excuse_instructor FOREIGN KEY (instructor_id) REFERENCES teachers (teacher_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_absence_excuse_reviewer FOREIGN KEY (reviewed_by) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- Keep student and instructor comments together on each excuse request.
CREATE TABLE IF NOT EXISTS absence_excuse_comments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id BIGINT UNSIGNED NOT NULL,
    author_user_id BIGINT UNSIGNED NOT NULL,
    comment_text VARCHAR(2000) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_absence_excuse_comment_request_date (request_id, created_at),
    KEY idx_absence_excuse_comment_author (author_user_id),
    CONSTRAINT fk_absence_excuse_comment_request FOREIGN KEY (request_id) REFERENCES absence_excuse_requests (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_absence_excuse_comment_author FOREIGN KEY (author_user_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

-- Save excuse-request updates as in-app notices for students and instructors.
CREATE TABLE IF NOT EXISTS absence_excuse_notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id BIGINT UNSIGNED NOT NULL,
    recipient_user_id BIGINT UNSIGNED NOT NULL,
    notification_type ENUM('submitted', 'approved', 'rejected', 'comment') NOT NULL,
    title VARCHAR(150) NOT NULL,
    message VARCHAR(500) NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    read_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_absence_excuse_notice (request_id, recipient_user_id, notification_type),
    KEY idx_absence_excuse_notice_user_read (recipient_user_id, is_read, created_at),
    CONSTRAINT fk_absence_excuse_notice_request FOREIGN KEY (request_id) REFERENCES absence_excuse_requests (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_absence_excuse_notice_user FOREIGN KEY (recipient_user_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

-- Upgrade existing installations where CREATE TABLE IF NOT EXISTS preserves
-- the older notification enum without instructor/student comment notices.
ALTER TABLE absence_excuse_notifications
    MODIFY notification_type ENUM('submitted', 'approved', 'rejected', 'comment') NOT NULL;

-- Students outside the GPS boundary, or without a reliable GPS fix, can ask
-- the instructor to review their check-in. A request is not attendance; the
-- instructor must approve a manual check-in or reject it.
CREATE TABLE IF NOT EXISTS attendance_checkin_requests (
    request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    session_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    latitude DECIMAL(10,7) NULL,
    longitude DECIMAL(10,7) NULL,
    location_accuracy_m DECIMAL(8,2) NULL,
    distance_from_school_m DECIMAL(10,2) NULL,
    location_recorded_at DATETIME NULL,
    request_reason ENUM('outside_radius','low_accuracy','location_unavailable') NOT NULL DEFAULT 'outside_radius',
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    instructor_response VARCHAR(500) NULL,
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (request_id),
    UNIQUE KEY uq_checkin_request_session_student (session_id, student_id),
    KEY idx_checkin_request_status_created (status, created_at),
    KEY idx_checkin_request_student_created (student_id, created_at),
    CONSTRAINT fk_checkin_request_session
        FOREIGN KEY (session_id) REFERENCES attendance_sessions (session_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_checkin_request_student
        FOREIGN KEY (student_id) REFERENCES students (student_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_checkin_request_reviewer
        FOREIGN KEY (reviewed_by_user_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS attendance_checkin_notifications (
    notification_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id BIGINT UNSIGNED NOT NULL,
    recipient_user_id BIGINT UNSIGNED NOT NULL,
    notification_type ENUM('approved', 'rejected') NOT NULL,
    title VARCHAR(150) NOT NULL,
    message VARCHAR(500) NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    read_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (notification_id),
    UNIQUE KEY uq_attendance_checkin_notice (request_id, notification_type),
    KEY idx_attendance_checkin_notice_user_read (recipient_user_id, is_read, created_at),
    CONSTRAINT fk_attendance_checkin_notice_request FOREIGN KEY (request_id) REFERENCES attendance_checkin_requests (request_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_attendance_checkin_notice_user FOREIGN KEY (recipient_user_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

-- Record who made each manual correction and why.
CREATE TABLE IF NOT EXISTS attendance_corrections (
    correction_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    attendance_id BIGINT UNSIGNED NOT NULL,
    changed_by_user_id BIGINT UNSIGNED NOT NULL,
    previous_status ENUM('present', 'late', 'absent', 'excused') NOT NULL,
    new_status ENUM('present', 'late', 'absent', 'excused') NOT NULL,
    reason VARCHAR(500) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (correction_id),
    KEY idx_corrections_attendance_date (attendance_id, created_at),
    CONSTRAINT fk_corrections_attendance
        FOREIGN KEY (attendance_id) REFERENCES attendance (attendance_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_corrections_user
        FOREIGN KEY (changed_by_user_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- 8. Security and audit records
CREATE TABLE IF NOT EXISTS audit_logs (
    log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NULL,
    action VARCHAR(100) NOT NULL,
    entity_type VARCHAR(60) NULL,
    entity_id BIGINT UNSIGNED NULL,
    description TEXT NOT NULL,
    ip_address VARCHAR(45) NULL,
    user_agent VARCHAR(255) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (log_id),
    KEY idx_audit_user_created (user_id, created_at),
    KEY idx_audit_entity (entity_type, entity_id),
    CONSTRAINT fk_audit_user
        FOREIGN KEY (user_id) REFERENCES users (user_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS login_attempts (
    login_attempt_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    username_attempted VARCHAR(100) NOT NULL,
    ip_address VARCHAR(45) NULL,
    was_successful TINYINT(1) NOT NULL DEFAULT 0,
    attempted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (login_attempt_id),
    KEY idx_login_username_time (username_attempted, attempted_at),
    KEY idx_login_ip_time (ip_address, attempted_at)
) ENGINE=InnoDB;

-- 9. Demo data
-- These fictional records are for local development and testing only.
-- The campus coordinates are an estimate near Montilla Boulevard and Rosales Street.
-- Verify the pin at the campus gate and adjust the allowed radius in Admin Settings.
-- All demo accounts use the same password: Password123!

INSERT INTO school_settings (
    setting_id, school_name, school_latitude, school_longitude, campus_geofence_polygon_json,
    allowed_radius_m, attendance_mode, late_grace_minutes,
    qr_default_lifetime_seconds, max_gps_accuracy_m, gps_required, timezone_name
) VALUES (
    1, 'Saint Joseph Institute of Technology (SJIT) - Main Campus', 8.9512150, 125.5412950,
    '[{"lat":8.951535,"lng":125.541000},{"lat":8.951535,"lng":125.541590},{"lat":8.950895,"lng":125.541590},{"lat":8.950895,"lng":125.541000}]', 70, 'both', 15,
    300, 30, 1, 'Asia/Manila'
)
ON DUPLICATE KEY UPDATE school_name = VALUES(school_name),
    school_latitude = VALUES(school_latitude), school_longitude = VALUES(school_longitude),
    campus_geofence_polygon_json = VALUES(campus_geofence_polygon_json),
    attendance_mode = VALUES(attendance_mode),
    max_gps_accuracy_m = VALUES(max_gps_accuracy_m), gps_required = VALUES(gps_required),
    timezone_name = VALUES(timezone_name);

INSERT INTO academic_programs (program_id, program_code, program_name, is_active) VALUES
    (1, 'IT', 'Bachelor of Science in Information Technology', 1),
    (2, 'CS', 'Bachelor of Science in Computer Science', 1),
    (3, 'HM', 'Bachelor of Science in Hospitality Management', 1),
    (4, 'BSBA', 'Bachelor of Science in Business Administration', 1)
ON DUPLICATE KEY UPDATE program_name = VALUES(program_name), is_active = VALUES(is_active);

-- Use college year levels instead of the old K-12 grade labels.
INSERT INTO grade_levels (grade_level_id, grade_name, sort_order) VALUES
    (1, 'First Year', 1), (2, 'Second Year', 2), (3, 'Third Year', 3), (4, 'Fourth Year', 4)
ON DUPLICATE KEY UPDATE grade_name = VALUES(grade_name), sort_order = VALUES(sort_order);

-- Give each program its own roster for every year level.
INSERT INTO sections (section_id, program_id, grade_level_id, section_name) VALUES
    (1,1,1,'IT - First Year Roster'),(2,1,2,'IT - Second Year Roster'),(3,1,3,'IT - Third Year Roster'),(4,1,4,'IT - Fourth Year Roster'),
    (5,2,1,'CS - First Year Roster'),(6,2,2,'CS - Second Year Roster'),(7,2,3,'CS - Third Year Roster'),(8,2,4,'CS - Fourth Year Roster'),
    (9,3,1,'HM - First Year Roster'),(10,3,2,'HM - Second Year Roster'),(11,3,3,'HM - Third Year Roster'),(12,3,4,'HM - Fourth Year Roster'),
    (13,4,1,'BSBA - First Year Roster'),(14,4,2,'BSBA - Second Year Roster'),(15,4,3,'BSBA - Third Year Roster'),(16,4,4,'BSBA - Fourth Year Roster')
ON DUPLICATE KEY UPDATE program_id = VALUES(program_id), grade_level_id = VALUES(grade_level_id), section_name = VALUES(section_name);

INSERT INTO subjects (subject_id, subject_code, subject_name) VALUES
    (1, 'IT-101', 'Introduction to Computing'),
    (2, 'CS-101', 'Computer Science Fundamentals'),
    (3, 'HM-101', 'Hospitality Management Fundamentals'),
    (4, 'BA-101', 'Principles of Management')
ON DUPLICATE KEY UPDATE subject_name = VALUES(subject_name);

-- This password hash was generated with PHP's password_hash() function.
INSERT INTO users (user_id, username, password_hash, role, account_status) VALUES
    (1, 'admin', '$2y$12$bMTWd8NtsKjcRgdQGuXVLe5vOTTG09ynxkeAsWZrVbQwCX6S.EqKS', 'admin', 'active'),
    (2, 'T-001', '$2y$12$bMTWd8NtsKjcRgdQGuXVLe5vOTTG09ynxkeAsWZrVbQwCX6S.EqKS', 'teacher', 'active'),
    (3, 'S-2026-0001', '$2y$12$bMTWd8NtsKjcRgdQGuXVLe5vOTTG09ynxkeAsWZrVbQwCX6S.EqKS', 'student', 'active'),
    (4, 'S-2026-0002', '$2y$12$bMTWd8NtsKjcRgdQGuXVLe5vOTTG09ynxkeAsWZrVbQwCX6S.EqKS', 'student', 'active'),
    (5, 'S-2026-0003', '$2y$12$bMTWd8NtsKjcRgdQGuXVLe5vOTTG09ynxkeAsWZrVbQwCX6S.EqKS', 'student', 'active'),
    (6, 'S-2026-0004', '$2y$12$bMTWd8NtsKjcRgdQGuXVLe5vOTTG09ynxkeAsWZrVbQwCX6S.EqKS', 'student', 'active')
ON DUPLICATE KEY UPDATE username = VALUES(username);

INSERT INTO teachers (teacher_id, user_id, employee_number, first_name, last_name, contact_information) VALUES
    (1, 2, 'T-001', 'T-001', '', NULL)
ON DUPLICATE KEY UPDATE employee_number = VALUES(employee_number), first_name = VALUES(first_name), last_name = VALUES(last_name);

INSERT INTO students (student_id, user_id, program_id, college_year_level, student_number, first_name, middle_name, last_name, gender, enrollment_status) VALUES
    (1, 3, 1, 1, 'S-2026-0001', 'Juan', 'Reyes', 'Dela Cruz', 'male', 'enrolled'),
    (2, 4, 2, 1, 'S-2026-0002', 'Ana', NULL, 'Garcia', 'female', 'enrolled'),
    (3, 5, 3, 1, 'S-2026-0003', 'Mark', 'Lopez', 'Rivera', 'male', 'enrolled'),
    (4, 6, 4, 1, 'S-2026-0004', 'Maria', NULL, 'Santos', 'female', 'enrolled')
ON DUPLICATE KEY UPDATE student_number = VALUES(student_number), program_id = VALUES(program_id), college_year_level = VALUES(college_year_level);

INSERT INTO student_section_enrollments (
    enrollment_id, student_id, section_id, start_date, end_date, active_student_id, created_by_user_id
) VALUES
    (1, 1, 1, '2026-06-01', NULL, 1, 1),
    (2, 2, 5, '2026-06-01', NULL, 2, 1),
    (3, 3, 9, '2026-06-01', NULL, 3, 1),
    (4, 4, 13, '2026-06-01', NULL, 4, 1)
ON DUPLICATE KEY UPDATE section_id = VALUES(section_id);

INSERT INTO teacher_assignments (assignment_id, teacher_id, subject_id, section_id, assignment_status) VALUES
    (1, 1, 1, 1, 'active'),
    (2, 1, 2, 5, 'active'),
    (3, 1, 3, 9, 'active'),
    (4, 1, 4, 13, 'active')
ON DUPLICATE KEY UPDATE assignment_status = VALUES(assignment_status);

INSERT INTO schedules (schedule_id, assignment_id, class_name, day_of_week, start_time, end_time, room) VALUES
    (1, 1, 'Class Session 1', 1, '08:00:00', '09:00:00', 'Laboratory 1'),
    (2, 2, 'Class Session 2', 2, '09:00:00', '10:00:00', 'Room 201'),
    (3, 3, 'Class Session 3', 3, '10:00:00', '11:00:00', 'Room 301'),
    (4, 4, 'Class Session 4', 4, '13:00:00', '14:00:00', 'Training Lab')
ON DUPLICATE KEY UPDATE class_name = VALUES(class_name), end_time = VALUES(end_time), room = VALUES(room);

-- This demo session is closed and dated yesterday. Its token hash is a placeholder,
-- not a working QR code. QR tokens can expire and rotate while a session stays open.
INSERT INTO attendance_sessions (
    session_id, assignment_id, teacher_id, schedule_id, created_by_user_id,
    session_type, attendance_date, start_time, late_cutoff_at, qr_expires_at, session_expires_at,
    closed_at, qr_token_hash, qr_version, session_status, daily_session_date, scheduled_subject_date
) VALUES (
    1, 1, 1, 1, 2,
    'subject', CURRENT_DATE - INTERVAL 1 DAY,
    CAST(CONCAT(CURRENT_DATE - INTERVAL 1 DAY, ' 08:00:00') AS DATETIME),
    CAST(CONCAT(CURRENT_DATE - INTERVAL 1 DAY, ' 08:15:00') AS DATETIME),
    CAST(CONCAT(CURRENT_DATE - INTERVAL 1 DAY, ' 08:00:45') AS DATETIME),
    CAST(CONCAT(CURRENT_DATE - INTERVAL 1 DAY, ' 08:45:00') AS DATETIME),
    CAST(CONCAT(CURRENT_DATE - INTERVAL 1 DAY, ' 08:45:00') AS DATETIME),
    SHA2('NON-REUSABLE-DEMO-TOKEN', 256), 1, 'closed', NULL, CURRENT_DATE - INTERVAL 1 DAY
)
ON DUPLICATE KEY UPDATE session_status = VALUES(session_status);

INSERT INTO attendance (
    attendance_id, student_id, session_id, time_in, status,
    latitude, longitude, location_accuracy_m, verification_status, marked_by_user_id
) VALUES
    (1, 1, 1, CAST(CONCAT(CURRENT_DATE - INTERVAL 1 DAY, ' 08:05:00') AS DATETIME), 'present',
     NULL, NULL, NULL, 'not_required', 2)
ON DUPLICATE KEY UPDATE status = VALUES(status);

-- PHP checks date and GPS ranges, GPS coordinate pairs, schedule times, session
-- assignments, and expiry order before saving records.
-- PHP also maintains the session date keys and active_student_id; unique indexes
-- prevent duplicate daily sessions and active enrollments.
-- This college edition includes four programs, QR attendance, GPS checks, and registration approval.
-- Teachers can create classes and schedules within their assigned program.
-- Teacher accounts use their employee ID as the sign-in name.
