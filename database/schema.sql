-- Editors Community / MySQL 8.x / InnoDB / utf8mb4
-- All timestamps are UTC. Apply once to a new database.
-- Never run this file against the legacy Supabase project.

SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE schema_migrations (
    migration VARCHAR(190) NOT NULL PRIMARY KEY,
    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(40) NOT NULL,
    display_name VARCHAR(100) NOT NULL,
    email VARCHAR(190) NULL,
    phone VARCHAR(32) NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('editor','employer','admin') NOT NULL,
    status ENUM('pending','active','suspended','rejected') NOT NULL DEFAULT 'pending',
    email_verified_at DATETIME NULL,
    phone_verified_at DATETIME NULL,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_role_status (role, status),
    KEY idx_users_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_login_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    attempt_key CHAR(64) NOT NULL,
    attempted_at DATETIME NOT NULL,
    KEY idx_auth_attempt_key_time (attempt_key, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE professions (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(60) NOT NULL,
    title_fa VARCHAR(100) NOT NULL,
    title_en VARCHAR(100) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_professions_slug (slug),
    KEY idx_professions_active_sort (is_active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE editor_profiles (
    user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    bio TEXT NULL,
    city VARCHAR(100) NULL,
    avatar_media_id BIGINT UNSIGNED NULL,
    is_available TINYINT(1) NOT NULL DEFAULT 1,
    completed_projects INT UNSIGNED NOT NULL DEFAULT 0,
    rating_average DECIMAL(3,2) NULL,
    rating_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_editor_profiles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT chk_editor_rating CHECK (rating_average IS NULL OR (rating_average >= 0 AND rating_average <= 5))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employer_profiles (
    user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    organization_name VARCHAR(160) NULL,
    city VARCHAR(100) NULL,
    contact_channel ENUM('phone','rubika','eitaa','telegram','email','other') NOT NULL DEFAULT 'phone',
    contact_value VARCHAR(190) NOT NULL,
    website_url VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_employer_profiles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employer_applications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    full_name VARCHAR(120) NOT NULL,
    city VARCHAR(100) NOT NULL,
    contact_channel ENUM('phone','rubika','eitaa','telegram','email','other') NOT NULL,
    contact_value VARCHAR(190) NOT NULL,
    description TEXT NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    review_note VARCHAR(1000) NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_employer_apps_status_created (status, created_at),
    CONSTRAINT fk_employer_apps_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_employer_apps_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_professions (
    user_id BIGINT UNSIGNED NOT NULL,
    profession_id SMALLINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, profession_id),
    KEY idx_user_professions_profession (profession_id, user_id),
    CONSTRAINT fk_user_professions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_user_professions_profession FOREIGN KEY (profession_id) REFERENCES professions(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE media_files (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_id BIGINT UNSIGNED NOT NULL,
    storage_disk VARCHAR(40) NOT NULL,
    object_key VARCHAR(500) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(120) NOT NULL,
    extension VARCHAR(16) NOT NULL,
    size_bytes BIGINT UNSIGNED NOT NULL,
    sha256 CHAR(64) NULL,
    visibility ENUM('public','private') NOT NULL DEFAULT 'private',
    purpose ENUM('general','portfolio','chat','order_reference','payment_receipt','delivery') NOT NULL DEFAULT 'general',
    scan_status ENUM('pending','clean','blocked','not_required') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY uq_media_storage_object (storage_disk, object_key),
    KEY idx_media_owner_created (owner_id, created_at),
    KEY idx_media_visibility_scan (visibility, scan_status),
    CONSTRAINT fk_media_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE editor_profiles
    ADD CONSTRAINT fk_editor_avatar_media FOREIGN KEY (avatar_media_id) REFERENCES media_files(id) ON DELETE SET NULL;

CREATE TABLE portfolio_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    editor_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(180) NOT NULL,
    description TEXT NULL,
    visibility ENUM('public','unlisted','private') NOT NULL DEFAULT 'public',
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    KEY idx_portfolio_editor_visibility (editor_id, visibility, sort_order),
    CONSTRAINT fk_portfolio_editor FOREIGN KEY (editor_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE portfolio_media (
    portfolio_item_id BIGINT UNSIGNED NOT NULL,
    media_file_id BIGINT UNSIGNED NOT NULL,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (portfolio_item_id, media_file_id),
    CONSTRAINT fk_portfolio_media_item FOREIGN KEY (portfolio_item_id) REFERENCES portfolio_items(id) ON DELETE CASCADE,
    CONSTRAINT fk_portfolio_media_file FOREIGN KEY (media_file_id) REFERENCES media_files(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    public_code CHAR(12) NOT NULL,
    employer_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(180) NOT NULL,
    description TEXT NOT NULL,
    budget_min DECIMAL(15,2) NULL,
    budget_max DECIMAL(15,2) NULL,
    currency CHAR(3) NOT NULL DEFAULT 'IRR',
    duration_days SMALLINT UNSIGNED NULL,
    deadline_at DATETIME NULL,
    status ENUM('open','assigned','in_progress','delivered','completed','cancelled','archived','disputed') NOT NULL DEFAULT 'open',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL,
    UNIQUE KEY uq_orders_public_code (public_code),
    KEY idx_orders_status_created (status, created_at),
    KEY idx_orders_employer_status (employer_id, status),
    CONSTRAINT fk_orders_employer FOREIGN KEY (employer_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_order_budget CHECK (
      (budget_min IS NULL OR budget_min >= 0) AND
      (budget_max IS NULL OR budget_max >= 0) AND
      (budget_min IS NULL OR budget_max IS NULL OR budget_max >= budget_min)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_professions (
    order_id BIGINT UNSIGNED NOT NULL,
    profession_id SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (order_id, profession_id),
    KEY idx_order_professions_profession (profession_id, order_id),
    CONSTRAINT fk_order_professions_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_order_professions_profession FOREIGN KEY (profession_id) REFERENCES professions(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE offers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    editor_id BIGINT UNSIGNED NOT NULL,
    price DECIMAL(15,2) NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'IRR',
    duration_days SMALLINT UNSIGNED NOT NULL,
    message VARCHAR(2000) NULL,
    status ENUM('pending','accepted','rejected','withdrawn') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_offer_order_editor (order_id, editor_id),
    KEY idx_offers_order_status (order_id, status),
    KEY idx_offers_editor_created (editor_id, created_at),
    CONSTRAINT fk_offers_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    CONSTRAINT fk_offers_editor FOREIGN KEY (editor_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_offer_price CHECK (price >= 0),
    CONSTRAINT chk_offer_duration CHECK (duration_days > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE projects (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    public_code CHAR(12) NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    offer_id BIGINT UNSIGNED NOT NULL,
    employer_id BIGINT UNSIGNED NOT NULL,
    editor_id BIGINT UNSIGNED NOT NULL,
    status ENUM('assigned','in_progress','delivered','completed','cancelled','disputed') NOT NULL DEFAULT 'assigned',
    agreed_price DECIMAL(15,2) NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'IRR',
    agreed_duration_days SMALLINT UNSIGNED NOT NULL,
    platform_fee_percent DECIMAL(5,2) NULL,
    deposit_percent DECIMAL(5,2) NULL,
    started_at DATETIME NULL,
    delivered_at DATETIME NULL,
    completed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_projects_public_code (public_code),
    UNIQUE KEY uq_projects_order (order_id),
    UNIQUE KEY uq_projects_offer (offer_id),
    KEY idx_projects_employer_status (employer_id, status),
    KEY idx_projects_editor_status (editor_id, status),
    CONSTRAINT fk_projects_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    CONSTRAINT fk_projects_offer FOREIGN KEY (offer_id) REFERENCES offers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_projects_employer FOREIGN KEY (employer_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_projects_editor FOREIGN KEY (editor_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT chk_project_price CHECK (agreed_price >= 0),
    CONSTRAINT chk_project_fee CHECK (platform_fee_percent IS NULL OR (platform_fee_percent >= 0 AND platform_fee_percent <= 100)),
    CONSTRAINT chk_project_deposit CHECK (deposit_percent IS NULL OR (deposit_percent >= 0 AND deposit_percent <= 100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE project_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    project_id BIGINT UNSIGNED NOT NULL,
    actor_id BIGINT UNSIGNED NULL,
    event_type VARCHAR(80) NOT NULL,
    from_status VARCHAR(40) NULL,
    to_status VARCHAR(40) NULL,
    note VARCHAR(1000) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_project_events_project_created (project_id, created_at),
    CONSTRAINT fk_project_events_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE RESTRICT,
    CONSTRAINT fk_project_events_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE project_deliveries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    project_id BIGINT UNSIGNED NOT NULL,
    editor_id BIGINT UNSIGNED NOT NULL,
    media_file_id BIGINT UNSIGNED NOT NULL,
    note VARCHAR(2000) NULL,
    access_status ENUM('locked','released','revoked') NOT NULL DEFAULT 'locked',
    submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    released_at DATETIME NULL,
    KEY idx_deliveries_project_status (project_id, access_status),
    CONSTRAINT fk_deliveries_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE RESTRICT,
    CONSTRAINT fk_deliveries_editor FOREIGN KEY (editor_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_deliveries_media FOREIGN KEY (media_file_id) REFERENCES media_files(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE conversations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NULL,
    project_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_conversations_order (order_id),
    KEY idx_conversations_project (project_id),
    CONSTRAINT fk_conversations_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    CONSTRAINT fk_conversations_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE RESTRICT,
    CONSTRAINT chk_conversation_context CHECK (
      (order_id IS NOT NULL AND project_id IS NULL) OR
      (order_id IS NULL AND project_id IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE conversation_participants (
    conversation_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_read_at DATETIME NULL,
    PRIMARY KEY (conversation_id, user_id),
    CONSTRAINT fk_conversation_participants_conversation FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE,
    CONSTRAINT fk_conversation_participants_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    conversation_id BIGINT UNSIGNED NOT NULL,
    sender_id BIGINT UNSIGNED NOT NULL,
    message_type ENUM('text','file','system') NOT NULL DEFAULT 'text',
    body TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    edited_at DATETIME NULL,
    deleted_at DATETIME NULL,
    KEY idx_messages_conversation_created (conversation_id, created_at),
    KEY idx_messages_sender_created (sender_id, created_at),
    CONSTRAINT fk_messages_conversation FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE RESTRICT,
    CONSTRAINT fk_messages_sender FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE message_attachments (
    message_id BIGINT UNSIGNED NOT NULL,
    media_file_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (message_id, media_file_id),
    CONSTRAINT fk_message_attachments_message FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
    CONSTRAINT fk_message_attachments_media FOREIGN KEY (media_file_id) REFERENCES media_files(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payment_records (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    project_id BIGINT UNSIGNED NOT NULL,
    payer_id BIGINT UNSIGNED NOT NULL,
    payment_type ENUM('deposit','milestone','final','other') NOT NULL DEFAULT 'deposit',
    amount DECIMAL(15,2) NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'IRR',
    provider VARCHAR(40) NOT NULL DEFAULT 'manual',
    provider_reference VARCHAR(190) NULL,
    idempotency_key VARCHAR(100) NULL,
    receipt_media_id BIGINT UNSIGNED NULL,
    status ENUM('awaiting_receipt','submitted','approved','rejected','cancelled') NOT NULL DEFAULT 'awaiting_receipt',
    reviewed_by BIGINT UNSIGNED NULL,
    review_note VARCHAR(1000) NULL,
    submitted_at DATETIME NULL,
    reviewed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_payment_idempotency (idempotency_key),
    KEY idx_payments_project_status (project_id, status),
    KEY idx_payments_payer_created (payer_id, created_at),
    CONSTRAINT fk_payments_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE RESTRICT,
    CONSTRAINT fk_payments_payer FOREIGN KEY (payer_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_payments_receipt FOREIGN KEY (receipt_media_id) REFERENCES media_files(id) ON DELETE RESTRICT,
    CONSTRAINT fk_payments_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT chk_payment_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payment_provider_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    provider VARCHAR(40) NOT NULL,
    external_event_id VARCHAR(190) NOT NULL,
    payload_sha256 CHAR(64) NOT NULL,
    processed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_payment_provider_event (provider, external_event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE academy_courses (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(100) NOT NULL,
    title VARCHAR(180) NOT NULL,
    summary VARCHAR(1000) NULL,
    description MEDIUMTEXT NULL,
    level ENUM('beginner','intermediate','advanced') NOT NULL,
    status ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
    cover_media_id BIGINT UNSIGNED NULL,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_academy_courses_slug (slug),
    KEY idx_academy_courses_status_sort (status, sort_order),
    CONSTRAINT fk_academy_cover FOREIGN KEY (cover_media_id) REFERENCES media_files(id) ON DELETE SET NULL,
    CONSTRAINT fk_academy_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE academy_applications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    course_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    motivation TEXT NULL,
    portfolio_count_snapshot TINYINT UNSIGNED NOT NULL DEFAULT 0,
    status ENUM('pending','approved','rejected','withdrawn') NOT NULL DEFAULT 'pending',
    reviewed_by BIGINT UNSIGNED NULL,
    review_note VARCHAR(1000) NULL,
    reviewed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_academy_application_course_user (course_id, user_id),
    KEY idx_academy_apps_status_created (status, created_at),
    CONSTRAINT fk_academy_apps_course FOREIGN KEY (course_id) REFERENCES academy_courses(id) ON DELETE RESTRICT,
    CONSTRAINT fk_academy_apps_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_academy_apps_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    type VARCHAR(80) NOT NULL,
    title VARCHAR(180) NOT NULL,
    body VARCHAR(500) NULL,
    resource_type VARCHAR(40) NULL,
    resource_id BIGINT UNSIGNED NULL,
    read_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_notifications_user_read_created (user_id, read_at, created_at),
    CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE admin_audit_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    admin_id BIGINT UNSIGNED NULL,
    action VARCHAR(100) NOT NULL,
    target_type VARCHAR(60) NOT NULL,
    target_id BIGINT UNSIGNED NULL,
    details JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_admin_audit_admin_created (admin_id, created_at),
    KEY idx_admin_audit_target (target_type, target_id),
    CONSTRAINT fk_admin_audit_admin FOREIGN KEY (admin_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE system_settings (
    setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
    setting_value JSON NOT NULL,
    description VARCHAR(500) NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_system_settings_updater FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE analytics_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    event_name VARCHAR(100) NOT NULL,
    actor_id BIGINT UNSIGNED NULL,
    session_key_hash CHAR(64) NULL,
    properties JSON NULL,
    occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_analytics_event_time (event_name, occurred_at),
    KEY idx_analytics_actor_time (actor_id, occurred_at),
    CONSTRAINT fk_analytics_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed initial profession catalog. IDs are intentionally generated; application code resolves by slug.
INSERT INTO professions (slug, title_fa, title_en, sort_order) VALUES
('thumbnail', 'طراحی تامنیل', 'Thumbnail Design', 10),
('trading-profile', 'پروفایل ترید', 'Trading Profile Design', 20),
('advertising-poster', 'پوستر تبلیغاتی', 'Advertising Poster', 30),
('logo-design', 'طراحی لوگو', 'Logo Design', 40),
('typography', 'تایپوگرافی', 'Typography', 50),
('motion-graphics', 'موشن گرافیک', 'Motion Graphics', 60),
('web-development', 'توسعه وب', 'Web Development', 70),
('programming', 'برنامه‌نویسی', 'Programming', 80),
('game-development', 'توسعه بازی', 'Game Development', 90),
('ui-ux', 'طراحی رابط و تجربه کاربری', 'UI/UX Design', 100);
