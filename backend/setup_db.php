<?php
require_once __DIR__ . '/utils/transaction_ids.php';
require_once __DIR__ . '/utils/renewal_history.php';

$host = "localhost";
$username = "root";
$password = "";

$conn = new mysqli($host, $username, $password);
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

$conn->query("CREATE DATABASE IF NOT EXISTS stock_management");
$conn->select_db("stock_management");

$historyExists = $conn->query("SHOW TABLES LIKE 'history'");
$legacyHistoryExists = $conn->query("SHOW TABLES LIKE 'customer_history'");
if ($historyExists && $historyExists->num_rows === 0 && $legacyHistoryExists && $legacyHistoryExists->num_rows > 0) {
    $conn->query('RENAME TABLE customer_history TO history');
}
$conn->query("CREATE TABLE IF NOT EXISTS history (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    customer_id INT DEFAULT NULL,
    module VARCHAR(100) NOT NULL,
    action VARCHAR(50) NOT NULL,
    field_changed VARCHAR(150) DEFAULT NULL,
    old_value TEXT DEFAULT NULL,
    new_value TEXT DEFAULT NULL,
    changed_by_user_id INT DEFAULT NULL,
    changed_by_name VARCHAR(150) DEFAULT NULL,
    changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_history_customer (customer_id),
    INDEX idx_history_action (action),
    INDEX idx_history_changed_at (changed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$conn->query("ALTER TABLE history MODIFY COLUMN action VARCHAR(100) NOT NULL");

$tables = [
    "CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        employee_name VARCHAR(150) DEFAULT NULL,
        mobile_no VARCHAR(20) DEFAULT NULL,
        username VARCHAR(50) NOT NULL UNIQUE,
        password VARCHAR(255) NOT NULL,
        credential_ciphertext TEXT DEFAULT NULL,
        credential_nonce VARCHAR(24) DEFAULT NULL,
        credential_tag VARCHAR(24) DEFAULT NULL,
        role VARCHAR(50) DEFAULT 'super_admin',
        role_id INT DEFAULT NULL,
        status ENUM('active','inactive') DEFAULT 'active',
        active_session_id CHAR(64) DEFAULT NULL,
        active_session_created_at DATETIME DEFAULT NULL,
        active_session_expires_at BIGINT UNSIGNED DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )",
    "CREATE TABLE IF NOT EXISTS roles (
        id INT AUTO_INCREMENT PRIMARY KEY,
        role_name VARCHAR(100) NOT NULL UNIQUE,
        description VARCHAR(255) DEFAULT NULL,
        status ENUM('active','inactive') DEFAULT 'active',
        is_system_role TINYINT(1) DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )",
    "CREATE TABLE IF NOT EXISTS permissions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        permission_key VARCHAR(100) NOT NULL UNIQUE,
        permission_name VARCHAR(150) NOT NULL,
        module VARCHAR(100) NOT NULL,
        action VARCHAR(50) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )",
    "CREATE TABLE IF NOT EXISTS role_permissions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        role_id INT NOT NULL,
        permission_id INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY unique_role_permission (role_id, permission_id),
        FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
        FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS attendance_settings (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
        office_start_time TIME NOT NULL,
        office_end_time TIME NOT NULL,
        full_day_hours DECIMAL(4,2) NOT NULL,
        half_day_hours DECIMAL(4,2) NOT NULL,
        inactivity_minutes SMALLINT UNSIGNED NOT NULL,
        timezone VARCHAR(64) NOT NULL,
        updated_by_user_id INT DEFAULT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_attendance_settings_updated_by FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS attendance_settings_history (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        office_start_time TIME NOT NULL,
        office_end_time TIME NOT NULL,
        full_day_hours DECIMAL(4,2) NOT NULL,
        half_day_hours DECIMAL(4,2) NOT NULL,
        inactivity_minutes SMALLINT UNSIGNED NOT NULL,
        timezone VARCHAR(64) NOT NULL,
        changed_by_user_id INT DEFAULT NULL,
        effective_at_utc DATETIME NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_attendance_settings_effective (effective_at_utc, id),
        CONSTRAINT fk_attendance_settings_history_user FOREIGN KEY (changed_by_user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS attendance_days (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT DEFAULT NULL,
        attendance_date DATE NOT NULL,
        employee_name_snapshot VARCHAR(150) NOT NULL,
        username_snapshot VARCHAR(50) NOT NULL,
        role_name_snapshot VARCHAR(100) NOT NULL,
        settings_history_id BIGINT UNSIGNED DEFAULT NULL,
        office_start_time TIME NOT NULL,
        office_end_time TIME NOT NULL,
        full_day_hours DECIMAL(4,2) NOT NULL,
        half_day_hours DECIMAL(4,2) NOT NULL,
        inactivity_minutes SMALLINT UNSIGNED NOT NULL,
        timezone VARCHAR(64) NOT NULL,
        total_work_seconds INT UNSIGNED NOT NULL DEFAULT 0,
        attendance_status ENUM('Present', 'Half Day', 'Absent') NOT NULL DEFAULT 'Absent',
        first_login_at_utc DATETIME DEFAULT NULL,
        final_logout_at_utc DATETIME DEFAULT NULL,
        late_seconds INT UNSIGNED NOT NULL DEFAULT 0,
        early_logout_seconds INT UNSIGNED NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_attendance_user_date (user_id, attendance_date),
        KEY idx_attendance_date_status (attendance_date, attendance_status),
        KEY idx_attendance_name (employee_name_snapshot),
        CONSTRAINT fk_attendance_days_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
        CONSTRAINT fk_attendance_days_settings FOREIGN KEY (settings_history_id) REFERENCES attendance_settings_history(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS attendance_sessions (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        day_id BIGINT UNSIGNED NOT NULL,
        user_id INT DEFAULT NULL,
        session_id CHAR(64) NOT NULL,
        login_at_utc DATETIME NOT NULL,
        logout_at_utc DATETIME DEFAULT NULL,
        session_duration_seconds INT UNSIGNED NOT NULL DEFAULT 0,
        logout_type ENUM('Manual', 'Auto', 'System') DEFAULT NULL,
        inactivity_timeout_seconds INT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_attendance_session_id (session_id),
        KEY idx_attendance_sessions_day (day_id, login_at_utc),
        KEY idx_attendance_sessions_user (user_id),
        CONSTRAINT fk_attendance_sessions_day FOREIGN KEY (day_id) REFERENCES attendance_days(id) ON DELETE CASCADE,
        CONSTRAINT fk_attendance_sessions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS crm_pipelines (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        pipeline_name VARCHAR(100) NOT NULL,
        description TEXT DEFAULT NULL,
        status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active',
        display_order INT NOT NULL DEFAULT 0,
        created_by_user_id INT DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_crm_pipeline_name (pipeline_name),
        KEY idx_crm_pipeline_status (status, display_order),
        CONSTRAINT fk_crm_pipeline_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS crm_campaigns (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        pipeline_id INT UNSIGNED NOT NULL,
        manager_user_id INT DEFAULT NULL,
        campaign_name VARCHAR(150) NOT NULL,
        campaign_type VARCHAR(100) DEFAULT NULL,
        lead_source VARCHAR(50) NOT NULL DEFAULT 'Manual',
        start_date DATE NOT NULL,
        end_date DATE DEFAULT NULL,
        description TEXT DEFAULT NULL,
        status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active',
        created_by_user_id INT DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_crm_campaign_name (pipeline_id, campaign_name),
        KEY idx_crm_campaign_pipeline (pipeline_id, status),
        KEY idx_crm_campaign_manager (manager_user_id),
        CONSTRAINT fk_crm_campaign_pipeline FOREIGN KEY (pipeline_id) REFERENCES crm_pipelines(id) ON DELETE CASCADE,
        CONSTRAINT fk_crm_campaign_manager FOREIGN KEY (manager_user_id) REFERENCES users(id) ON DELETE SET NULL,
        CONSTRAINT fk_crm_campaign_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS crm_lead_status_master (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        status_name VARCHAR(100) NOT NULL,
        status_type ENUM('Open', 'Active', 'Resolved', 'Lost') NOT NULL DEFAULT 'Open',
        color VARCHAR(20) NOT NULL DEFAULT '#6c757d',
        display_order INT NOT NULL DEFAULT 0,
        status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active',
        created_by_user_id INT DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_crm_status_name (status_name),
        KEY idx_crm_status_active_order (status, display_order),
        CONSTRAINT fk_crm_status_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS crm_lead_stage_master (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        stage_name VARCHAR(100) NOT NULL,
        description TEXT DEFAULT NULL,
        display_order INT NOT NULL DEFAULT 0,
        status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active',
        created_by_user_id INT DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_crm_lead_stage_name (stage_name),
        KEY idx_crm_lead_stage_active_order (status, display_order),
        CONSTRAINT fk_crm_lead_stage_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS crm_leads (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        pipeline_id INT UNSIGNED NOT NULL,
        campaign_id INT UNSIGNED DEFAULT NULL,
        lead_name VARCHAR(150) NOT NULL,
        mobile_no VARCHAR(20) NOT NULL,
        alternate_mobile_no VARCHAR(20) DEFAULT NULL,
        email VARCHAR(150) DEFAULT NULL,
        location VARCHAR(150) NOT NULL,
        pincode VARCHAR(10) DEFAULT NULL,
        lead_source VARCHAR(50) NOT NULL DEFAULT 'Manual',
        customer_need TEXT DEFAULT NULL,
        priority VARCHAR(50) NOT NULL DEFAULT 'Normal',
        lead_status_id INT UNSIGNED DEFAULT NULL,
        lead_stage_id INT UNSIGNED DEFAULT NULL,
        remarks TEXT DEFAULT NULL,
        closure_reason VARCHAR(100) DEFAULT NULL,
        assigned_user_id INT DEFAULT NULL,
        assigned_by_user_id INT DEFAULT NULL,
        assigned_at TIMESTAMP NULL DEFAULT NULL,
        created_by_user_id INT DEFAULT NULL,
        deleted_at DATETIME DEFAULT NULL,
        deleted_by_user_id INT DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_crm_leads_pipeline (pipeline_id),
        KEY idx_crm_leads_campaign (campaign_id),
        KEY idx_crm_leads_status (lead_status_id),
        KEY idx_crm_leads_stage (lead_stage_id),
        KEY idx_crm_leads_assignee (assigned_user_id),
        KEY idx_crm_leads_creator (created_by_user_id),
        KEY idx_crm_leads_deleted_at (deleted_at),
        KEY idx_crm_leads_source (lead_source),
        CONSTRAINT fk_crm_lead_pipeline FOREIGN KEY (pipeline_id) REFERENCES crm_pipelines(id) ON DELETE RESTRICT,
        CONSTRAINT fk_crm_lead_campaign FOREIGN KEY (campaign_id) REFERENCES crm_campaigns(id) ON DELETE SET NULL,
        CONSTRAINT fk_crm_lead_status FOREIGN KEY (lead_status_id) REFERENCES crm_lead_status_master(id) ON DELETE RESTRICT,
        CONSTRAINT fk_crm_lead_stage FOREIGN KEY (lead_stage_id) REFERENCES crm_lead_stage_master(id) ON DELETE RESTRICT,
        CONSTRAINT fk_crm_lead_assignee FOREIGN KEY (assigned_user_id) REFERENCES users(id) ON DELETE SET NULL,
        CONSTRAINT fk_crm_lead_assigner FOREIGN KEY (assigned_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
        CONSTRAINT fk_crm_lead_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
        CONSTRAINT fk_crm_lead_deleted_by FOREIGN KEY (deleted_by_user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS crm_lead_assignments (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        lead_id INT UNSIGNED NOT NULL,
        assigned_to_user_id INT NOT NULL,
        assigned_by_user_id INT NOT NULL,
        assignment_type ENUM('Distribution', 'Reassign') NOT NULL DEFAULT 'Distribution',
        assignment_notes TEXT DEFAULT NULL,
        assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_crm_assignment_lead (lead_id),
        KEY idx_crm_assignment_user (assigned_to_user_id),
        CONSTRAINT fk_crm_assignment_lead FOREIGN KEY (lead_id) REFERENCES crm_leads(id) ON DELETE CASCADE,
        CONSTRAINT fk_crm_assignment_to_user FOREIGN KEY (assigned_to_user_id) REFERENCES users(id) ON DELETE RESTRICT,
        CONSTRAINT fk_crm_assignment_by_user FOREIGN KEY (assigned_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS crm_lead_transfer_history (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        lead_id INT UNSIGNED NOT NULL,
        previous_employee_id INT NOT NULL,
        new_employee_id INT NOT NULL,
        transferred_by_user_id INT NOT NULL,
        transfer_reason VARCHAR(1000) NOT NULL,
        transfer_type ENUM('Single', 'Bulk') NOT NULL,
        transferred_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_crm_transfer_lead_date (lead_id, transferred_at, id),
        KEY idx_crm_transfer_previous_employee (previous_employee_id),
        KEY idx_crm_transfer_new_employee (new_employee_id),
        KEY idx_crm_transfer_actor (transferred_by_user_id),
        CONSTRAINT fk_crm_transfer_lead FOREIGN KEY (lead_id) REFERENCES crm_leads(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS crm_lead_followups (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        lead_id INT UNSIGNED NOT NULL,
        current_status_id INT UNSIGNED DEFAULT NULL,
        customer_need TEXT DEFAULT NULL,
        call_outcome VARCHAR(100) DEFAULT NULL,
        remarks TEXT DEFAULT NULL,
        next_followup_date DATE DEFAULT NULL,
        next_followup_time TIME DEFAULT NULL,
        completed_at DATETIME DEFAULT NULL,
        cancelled_at DATETIME DEFAULT NULL,
        cancellation_reason VARCHAR(150) DEFAULT NULL,
        closure_reason VARCHAR(100) DEFAULT NULL,
        updated_by_user_id INT DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_crm_followup_lead (lead_id),
        KEY idx_crm_followup_status (current_status_id),
        KEY idx_crm_followup_due_date (next_followup_date),
        KEY idx_crm_followup_active_schedule (lead_id, completed_at, cancelled_at, next_followup_date),
        CONSTRAINT fk_crm_followup_lead FOREIGN KEY (lead_id) REFERENCES crm_leads(id) ON DELETE CASCADE,
        CONSTRAINT fk_crm_followup_status FOREIGN KEY (current_status_id) REFERENCES crm_lead_status_master(id) ON DELETE RESTRICT,
        CONSTRAINT fk_crm_followup_user FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS crm_lead_closure_forms (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        lead_id INT UNSIGNED NOT NULL,
        platform_id INT DEFAULT NULL,
        customer_id INT DEFAULT NULL,
        customer_number VARCHAR(50) DEFAULT NULL,
        vehicle_type VARCHAR(100) DEFAULT NULL,
        vehicle_number TEXT DEFAULT NULL,
        commitment_date DATE DEFAULT NULL,
        location VARCHAR(150) DEFAULT NULL,
        pincode VARCHAR(10) DEFAULT NULL,
        device_type VARCHAR(100) DEFAULT NULL,
        validity_months INT DEFAULT NULL,
        device_count INT UNSIGNED NOT NULL DEFAULT 0,
        amount DECIMAL(12,2) DEFAULT NULL,
        amount_status VARCHAR(50) DEFAULT NULL,
        amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        app_name VARCHAR(100) DEFAULT NULL,
        submission_status ENUM('Draft', 'Submitted', 'Pending Approval', 'Approved', 'Rejected') NOT NULL DEFAULT 'Draft',
        submitted_by_user_id INT DEFAULT NULL,
        submitted_at DATETIME DEFAULT NULL,
        reviewed_by_user_id INT DEFAULT NULL,
        approved_by_user_id INT DEFAULT NULL,
        approved_at TIMESTAMP NULL DEFAULT NULL,
        reviewed_at DATETIME DEFAULT NULL,
        rejection_reason TEXT DEFAULT NULL,
        installation_assignment_notes TEXT DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_crm_closure_lead (lead_id),
        UNIQUE KEY uq_crm_closure_customer (customer_id),
        KEY idx_crm_closure_platform (platform_id),
        KEY idx_crm_closure_status (submission_status),
        CONSTRAINT fk_crm_closure_lead FOREIGN KEY (lead_id) REFERENCES crm_leads(id) ON DELETE CASCADE,
        CONSTRAINT fk_crm_closure_submitter FOREIGN KEY (submitted_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
        CONSTRAINT fk_crm_closure_approver FOREIGN KEY (approved_by_user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS crm_notifications (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id INT NOT NULL,
        title VARCHAR(150) NOT NULL,
        message TEXT NOT NULL,
        notification_type VARCHAR(50) NOT NULL DEFAULT 'info',
        related_entity_type VARCHAR(50) DEFAULT NULL,
        related_entity_id INT DEFAULT NULL,
        is_read TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_crm_notification_user (user_id, is_read, created_at),
        CONSTRAINT fk_crm_notification_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS employee_working_reports (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        employee_id INT NOT NULL,
        employee_code VARCHAR(24) NOT NULL,
        employee_name VARCHAR(150) NOT NULL,
        role_name VARCHAR(100) NOT NULL,
        period_start DATETIME NOT NULL,
        period_end DATETIME NOT NULL,
        timezone_name VARCHAR(64) NOT NULL,
        status ENUM('queued', 'processing', 'generated', 'failed') NOT NULL DEFAULT 'queued',
        file_path VARCHAR(255) DEFAULT NULL,
        generated_at DATETIME DEFAULT NULL,
        attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
        error_details TEXT DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_employee_report_period (employee_id, period_start, period_end),
        KEY idx_employee_report_period (period_end, employee_id),
        KEY idx_employee_report_status (status, updated_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS employee_working_report_schedule (
        id TINYINT UNSIGNED NOT NULL,
        last_period_end DATETIME DEFAULT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS stock_alert_settings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        owner_type ENUM('dealer', 'technician') NOT NULL,
        owner_id INT NOT NULL,
        asset_type ENUM('device', 'sim', 'both') NOT NULL DEFAULT 'device',
        device_model_id INT DEFAULT NULL,
        sim_type_id INT DEFAULT NULL,
        min_count INT NOT NULL DEFAULT 0,
        minimum_device_count INT NOT NULL DEFAULT 0,
        minimum_sim_count INT NOT NULL DEFAULT 0,
        notes TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY unique_alert_config (owner_type, owner_id, asset_type, device_model_id, sim_type_id)
    )",
    "CREATE TABLE IF NOT EXISTS device_alert_settings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        alert_type VARCHAR(100) NOT NULL,
        enabled TINYINT(1) DEFAULT 1,
        threshold INT DEFAULT 0,
        notification_status VARCHAR(50) DEFAULT 'enabled',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )",
    "CREATE TABLE IF NOT EXISTS device_types (
        id INT AUTO_INCREMENT PRIMARY KEY,
        device_type VARCHAR(100) NOT NULL UNIQUE,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )",
    "CREATE TABLE IF NOT EXISTS sim_types (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sim_type VARCHAR(100) NOT NULL UNIQUE
    )",
    "CREATE TABLE IF NOT EXISTS sim_validities (
        id INT AUTO_INCREMENT PRIMARY KEY,
        months INT NOT NULL UNIQUE,
        status ENUM('active', 'inactive') DEFAULT 'active',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )",
    "CREATE TABLE IF NOT EXISTS devices (
        id INT AUTO_INCREMENT PRIMARY KEY,
        purchase_date DATE NOT NULL,
        device_model_id INT NOT NULL,
        device_condition ENUM('New Device', 'Old Device') NOT NULL DEFAULT 'New Device',
        imei_no VARCHAR(15) NOT NULL UNIQUE,
        notes TEXT NULL,
        status ENUM('available', 'allocated', 'used', 'reserved') DEFAULT 'available',
        deleted_at DATETIME DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (device_model_id) REFERENCES device_types(id) ON DELETE RESTRICT
    )",
    "CREATE TABLE IF NOT EXISTS sims (
        id INT AUTO_INCREMENT PRIMARY KEY,
        purchase_date DATE NOT NULL,
        sim_no VARCHAR(13) NOT NULL UNIQUE,
        sim_type VARCHAR(20) DEFAULT NULL,
        sim_validity_id INT DEFAULT NULL,
        notes TEXT NULL,
        status ENUM('available', 'allocated', 'used', 'reserved') DEFAULT 'available',
        deleted_at DATETIME DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )",
    "CREATE TABLE IF NOT EXISTS dealers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        dealer_name VARCHAR(100) NOT NULL,
        mobile_no VARCHAR(15) NOT NULL,
        alternate_mobile_no VARCHAR(10) DEFAULT NULL,
        location VARCHAR(255) NOT NULL,
        delivery_address_line1 VARCHAR(255) DEFAULT NULL,
        delivery_address_line2 VARCHAR(255) DEFAULT NULL,
        delivery_city VARCHAR(100) DEFAULT NULL,
        delivery_district VARCHAR(100) DEFAULT NULL,
        delivery_state VARCHAR(100) DEFAULT NULL,
        delivery_pincode VARCHAR(10) DEFAULT NULL,
        enrolled_date DATE NOT NULL,
        installation_status ENUM('Onsite', 'Offsite', 'Not Willing') NOT NULL,
        status ENUM('active','inactive') NOT NULL DEFAULT 'active',
        software VARCHAR(50) DEFAULT NULL,
        notes TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )",
    "CREATE TABLE IF NOT EXISTS technicians (
        id INT AUTO_INCREMENT PRIMARY KEY,
        technician_name VARCHAR(100) NOT NULL,
        mobile_no VARCHAR(15) NOT NULL,
        alternate_mobile_no VARCHAR(10) DEFAULT NULL,
        location VARCHAR(255) NOT NULL,
        delivery_address_line1 VARCHAR(255) DEFAULT NULL,
        delivery_address_line2 VARCHAR(255) DEFAULT NULL,
        delivery_city VARCHAR(100) DEFAULT NULL,
        delivery_district VARCHAR(100) DEFAULT NULL,
        delivery_state VARCHAR(100) DEFAULT NULL,
        delivery_pincode VARCHAR(10) DEFAULT NULL,
        enrolled_date DATE NOT NULL,
        status ENUM('active','inactive') NOT NULL DEFAULT 'active',
        notes TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )",
    "CREATE TABLE IF NOT EXISTS stock_allocations (
        id INT AUTO_INCREMENT PRIMARY KEY,
        owner_type ENUM('dealer', 'technician') NOT NULL,
        owner_id INT NOT NULL,
        device_id INT DEFAULT NULL,
        sim_id INT DEFAULT NULL,
        allocation_type ENUM('ET', 'dealer', 'technician') DEFAULT 'ET',
        allocation_date DATE NOT NULL,
        device_amount DECIMAL(10,2) DEFAULT 0.00,
        sim_amount DECIMAL(10,2) DEFAULT 0.00,
        total_amount DECIMAL(10,2) DEFAULT 0.00,
        amount_paid DECIMAL(10,2) DEFAULT 0.00,
        pending_amount DECIMAL(10,2) DEFAULT 0.00,
        software VARCHAR(50) DEFAULT NULL,
        payment_status ENUM('Paid', 'Partially Paid', 'Not Paid') DEFAULT 'Not Paid',
        payment_date DATE DEFAULT NULL,
        payment_mode VARCHAR(100) DEFAULT NULL,
        transaction_id CHAR(6) DEFAULT NULL,
        notes TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_stock_allocations_owner (owner_type, owner_id),
        INDEX idx_stock_allocations_owner_device (owner_type, owner_id, device_id),
        INDEX idx_stock_allocations_owner_sim (owner_type, owner_id, sim_id),
        INDEX idx_stock_allocations_owner_created (owner_type, owner_id, created_at),
        FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE SET NULL,
        FOREIGN KEY (sim_id) REFERENCES sims(id) ON DELETE SET NULL
    )",
    "CREATE TABLE IF NOT EXISTS dealer_sim_allocation_payments (
        id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        allocation_id INT NOT NULL,
        idempotency_key VARCHAR(64) NOT NULL,
        total_amount_due DECIMAL(10,2) NOT NULL,
        amount_paid DECIMAL(10,2) NOT NULL,
        amount_pending DECIMAL(10,2) NOT NULL,
        payment_mode VARCHAR(50) DEFAULT NULL,
        transaction_id CHAR(6) DEFAULT NULL,
        payment_date DATE DEFAULT NULL,
        payment_status VARCHAR(30) NOT NULL,
        remarks TEXT NULL,
        is_legacy_snapshot TINYINT(1) NOT NULL DEFAULT 0,
        created_by INT DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_dealer_sim_payment_request (allocation_id, idempotency_key),
        INDEX idx_dealer_sim_payments_allocation (allocation_id, id),
        CONSTRAINT fk_dealer_sim_payment_allocation FOREIGN KEY (allocation_id) REFERENCES stock_allocations(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS dealer_allocation_payment_requests (
        id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        allocation_id INT NOT NULL,
        request_key VARCHAR(64) NOT NULL,
        payload_hash CHAR(64) NOT NULL DEFAULT '',
        transaction_id CHAR(6) DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_dealer_allocation_payment_request (allocation_id, request_key),
        INDEX idx_dealer_allocation_payment_request_key (request_key),
        CONSTRAINT fk_dealer_allocation_payment_request_allocation FOREIGN KEY (allocation_id) REFERENCES stock_allocations(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS stock_transfers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        allocation_id INT DEFAULT NULL,
        device_id INT DEFAULT NULL,
        sim_id INT DEFAULT NULL,
        from_owner_type ENUM('dealer', 'technician') NOT NULL,
        from_owner_id INT NOT NULL,
        from_owner_name VARCHAR(150) NOT NULL,
        to_owner_type ENUM('dealer', 'technician') NOT NULL,
        to_owner_id INT NOT NULL,
        to_owner_name VARCHAR(150) NOT NULL,
        transfer_date DATE NOT NULL,
        transferred_by_user_id INT DEFAULT NULL,
        previous_status VARCHAR(50) DEFAULT 'Allocated',
        new_status VARCHAR(50) DEFAULT 'Allocated',
        notes TEXT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE SET NULL,
        FOREIGN KEY (sim_id) REFERENCES sims(id) ON DELETE SET NULL
    )",
    "CREATE TABLE IF NOT EXISTS stock_transactions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        device_id INT DEFAULT NULL,
        sim_id INT DEFAULT NULL,
        from_owner_type ENUM('dealer', 'technician') DEFAULT NULL,
        from_owner_id INT DEFAULT NULL,
        to_owner_type ENUM('dealer', 'technician') DEFAULT NULL,
        to_owner_id INT DEFAULT NULL,
        transaction_type ENUM('ALLOCATE', 'USE', 'RETURN') NOT NULL,
        usage_type ENUM('ET', 'TECHNICIAN', 'DEALER') DEFAULT NULL,
        transaction_date DATE NOT NULL,
        notes TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_stock_transactions_device_owner (device_id, from_owner_type, from_owner_id, transaction_type),
        FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE SET NULL,
        FOREIGN KEY (sim_id) REFERENCES sims(id) ON DELETE SET NULL
    )",
    "CREATE TABLE IF NOT EXISTS courier_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        request_code VARCHAR(50) DEFAULT NULL,
        courier_to_person ENUM('Dealer', 'Technician', 'Customer') NOT NULL DEFAULT 'Dealer',
        dealer_id INT DEFAULT NULL,
        technician_id INT DEFAULT NULL,
        customer_id INT DEFAULT NULL,
        asset_type ENUM('device', 'sim', 'both') NOT NULL,
        device_model_id INT DEFAULT NULL,
        device_id INT DEFAULT NULL,
        sim_type VARCHAR(100) DEFAULT NULL,
        sim_id INT DEFAULT NULL,
        software VARCHAR(100) DEFAULT NULL,
        request_date DATE NOT NULL,
        notes TEXT DEFAULT NULL,
        courier_date DATE NOT NULL,
        tracking_id VARCHAR(100) DEFAULT NULL,
        courier_status ENUM('Pending', 'Reached', 'Not Reached') NOT NULL DEFAULT 'Pending',
        recipient_verification_status ENUM('Pending', 'Approved', 'Rejected') DEFAULT NULL,
        recipient_verified_by_user_id INT DEFAULT NULL,
        recipient_verified_at DATETIME DEFAULT NULL,
        recipient_verification_reason TEXT DEFAULT NULL,
        courier_reason TEXT DEFAULT NULL,
        delivery_recipient_name VARCHAR(150) DEFAULT NULL,
        delivery_mobile_no VARCHAR(20) DEFAULT NULL,
        delivery_address_line1 VARCHAR(255) DEFAULT NULL,
        delivery_address_line2 VARCHAR(255) DEFAULT NULL,
        delivery_city VARCHAR(100) DEFAULT NULL,
        delivery_district VARCHAR(100) DEFAULT NULL,
        delivery_state VARCHAR(100) DEFAULT NULL,
        delivery_pincode VARCHAR(10) DEFAULT NULL,
        delivery_notes TEXT DEFAULT NULL,
        payment_amount DECIMAL(12,2) DEFAULT NULL,
        payment_status ENUM('Pending', 'Paid') NOT NULL DEFAULT 'Pending',
        payment_method VARCHAR(50) DEFAULT NULL,
        payment_transaction_id VARCHAR(100) DEFAULT NULL,
        payment_date DATE DEFAULT NULL,
        payment_notes TEXT DEFAULT NULL,
        approval_status ENUM('Pending Approval', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending Approval',
        requested_by_user_id INT DEFAULT NULL,
        requested_by_name VARCHAR(150) DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_courier_dealer (dealer_id),
        INDEX idx_courier_approval (approval_status),
        INDEX idx_courier_recipient_verification (recipient_verification_status, courier_status, courier_to_person),
        INDEX idx_courier_device (device_id),
        INDEX idx_courier_sim (sim_id),
        FOREIGN KEY (dealer_id) REFERENCES dealers(id) ON DELETE SET NULL,
        FOREIGN KEY (device_model_id) REFERENCES device_types(id) ON DELETE SET NULL,
        FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE SET NULL,
        FOREIGN KEY (sim_id) REFERENCES sims(id) ON DELETE SET NULL
    )",
    "CREATE TABLE IF NOT EXISTS renewal_settings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        expired_to_safe_days INT NOT NULL DEFAULT 10,
        safe_to_deactive_days INT NOT NULL DEFAULT 10,
        dealer_expired_to_safe_days INT NOT NULL DEFAULT 10,
        dealer_safe_to_deactive_days INT NOT NULL DEFAULT 10,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )",
    "CREATE TABLE IF NOT EXISTS customer_renewals (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        customer_id INT NOT NULL,
        vehicle_id INT DEFAULT NULL,
        installation_date DATE NOT NULL,
        next_renewal_date DATE DEFAULT NULL,
        validity_months INT NOT NULL,
        sim_status ENUM('Active','Renewed','Deactive','Expired','Safe Custody') NOT NULL DEFAULT 'Active',
        expired_to_safe_days INT DEFAULT NULL,
        safe_to_deactive_days INT DEFAULT NULL,
        last_renewed_date DATE DEFAULT NULL,
        safe_custody_date DATE DEFAULT NULL,
        assigned_user_id INT DEFAULT NULL,
        assigned_by_user_id INT DEFAULT NULL,
        assigned_at DATETIME DEFAULT NULL,
        followup_assignment_after_id INT UNSIGNED NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_customer_renewal_vehicle (vehicle_id),
        INDEX idx_customer_renewal_customer (customer_id),
        INDEX idx_customer_next_renewal (next_renewal_date),
        INDEX idx_customer_sim_status (sim_status),
        INDEX idx_customer_renewal_assignee (assigned_user_id),
        CONSTRAINT fk_customer_renewal_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON UPDATE CASCADE ON DELETE CASCADE,
        CONSTRAINT fk_customer_renewal_vehicle FOREIGN KEY (vehicle_id) REFERENCES customer_vehicle_details(id) ON UPDATE CASCADE ON DELETE CASCADE,
        CONSTRAINT fk_customer_renewal_assignee FOREIGN KEY (assigned_user_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL,
        CONSTRAINT fk_customer_renewal_assigner FOREIGN KEY (assigned_by_user_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL
    )",
    "CREATE TABLE IF NOT EXISTS renewal_followup_statuses (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        status_name VARCHAR(100) NOT NULL,
        status_type ENUM('Open', 'Active', 'Resolved', 'Lost') NOT NULL DEFAULT 'Open',
        color VARCHAR(20) NOT NULL DEFAULT '#6c757d',
        display_order INT NOT NULL DEFAULT 0,
        status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active',
        created_by_user_id INT DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_renewal_followup_status_name (status_name),
        KEY idx_renewal_followup_status_active_order (status, display_order),
        CONSTRAINT fk_renewal_followup_status_creator FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL
    )",
    "CREATE TABLE IF NOT EXISTS customer_renewal_followups (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        renewal_id INT NOT NULL,
        renewal_status_id INT UNSIGNED NOT NULL,
        remarks TEXT NOT NULL,
        next_followup_date DATE DEFAULT NULL,
        next_followup_time TIME DEFAULT NULL,
        recorded_by_user_id INT DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_customer_renewal_followup_renewal (renewal_id, id),
        KEY idx_customer_renewal_followup_due (next_followup_date),
        CONSTRAINT fk_customer_renewal_followup_renewal FOREIGN KEY (renewal_id) REFERENCES customer_renewals(id) ON DELETE CASCADE,
        CONSTRAINT fk_customer_renewal_followup_status FOREIGN KEY (renewal_status_id) REFERENCES renewal_followup_statuses(id) ON DELETE RESTRICT,
        CONSTRAINT fk_customer_renewal_followup_user FOREIGN KEY (recorded_by_user_id) REFERENCES users(id) ON DELETE SET NULL
    )",
    "CREATE TABLE IF NOT EXISTS customer_cash_collections (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        customer_id INT NOT NULL,
        payment_id INT NOT NULL,
        installation_id INT NOT NULL,
        recipient_type ENUM('Technician', 'Dealer', 'ET') NOT NULL,
        recipient_id INT DEFAULT NULL,
        amount_collected DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        amount_remitted DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        pending_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        settlement_status ENUM('Pending', 'Partially Paid', 'Paid') NOT NULL DEFAULT 'Pending',
        settlement_date DATE DEFAULT NULL,
        payment_mode VARCHAR(50) DEFAULT NULL,
        transaction_id CHAR(6) DEFAULT NULL,
        notes TEXT DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_customer_cash_collection_payment (customer_id, payment_id),
        INDEX idx_cash_collection_recipient (recipient_type, recipient_id),
        INDEX idx_cash_collection_customer (customer_id),
        FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
        FOREIGN KEY (payment_id) REFERENCES customer_payments(id) ON DELETE CASCADE,
        FOREIGN KEY (installation_id) REFERENCES customer_installations(id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS cash_collection_settlements (
        id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        recipient_type ENUM('Technician', 'Dealer') NOT NULL,
        recipient_id INT NOT NULL,
        settlement_amount DECIMAL(12,2) NOT NULL,
        outstanding_before DECIMAL(12,2) NOT NULL,
        outstanding_after DECIMAL(12,2) NOT NULL,
        settlement_date DATE NOT NULL,
        payment_mode VARCHAR(50) NOT NULL,
        transaction_id CHAR(6) DEFAULT NULL,
        notes TEXT DEFAULT NULL,
        settled_by_user_id INT DEFAULT NULL,
        settled_by_name VARCHAR(150) DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_cash_settlement_recipient (recipient_type, recipient_id),
        INDEX idx_cash_settlement_created_at (created_at)
    )",
    "CREATE TABLE IF NOT EXISTS cash_collection_settlement_allocations (
        id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        settlement_id BIGINT NOT NULL,
        collection_id INT NOT NULL,
        customer_id INT NOT NULL,
        amount_allocated DECIMAL(12,2) NOT NULL,
        outstanding_before DECIMAL(12,2) NOT NULL,
        outstanding_after DECIMAL(12,2) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_cash_settlement_collection (settlement_id, collection_id),
        INDEX idx_cash_allocation_collection (collection_id),
        FOREIGN KEY (settlement_id) REFERENCES cash_collection_settlements(id) ON DELETE CASCADE,
        FOREIGN KEY (collection_id) REFERENCES customer_cash_collections(id) ON DELETE CASCADE,
        FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
    )",
        "CREATE TABLE IF NOT EXISTS support_questions (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            question TEXT NOT NULL,
            answer TEXT NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            display_order INT NOT NULL DEFAULT 0,
            created_by INT DEFAULT NULL,
            updated_by INT DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_support_questions_active (is_active, display_order)
        )",
        "CREATE TABLE IF NOT EXISTS support_tickets (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            ticket_id VARCHAR(30) DEFAULT NULL UNIQUE,
            customer_id INT NOT NULL,
            vehicle_id INT DEFAULT NULL,
            issue TEXT NOT NULL,
            priority ENUM('Low', 'Medium', 'High', 'Urgent') NOT NULL DEFAULT 'Medium',
            assigned_to_user_id INT DEFAULT NULL,
            status ENUM('Open', 'Assigned', 'In Progress', 'Resolved', 'Closed') NOT NULL DEFAULT 'Open',
            resolution_notes TEXT DEFAULT NULL,
            created_by_user_id INT NOT NULL,
            closed_by_user_id INT DEFAULT NULL,
            closed_at DATETIME DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_support_ticket_customer (customer_id),
            INDEX idx_support_ticket_assigned (assigned_to_user_id),
            INDEX idx_support_ticket_status (status)
        )",
    "CREATE TABLE IF NOT EXISTS renewal_history (
        id INT AUTO_INCREMENT PRIMARY KEY,
        renewal_id INT NOT NULL,
        allocation_id INT DEFAULT NULL,
        customer_id INT NOT NULL,
        action_type VARCHAR(50) NOT NULL,
        action_date DATE NOT NULL,
        old_status VARCHAR(50) DEFAULT NULL,
        new_status VARCHAR(50) DEFAULT NULL,
        old_validity_months INT DEFAULT NULL,
        new_validity_months INT DEFAULT NULL,
        old_renewal_date DATE DEFAULT NULL,
        new_renewal_date DATE DEFAULT NULL,
        payment_amount DECIMAL(10,2) DEFAULT 0.00,
        amount_paid DECIMAL(10,2) DEFAULT 0.00,
        amount_pending DECIMAL(10,2) DEFAULT 0.00,
        payment_mode VARCHAR(50) DEFAULT NULL,
        payment_date DATE DEFAULT NULL,
        transaction_id CHAR(6) DEFAULT NULL,
        changed_by INT DEFAULT NULL,
        bulk_payment_request_key VARCHAR(64) DEFAULT NULL,
        source_history_id INT DEFAULT NULL,
        source_balance_updated TINYINT(1) NOT NULL DEFAULT 1,
        notes TEXT NULL,
        previous_state_json LONGTEXT DEFAULT NULL,
        result_state_json LONGTEXT DEFAULT NULL,
        undone_at DATETIME DEFAULT NULL,
        undone_by INT DEFAULT NULL,
        undo_reason VARCHAR(500) DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )"
];

$conn->query("INSERT IGNORE INTO renewal_settings (id, expired_to_safe_days, safe_to_deactive_days) VALUES (1, 10, 10)");

foreach ($tables as $sql) {
    if ($conn->query($sql) === TRUE) {
        echo "Table migration completed\n";
    } else {
        echo "Error creating table: " . $conn->error . "\n";
    }
}

$paymentModesTableSql = "CREATE TABLE IF NOT EXISTS payment_modes (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    mode_name VARCHAR(50) NOT NULL,
    status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_payment_modes_name (mode_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
if (!$conn->query($paymentModesTableSql)) {
    echo "Error creating payment modes table: " . $conn->error . "\n";
} else {
    $paymentModeSeed = $conn->prepare('INSERT IGNORE INTO payment_modes (mode_name) VALUES (?)');
    if (!$paymentModeSeed) {
        echo "Error preparing payment mode seeds: " . $conn->error . "\n";
    } else {
        foreach (['ET Gpay', 'ET Phonepe', 'ET Paytm', 'ET Account', '8002 Gpay', '8002 Phonepe', '8002 Paytm', 'Wati Gpay', 'Wati Phonepe', 'Wati Paytm', 'PG Gateway', 'Cash'] as $paymentModeName) {
            $paymentModeSeed->bind_param('s', $paymentModeName);
            if (!$paymentModeSeed->execute()) {
                echo "Error seeding payment mode: " . $paymentModeSeed->error . "\n";
            }
        }
        $paymentModeSeed->close();
    }
}

$seedSimTypesSql = "INSERT INTO sim_types (sim_type)
    SELECT seed.sim_type
    FROM (
        SELECT 'Voice' AS sim_type
        UNION ALL SELECT 'Non Voice'
        UNION ALL SELECT 'Camera SIM'
    ) AS seed
    WHERE NOT EXISTS (
        SELECT 1 FROM sim_types existing
        WHERE LOWER(TRIM(existing.sim_type)) = LOWER(TRIM(seed.sim_type))
    )";
if (!$conn->query($seedSimTypesSql)) {
    echo "Error seeding SIM types: " . $conn->error . "\n";
}

$columnChecks = [
    ['users', 'employee_name', "ALTER TABLE users ADD COLUMN employee_name VARCHAR(150) DEFAULT NULL AFTER username"],
    ['users', 'mobile_no', "ALTER TABLE users ADD COLUMN mobile_no VARCHAR(20) DEFAULT NULL AFTER employee_name"],
    ['users', 'role_id', "ALTER TABLE users ADD COLUMN role_id INT DEFAULT NULL AFTER role"],
    ['users', 'status', "ALTER TABLE users ADD COLUMN status ENUM('active','inactive') DEFAULT 'active' AFTER role_id"],
    ['users', 'active_session_id', "ALTER TABLE users ADD COLUMN active_session_id CHAR(64) DEFAULT NULL AFTER status"],
    ['users', 'active_session_created_at', "ALTER TABLE users ADD COLUMN active_session_created_at DATETIME DEFAULT NULL AFTER active_session_id"],
    ['users', 'active_session_expires_at', "ALTER TABLE users ADD COLUMN active_session_expires_at BIGINT UNSIGNED DEFAULT NULL AFTER active_session_created_at"],
    ['attendance_days', 'role_name_snapshot', "ALTER TABLE attendance_days ADD COLUMN role_name_snapshot VARCHAR(100) NOT NULL DEFAULT '' AFTER username_snapshot"],
    ['users', 'updated_at', "ALTER TABLE users ADD COLUMN updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at"],
    ['users', 'credential_ciphertext', "ALTER TABLE users ADD COLUMN credential_ciphertext TEXT DEFAULT NULL AFTER password"],
    ['users', 'credential_nonce', "ALTER TABLE users ADD COLUMN credential_nonce VARCHAR(24) DEFAULT NULL AFTER credential_ciphertext"],
    ['users', 'credential_tag', "ALTER TABLE users ADD COLUMN credential_tag VARCHAR(24) DEFAULT NULL AFTER credential_nonce"],
    ['stock_alert_settings', 'owner_type', "ALTER TABLE stock_alert_settings ADD COLUMN owner_type ENUM('dealer', 'technician') NOT NULL AFTER id"],
    ['stock_alert_settings', 'owner_id', "ALTER TABLE stock_alert_settings ADD COLUMN owner_id INT NOT NULL AFTER owner_type"],
    ['stock_alert_settings', 'asset_type', "ALTER TABLE stock_alert_settings ADD COLUMN asset_type ENUM('device', 'sim', 'both') NOT NULL DEFAULT 'device' AFTER owner_id"],
    ['stock_alert_settings', 'device_model_id', "ALTER TABLE stock_alert_settings ADD COLUMN device_model_id INT DEFAULT NULL AFTER asset_type"],
    ['stock_alert_settings', 'sim_type_id', "ALTER TABLE stock_alert_settings ADD COLUMN sim_type_id INT DEFAULT NULL AFTER device_model_id"],
    ['stock_alert_settings', 'min_count', "ALTER TABLE stock_alert_settings ADD COLUMN min_count INT NOT NULL DEFAULT 0 AFTER sim_type_id"],
    ['stock_alert_settings', 'minimum_device_count', "ALTER TABLE stock_alert_settings ADD COLUMN minimum_device_count INT NOT NULL DEFAULT 0 AFTER min_count"],
    ['stock_alert_settings', 'minimum_sim_count', "ALTER TABLE stock_alert_settings ADD COLUMN minimum_sim_count INT NOT NULL DEFAULT 0 AFTER minimum_device_count"],
    ['sims', 'sim_type', "ALTER TABLE sims ADD COLUMN sim_type VARCHAR(20) DEFAULT NULL AFTER sim_no"],
    ['sims', 'sim_validity_id', "ALTER TABLE sims ADD COLUMN sim_validity_id INT DEFAULT NULL AFTER sim_type"],
    ['sim_validities', 'status', "ALTER TABLE sim_validities ADD COLUMN status ENUM('active', 'inactive') DEFAULT 'active' AFTER months"],
    ['crm_lead_closure_forms', 'validity_months', "ALTER TABLE crm_lead_closure_forms ADD COLUMN validity_months INT DEFAULT NULL AFTER device_type"],
    ['crm_lead_closure_forms', 'installation_assignment_notes', "ALTER TABLE crm_lead_closure_forms ADD COLUMN installation_assignment_notes TEXT DEFAULT NULL AFTER rejection_reason"],
    ['devices', 'notes', "ALTER TABLE devices ADD COLUMN notes TEXT NULL AFTER imei_no"],
    ['devices', 'device_condition', "ALTER TABLE devices ADD COLUMN device_condition ENUM('New Device', 'Old Device') NOT NULL DEFAULT 'New Device' AFTER device_model_id"],
    ['devices', 'deleted_at', "ALTER TABLE devices ADD COLUMN deleted_at DATETIME DEFAULT NULL AFTER status"],
    ['sims', 'notes', "ALTER TABLE sims ADD COLUMN notes TEXT NULL AFTER sim_validity_id"],
    ['sims', 'deleted_at', "ALTER TABLE sims ADD COLUMN deleted_at DATETIME DEFAULT NULL AFTER status"],
    ['dealers', 'notes', "ALTER TABLE dealers ADD COLUMN notes TEXT NULL AFTER installation_status"],
    ['dealers', 'software', "ALTER TABLE dealers ADD COLUMN software VARCHAR(50) DEFAULT NULL AFTER installation_status"],
    ['dealers', 'delivery_address_line1', "ALTER TABLE dealers ADD COLUMN delivery_address_line1 VARCHAR(255) DEFAULT NULL AFTER location"],
    ['dealers', 'delivery_address_line2', "ALTER TABLE dealers ADD COLUMN delivery_address_line2 VARCHAR(255) DEFAULT NULL AFTER delivery_address_line1"],
    ['dealers', 'delivery_city', "ALTER TABLE dealers ADD COLUMN delivery_city VARCHAR(100) DEFAULT NULL AFTER delivery_address_line2"],
    ['dealers', 'delivery_district', "ALTER TABLE dealers ADD COLUMN delivery_district VARCHAR(100) DEFAULT NULL AFTER delivery_city"],
    ['dealers', 'delivery_state', "ALTER TABLE dealers ADD COLUMN delivery_state VARCHAR(100) DEFAULT NULL AFTER delivery_district"],
    ['dealers', 'delivery_pincode', "ALTER TABLE dealers ADD COLUMN delivery_pincode VARCHAR(10) DEFAULT NULL AFTER delivery_state"],
    ['dealers', 'alternate_mobile_no', "ALTER TABLE dealers ADD COLUMN alternate_mobile_no VARCHAR(10) DEFAULT NULL AFTER mobile_no"],
    ['dealers', 'status', "ALTER TABLE dealers ADD COLUMN status ENUM('active','inactive') NOT NULL DEFAULT 'active' AFTER installation_status"],
    ['stock_allocations', 'amount_paid', "ALTER TABLE stock_allocations ADD COLUMN amount_paid DECIMAL(10,2) DEFAULT 0.00 AFTER total_amount"],
    ['stock_allocations', 'payment_date', "ALTER TABLE stock_allocations ADD COLUMN payment_date DATE DEFAULT NULL AFTER payment_status"],
    ['stock_allocations', 'transaction_id', "ALTER TABLE stock_allocations ADD COLUMN transaction_id CHAR(6) DEFAULT NULL AFTER payment_mode"],
    ['stock_allocations', 'software', "ALTER TABLE stock_allocations ADD COLUMN software VARCHAR(50) DEFAULT NULL AFTER pending_amount"],
    ['stock_allocations', 'sim_given_date', "ALTER TABLE stock_allocations ADD COLUMN sim_given_date DATE DEFAULT NULL AFTER allocation_date"],
    ['stock_allocations', 'sim_activation_date', "ALTER TABLE stock_allocations ADD COLUMN sim_activation_date DATE DEFAULT NULL AFTER sim_given_date"],
    ['stock_allocations', 'sim_validity_id', "ALTER TABLE stock_allocations ADD COLUMN sim_validity_id INT DEFAULT NULL AFTER sim_activation_date"],
    ['stock_allocations', 'sim_expiry_date', "ALTER TABLE stock_allocations ADD COLUMN sim_expiry_date DATE DEFAULT NULL AFTER sim_validity_id"],
    ['stock_allocations', 'sim_deactivation_date', "ALTER TABLE stock_allocations ADD COLUMN sim_deactivation_date DATE DEFAULT NULL AFTER sim_expiry_date"],
    ['stock_allocations', 'sim_reactivation_date', "ALTER TABLE stock_allocations ADD COLUMN sim_reactivation_date DATE DEFAULT NULL AFTER sim_deactivation_date"],
    ['stock_allocations', 'sim_status', "ALTER TABLE stock_allocations ADD COLUMN sim_status ENUM('Available', 'Active', 'Renewed', 'Deactive', 'Expired', 'Safe Custody') DEFAULT 'Available' AFTER sim_reactivation_date"],
    ['renewal_history', 'allocation_id', "ALTER TABLE renewal_history ADD COLUMN allocation_id INT DEFAULT NULL AFTER renewal_id"],
    ['renewal_history', 'payment_date', "ALTER TABLE renewal_history ADD COLUMN payment_date DATE DEFAULT NULL AFTER payment_mode"],
    ['technicians', 'notes', "ALTER TABLE technicians ADD COLUMN notes TEXT NULL AFTER enrolled_date"],
    ['technicians', 'delivery_address_line1', "ALTER TABLE technicians ADD COLUMN delivery_address_line1 VARCHAR(255) DEFAULT NULL AFTER location"],
    ['technicians', 'delivery_address_line2', "ALTER TABLE technicians ADD COLUMN delivery_address_line2 VARCHAR(255) DEFAULT NULL AFTER delivery_address_line1"],
    ['technicians', 'delivery_city', "ALTER TABLE technicians ADD COLUMN delivery_city VARCHAR(100) DEFAULT NULL AFTER delivery_address_line2"],
    ['technicians', 'delivery_district', "ALTER TABLE technicians ADD COLUMN delivery_district VARCHAR(100) DEFAULT NULL AFTER delivery_city"],
    ['technicians', 'delivery_state', "ALTER TABLE technicians ADD COLUMN delivery_state VARCHAR(100) DEFAULT NULL AFTER delivery_district"],
    ['technicians', 'delivery_pincode', "ALTER TABLE technicians ADD COLUMN delivery_pincode VARCHAR(10) DEFAULT NULL AFTER delivery_state"],
    ['technicians', 'alternate_mobile_no', "ALTER TABLE technicians ADD COLUMN alternate_mobile_no VARCHAR(10) DEFAULT NULL AFTER mobile_no"],
    ['technicians', 'status', "ALTER TABLE technicians ADD COLUMN status ENUM('active','inactive') NOT NULL DEFAULT 'active' AFTER enrolled_date"],
    ['stock_allocations', 'notes', "ALTER TABLE stock_allocations ADD COLUMN notes TEXT NULL AFTER payment_mode"],
    ['stock_transactions', 'notes', "ALTER TABLE stock_transactions ADD COLUMN notes TEXT NULL AFTER transaction_date"],
    ['stock_alert_settings', 'notes', "ALTER TABLE stock_alert_settings ADD COLUMN notes TEXT NULL AFTER minimum_sim_count"],
    ['customer_installations', 'vehicle_id', "ALTER TABLE customer_installations ADD COLUMN vehicle_id INT DEFAULT NULL AFTER customer_id"],
    ['customer_installations', 'lead_closure_by_user_id', "ALTER TABLE customer_installations ADD COLUMN lead_closure_by_user_id INT DEFAULT NULL AFTER lead_closure_id"],
    ['customer_installations', 'lead_closure_by_type', "ALTER TABLE customer_installations ADD COLUMN lead_closure_by_type ENUM('ET Office', 'Technician') NOT NULL DEFAULT 'ET Office' AFTER lead_closure_by_user_id"],
    ['customer_installations', 'lead_closure_by_technician_id', "ALTER TABLE customer_installations ADD COLUMN lead_closure_by_technician_id INT DEFAULT NULL AFTER lead_closure_by_type"],
    ['customer_payments', 'vehicle_id', "ALTER TABLE customer_payments ADD COLUMN vehicle_id INT DEFAULT NULL AFTER customer_id"],
    ['courier_requests', 'delivery_recipient_name', "ALTER TABLE courier_requests ADD COLUMN delivery_recipient_name VARCHAR(150) DEFAULT NULL"],
    ['courier_requests', 'delivery_mobile_no', "ALTER TABLE courier_requests ADD COLUMN delivery_mobile_no VARCHAR(20) DEFAULT NULL"],
    ['courier_requests', 'delivery_address_line1', "ALTER TABLE courier_requests ADD COLUMN delivery_address_line1 VARCHAR(255) DEFAULT NULL"],
    ['courier_requests', 'delivery_address_line2', "ALTER TABLE courier_requests ADD COLUMN delivery_address_line2 VARCHAR(255) DEFAULT NULL"],
    ['courier_requests', 'delivery_city', "ALTER TABLE courier_requests ADD COLUMN delivery_city VARCHAR(100) DEFAULT NULL"],
    ['courier_requests', 'delivery_district', "ALTER TABLE courier_requests ADD COLUMN delivery_district VARCHAR(100) DEFAULT NULL"],
    ['courier_requests', 'delivery_state', "ALTER TABLE courier_requests ADD COLUMN delivery_state VARCHAR(100) DEFAULT NULL"],
    ['courier_requests', 'delivery_pincode', "ALTER TABLE courier_requests ADD COLUMN delivery_pincode VARCHAR(10) DEFAULT NULL"],
    ['courier_requests', 'delivery_notes', "ALTER TABLE courier_requests ADD COLUMN delivery_notes TEXT DEFAULT NULL"],
    ['courier_requests', 'payment_amount', "ALTER TABLE courier_requests ADD COLUMN payment_amount DECIMAL(12,2) DEFAULT NULL"],
    ['courier_requests', 'payment_status', "ALTER TABLE courier_requests ADD COLUMN payment_status ENUM('Pending', 'Paid') NOT NULL DEFAULT 'Pending'"],
    ['courier_requests', 'payment_method', "ALTER TABLE courier_requests ADD COLUMN payment_method VARCHAR(50) DEFAULT NULL"],
    ['courier_requests', 'payment_transaction_id', "ALTER TABLE courier_requests ADD COLUMN payment_transaction_id VARCHAR(100) DEFAULT NULL"],
    ['courier_requests', 'payment_date', "ALTER TABLE courier_requests ADD COLUMN payment_date DATE DEFAULT NULL"],
    ['courier_requests', 'payment_notes', "ALTER TABLE courier_requests ADD COLUMN payment_notes TEXT DEFAULT NULL"],
    ['customer_renewals', 'safe_custody_date', "ALTER TABLE customer_renewals ADD COLUMN safe_custody_date DATE DEFAULT NULL AFTER last_renewed_date"],
    ['customer_renewals', 'followup_assignment_after_id', "ALTER TABLE customer_renewals ADD COLUMN followup_assignment_after_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER assigned_at"],
    ['renewal_followup_statuses', 'status_type', "ALTER TABLE renewal_followup_statuses ADD COLUMN status_type ENUM('Open', 'Active', 'Resolved', 'Lost') NOT NULL DEFAULT 'Open' AFTER status_name"],
    ['renewal_followup_statuses', 'color', "ALTER TABLE renewal_followup_statuses ADD COLUMN color VARCHAR(20) NOT NULL DEFAULT '#6c757d' AFTER status_type"],
    ['customer_vehicle_details', 'vehicle_username', "ALTER TABLE customer_vehicle_details ADD COLUMN vehicle_username VARCHAR(100) DEFAULT NULL AFTER vehicle_no"],
    ['customer_vehicle_details', 'is_relay', "ALTER TABLE customer_vehicle_details ADD COLUMN is_relay TINYINT(1) NOT NULL DEFAULT 0 AFTER vehicle_no"],
    ['customer_vehicle_details', 'is_mines', "ALTER TABLE customer_vehicle_details ADD COLUMN is_mines TINYINT(1) NOT NULL DEFAULT 0 AFTER is_relay"],
    ['customer_vehicle_details', 'is_ipl', "ALTER TABLE customer_vehicle_details ADD COLUMN is_ipl TINYINT(1) NOT NULL DEFAULT 0 AFTER is_mines"],
    ['customer_vehicle_details', 'vehicle_platform_id', "ALTER TABLE customer_vehicle_details ADD COLUMN vehicle_platform_id INT DEFAULT NULL AFTER vehicle_username"],
    ['renewal_settings', 'dealer_expired_to_safe_days', "ALTER TABLE renewal_settings ADD COLUMN dealer_expired_to_safe_days INT NOT NULL DEFAULT 10"],
    ['renewal_settings', 'dealer_safe_to_deactive_days', "ALTER TABLE renewal_settings ADD COLUMN dealer_safe_to_deactive_days INT NOT NULL DEFAULT 10"],
    ['dealer_allocation_payment_requests', 'payload_hash', "ALTER TABLE dealer_allocation_payment_requests ADD COLUMN payload_hash CHAR(64) NOT NULL DEFAULT '' AFTER request_key"],
    ['dealer_allocation_payment_requests', 'transaction_id', "ALTER TABLE dealer_allocation_payment_requests ADD COLUMN transaction_id CHAR(6) DEFAULT NULL AFTER payload_hash"],
    ['renewal_history', 'bulk_payment_request_key', "ALTER TABLE renewal_history ADD COLUMN bulk_payment_request_key VARCHAR(64) DEFAULT NULL AFTER changed_by"],
    ['renewal_history', 'source_history_id', "ALTER TABLE renewal_history ADD COLUMN source_history_id INT DEFAULT NULL AFTER bulk_payment_request_key"],
    ['renewal_history', 'source_balance_updated', "ALTER TABLE renewal_history ADD COLUMN source_balance_updated TINYINT(1) NOT NULL DEFAULT 1 AFTER source_history_id"],
    ['renewal_history', 'previous_state_json', "ALTER TABLE renewal_history ADD COLUMN previous_state_json LONGTEXT DEFAULT NULL AFTER notes"],
    ['renewal_history', 'result_state_json', "ALTER TABLE renewal_history ADD COLUMN result_state_json LONGTEXT DEFAULT NULL AFTER previous_state_json"],
    ['renewal_history', 'undone_at', "ALTER TABLE renewal_history ADD COLUMN undone_at DATETIME DEFAULT NULL AFTER result_state_json"],
    ['renewal_history', 'undone_by', "ALTER TABLE renewal_history ADD COLUMN undone_by INT DEFAULT NULL AFTER undone_at"],
    ['renewal_history', 'undo_reason', "ALTER TABLE renewal_history ADD COLUMN undo_reason VARCHAR(500) DEFAULT NULL AFTER undone_by"],
];

foreach ($columnChecks as [$table, $column, $alterSql]) {
    $check = $conn->query("SHOW COLUMNS FROM `$table` LIKE '$column'");
    if ($check && $check->num_rows === 0) {
        if ($conn->query($alterSql) === TRUE) {
            echo "Column '$column' added to $table\n";
        } else {
            echo "Error adding column: " . $conn->error . "\n";
        }
    }
}

$vehiclePlatformFk = $conn->query(
    "SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'customer_vehicle_details'
       AND CONSTRAINT_NAME = 'fk_customer_vehicle_platform'
     LIMIT 1"
);
if ($vehiclePlatformFk && $vehiclePlatformFk->num_rows === 0) {
    $conn->query(
        "ALTER TABLE customer_vehicle_details
         ADD CONSTRAINT fk_customer_vehicle_platform
         FOREIGN KEY (vehicle_platform_id) REFERENCES platforms(id)
         ON UPDATE CASCADE ON DELETE SET NULL"
    );
}

$installationTypeColumn = $conn->query("SHOW COLUMNS FROM customer_installations LIKE 'installation_person_type'");
if ($installationTypeColumn && ($column = $installationTypeColumn->fetch_assoc()) && stripos($column['Type'], 'enum(') === 0) {
    if ($conn->query("ALTER TABLE customer_installations MODIFY COLUMN installation_person_type VARCHAR(50) NOT NULL") === TRUE) {
        echo "Column 'installation_person_type' on customer_installations now supports Direct installation\n";
    } else {
        echo "Error updating installation_person_type: " . $conn->error . "\n";
    }
}

try {
    ensureRenewalHistoryPaymentActionType($conn);
} catch (Throwable $error) {
    $conn->close();
    die("Renewal payment history migration failed: " . $error->getMessage() . "\n");
}

$installationPersonIdColumn = $conn->query("SHOW COLUMNS FROM customer_installations LIKE 'installation_person_id'");
if ($installationPersonIdColumn && ($column = $installationPersonIdColumn->fetch_assoc()) && $column['Null'] !== 'YES') {
    if ($conn->query("ALTER TABLE customer_installations MODIFY COLUMN installation_person_id INT DEFAULT NULL") === TRUE) {
        echo "Column 'installation_person_id' on customer_installations is now nullable\n";
    } else {
        echo "Error making installation_person_id nullable: " . $conn->error . "\n";
    }
}

$installationLeadClosureColumn = $conn->query("SHOW COLUMNS FROM customer_installations LIKE 'lead_closure_id'");
if ($installationLeadClosureColumn && ($column = $installationLeadClosureColumn->fetch_assoc()) && $column['Null'] !== 'YES') {
    if ($conn->query("ALTER TABLE customer_installations MODIFY COLUMN lead_closure_id INT UNSIGNED DEFAULT NULL") === TRUE) {
        echo "Column 'lead_closure_id' on customer_installations is now nullable\n";
    } else {
        echo "Error making lead_closure_id nullable: " . $conn->error . "\n";
    }
}

$conn->query("ALTER TABLE stock_allocations MODIFY COLUMN sim_status ENUM('Available', 'Active', 'Renewed', 'Deactive', 'Expired', 'Safe Custody') DEFAULT 'Available'");
$conn->query("ALTER TABLE customer_renewals MODIFY COLUMN sim_status ENUM('Active','Renewed','Deactive','Expired','Safe Custody') NOT NULL DEFAULT 'Active'");
$paymentModeColumnUpdated = $conn->query("ALTER TABLE stock_allocations MODIFY COLUMN payment_mode VARCHAR(100) DEFAULT NULL");
if (!$paymentModeColumnUpdated) {
    echo "Error updating stock allocation payment modes: " . $conn->error . "\n";
} else {
    $paymentModeValues = "'ET Gpay', 'ET Phonepe', 'ET Paytm', 'ET Account', '8002 Gpay', '8002 Phonepe', '8002 Paytm', 'Wati Gpay', 'Wati Phonepe', 'Wati Paytm', 'PG Gateway', 'Cash'";
    $paymentModeRepair = $conn->query(
        "UPDATE stock_allocations sa
         SET sa.payment_mode = (
             SELECT h.new_value
             FROM history h
             WHERE h.customer_id = sa.id
               AND h.module = 'Stock Allocation Payment'
               AND h.field_changed = 'payment_mode'
               AND h.new_value IN ($paymentModeValues)
             ORDER BY h.id DESC
             LIMIT 1
         )
         WHERE COALESCE(sa.payment_mode, '') = ''
           AND EXISTS (
               SELECT 1
               FROM history h
               WHERE h.customer_id = sa.id
                 AND h.module = 'Stock Allocation Payment'
                 AND h.field_changed = 'payment_mode'
                 AND h.new_value IN ($paymentModeValues)
           )"
    );
    if (!$paymentModeRepair) {
        echo "Error restoring saved stock allocation payment modes: " . $conn->error . "\n";
    }
}
$conn->query("UPDATE stock_allocations sa JOIN sims s ON s.id = sa.sim_id SET sa.sim_given_date = COALESCE(sa.sim_given_date, sa.allocation_date), sa.sim_validity_id = COALESCE(sa.sim_validity_id, s.sim_validity_id), sa.sim_status = COALESCE(sa.sim_status, 'Available') WHERE sa.sim_id IS NOT NULL");
$legacySimPayments = $conn->query(
    "INSERT INTO dealer_sim_allocation_payments
        (allocation_id, idempotency_key, total_amount_due, amount_paid, amount_pending, payment_mode, transaction_id, payment_date, payment_status, is_legacy_snapshot)
     SELECT sa.id, CONCAT('legacy-', sa.id), sa.total_amount, sa.amount_paid,
            GREATEST(0, sa.total_amount - sa.amount_paid), sa.payment_mode, sa.transaction_id,
            sa.payment_date,
            CASE WHEN sa.total_amount <= 0 THEN 'Not Paid'
                 WHEN sa.amount_paid >= sa.total_amount THEN 'Paid'
                 WHEN sa.amount_paid > 0 THEN 'Partially Paid'
                 ELSE 'Not Paid' END,
            1
     FROM stock_allocations sa
     WHERE sa.owner_type = 'dealer' AND sa.sim_id IS NOT NULL AND sa.amount_paid > 0
       AND NOT EXISTS (
           SELECT 1 FROM dealer_sim_allocation_payments p WHERE p.allocation_id = sa.id
       )"
);
if (!$legacySimPayments) {
    $error = $conn->error;
    $conn->close();
    die("Error preserving existing SIM payment summaries: " . $error . "\n");
}

$installationCustomerSupportIndex = $conn->query("SHOW INDEX FROM customer_installations WHERE Key_name = 'idx_customer_installation_customer'");
if (!$installationCustomerSupportIndex || $installationCustomerSupportIndex->num_rows === 0) {
    $conn->query("ALTER TABLE customer_installations ADD INDEX idx_customer_installation_customer (customer_id)");
}
foreach (['uq_customer_installation_customer', 'uq_customer_installation'] as $indexName) {
    $installationCustomerIndex = $conn->query("SHOW INDEX FROM customer_installations WHERE Key_name = '{$indexName}'");
    if ($installationCustomerIndex && $installationCustomerIndex->num_rows > 0) {
        $conn->query("ALTER TABLE customer_installations DROP INDEX {$indexName}");
    }
}
$installationVehicleIndex = $conn->query("SHOW INDEX FROM customer_installations WHERE Key_name = 'uq_customer_installation_vehicle'");
if (!$installationVehicleIndex || $installationVehicleIndex->num_rows === 0) {
    $conn->query("ALTER TABLE customer_installations ADD UNIQUE KEY uq_customer_installation_vehicle (vehicle_id)");
}
$paymentCustomerSupportIndex = $conn->query("SHOW INDEX FROM customer_payments WHERE Key_name = 'idx_customer_payment_customer'");
if (!$paymentCustomerSupportIndex || $paymentCustomerSupportIndex->num_rows === 0) {
    $conn->query("ALTER TABLE customer_payments ADD INDEX idx_customer_payment_customer (customer_id)");
}
foreach (['uq_customer_payment_customer', 'uq_customer_payment'] as $indexName) {
    $paymentCustomerIndex = $conn->query("SHOW INDEX FROM customer_payments WHERE Key_name = '{$indexName}'");
    if ($paymentCustomerIndex && $paymentCustomerIndex->num_rows > 0) {
        $conn->query("ALTER TABLE customer_payments DROP INDEX {$indexName}");
    }
}
$paymentVehicleIndex = $conn->query("SHOW INDEX FROM customer_payments WHERE Key_name = 'uq_customer_payment_vehicle'");
if (!$paymentVehicleIndex || $paymentVehicleIndex->num_rows === 0) {
    $conn->query("ALTER TABLE customer_payments ADD UNIQUE KEY uq_customer_payment_vehicle (vehicle_id)");
}

$customerMobileIndex = $conn->query("SHOW INDEX FROM customers WHERE Key_name = 'uq_customer_primary_mobile'");
if ($customerMobileIndex && $customerMobileIndex->num_rows > 0) {
    $conn->query("ALTER TABLE customers DROP INDEX uq_customer_primary_mobile");
}

$conn->query("ALTER TABLE stock_alert_settings MODIFY COLUMN asset_type ENUM('device', 'sim', 'both') NOT NULL DEFAULT 'device'");
$conn->query("UPDATE stock_alert_settings SET minimum_device_count = CASE WHEN asset_type = 'device' AND minimum_device_count = 0 THEN min_count ELSE minimum_device_count END, minimum_sim_count = CASE WHEN asset_type = 'sim' AND minimum_sim_count = 0 THEN min_count ELSE minimum_sim_count END");
$stockAlertIndex = $conn->query("SHOW INDEX FROM stock_alert_settings WHERE Key_name = 'unique_stock_alert_owner'");
if ($stockAlertIndex && $stockAlertIndex->num_rows > 0) {
    $conn->query("ALTER TABLE stock_alert_settings DROP INDEX unique_stock_alert_owner");
}
$stockAlertConfigIndex = $conn->query("SHOW INDEX FROM stock_alert_settings WHERE Key_name = 'unique_alert_config'");
if (!$stockAlertConfigIndex || $stockAlertConfigIndex->num_rows === 0) {
    $conn->query("CREATE UNIQUE INDEX unique_alert_config ON stock_alert_settings(owner_type, owner_id, asset_type, device_model_id, sim_type_id)");
}

$uniqueMobileMigrations = [
    ['dealers', 'dealer_mobile_unique'],
    ['technicians', 'technician_mobile_unique']
];

$userUsernameIndex = $conn->query("SHOW INDEX FROM users WHERE Key_name = 'username'");
if (!$userUsernameIndex || $userUsernameIndex->num_rows === 0) {
    $duplicates = $conn->query("SELECT LOWER(username) AS normalized_username, COUNT(*) AS duplicate_count FROM users GROUP BY LOWER(username) HAVING duplicate_count > 1");
    if ($duplicates && $duplicates->num_rows > 0) {
        while ($row = $duplicates->fetch_assoc()) echo "Skipped users.username unique index: existing duplicate username: " . ($row['normalized_username'] ?? '') . "\n";
    } else {
        $conn->query("ALTER TABLE users ADD UNIQUE KEY username_unique (username)");
        echo "Added unique index username_unique\n";
    }
}

$uniqueNameMigrations = [
    ['dealers', 'dealer_name', 'dealer_name_unique'],
    ['technicians', 'technician_name', 'technician_name_unique']
];

$duplicateAudits = [
    ['devices', 'imei_no', 'IMEI'],
    ['sims', 'sim_no', 'SIM number']
];
foreach ($duplicateAudits as [$table, $column, $label]) {
    $rows = $conn->query("SELECT `$column`, COUNT(*) AS duplicate_count FROM `$table` GROUP BY LOWER(TRIM(`$column`)) HAVING duplicate_count > 1");
    if ($rows && $rows->num_rows > 0) {
        while ($row = $rows->fetch_assoc()) {
            echo "Existing duplicate $label: " . ($row[$column] ?? '') . " (" . $row['duplicate_count'] . " records)\n";
        }
    }
}

foreach ($uniqueMobileMigrations as [$table, $indexName]) {
    $indexExists = $conn->query("SHOW INDEX FROM `$table` WHERE Key_name = '$indexName'");
    if ($indexExists && $indexExists->num_rows > 0) continue;

    $rows = $conn->query("SELECT id, mobile_no FROM `$table`");
    $seen = [];
    $duplicates = [];
    if ($rows) {
        while ($row = $rows->fetch_assoc()) {
            $normalized = preg_replace('/\D+/', '', trim((string) $row['mobile_no']));
            if ($normalized !== '' && isset($seen[$normalized])) $duplicates[] = $normalized;
            if ($normalized !== '') $seen[$normalized] = true;
        }
    }

    if ($duplicates) {
        echo "Skipped $indexName: existing normalized duplicate mobile numbers: " . implode(', ', array_unique($duplicates)) . "\n";
    } else {
        $conn->query("ALTER TABLE `$table` ADD UNIQUE KEY `$indexName` (mobile_no)");
        echo "Added unique index $indexName\n";
    }
}

foreach ($uniqueNameMigrations as [$table, $column, $indexName]) {
    $indexExists = $conn->query("SHOW INDEX FROM `$table` WHERE Key_name = '$indexName'");
    if ($indexExists && $indexExists->num_rows > 0) continue;
    $duplicates = $conn->query("SELECT LOWER(TRIM(`$column`)) AS normalized_name, COUNT(*) AS duplicate_count FROM `$table` GROUP BY LOWER(TRIM(`$column`)) HAVING duplicate_count > 1");
    if ($duplicates && $duplicates->num_rows > 0) {
        while ($row = $duplicates->fetch_assoc()) echo "Skipped $indexName: existing duplicate name: " . ($row['normalized_name'] ?? '') . "\n";
    } else {
        $conn->query("ALTER TABLE `$table` ADD UNIQUE KEY `$indexName` (`$column`)");
        echo "Added unique index $indexName\n";
    }
}

$simValidityForeignKey = $conn->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sims' AND COLUMN_NAME = 'sim_validity_id' AND REFERENCED_TABLE_NAME = 'sim_validities' LIMIT 1");
if (!$simValidityForeignKey || $simValidityForeignKey->num_rows === 0) {
    $conn->query("ALTER TABLE sims ADD CONSTRAINT sims_sim_validity_fk FOREIGN KEY (sim_validity_id) REFERENCES sim_validities(id) ON DELETE RESTRICT");
}
$defaultValidity = $conn->query("SELECT id FROM sim_validities WHERE months = 12 LIMIT 1");
if ($defaultValidity && ($defaultRow = $defaultValidity->fetch_assoc())) {
    $defaultValidityId = (int) $defaultRow['id'];
    $conn->query("UPDATE sims SET sim_type = 'Voice', sim_validity_id = $defaultValidityId WHERE sim_type IS NULL OR sim_validity_id IS NULL");
}
$conn->query("INSERT IGNORE INTO sim_validities (months, status) VALUES (3, 'active'), (5, 'active'), (6, 'active'), (12, 'active'), (24, 'active'), (36, 'active')");
$defaultValidity = $conn->query("SELECT id FROM sim_validities WHERE months = 12 LIMIT 1");
if ($defaultValidity && ($defaultRow = $defaultValidity->fetch_assoc())) {
    $conn->query("UPDATE sims SET sim_type = 'Voice', sim_validity_id = " . (int) $defaultRow['id'] . " WHERE sim_type IS NULL OR sim_validity_id IS NULL");
}

$legacyTable = $conn->query("SHOW TABLES LIKE 'device_models'");
if ($legacyTable && $legacyTable->num_rows > 0) {
    $conn->query("INSERT IGNORE INTO device_types (device_type, created_at, updated_at) SELECT model_name, created_at, updated_at FROM device_models");
    $foreignKeyResult = $conn->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devices' AND COLUMN_NAME = 'device_model_id' AND REFERENCED_TABLE_NAME = 'device_models' LIMIT 1");
    if ($foreignKeyResult && ($foreignKey = $foreignKeyResult->fetch_assoc())) {
        $constraintName = $conn->real_escape_string($foreignKey['CONSTRAINT_NAME']);
        $conn->query("ALTER TABLE devices DROP FOREIGN KEY `$constraintName`");
    }
    $conn->query("UPDATE devices d INNER JOIN device_models old_models ON old_models.id = d.device_model_id INNER JOIN device_types types ON LOWER(types.device_type) = LOWER(old_models.model_name) SET d.device_model_id = types.id");
    $conn->query("ALTER TABLE devices ADD CONSTRAINT devices_device_type_fk FOREIGN KEY (device_model_id) REFERENCES device_types(id) ON DELETE RESTRICT");
    $conn->query("DROP TABLE device_models");
}

$permissionDefinitions = [
    ['dashboard.view', 'Dashboard View', 'dashboard', 'VIEW'],
    ['devices.view', 'Device Maintenance View', 'devices', 'VIEW'],
    ['devices.add', 'Device Maintenance Add', 'devices', 'ADD'],
    ['devices.edit', 'Device Maintenance Edit', 'devices', 'EDIT'],
    ['devices.delete', 'Device Maintenance Delete', 'devices', 'DELETE'],
    ['devices.delete_advanced', 'Device Maintenance Advanced Delete', 'devices', 'DELETE_ADVANCED'],
    ['devices.export', 'Device Maintenance Export', 'devices', 'EXPORT'],
    ['sims.view', 'SIM Maintenance View', 'sims', 'VIEW'],
    ['sims.add', 'SIM Maintenance Add', 'sims', 'ADD'],
    ['sims.edit', 'SIM Maintenance Edit', 'sims', 'EDIT'],
    ['sims.delete', 'SIM Maintenance Delete', 'sims', 'DELETE'],
    ['sims.delete_advanced', 'SIM Maintenance Advanced Delete', 'sims', 'DELETE_ADVANCED'],
    ['sims.export', 'SIM Maintenance Export', 'sims', 'EXPORT'],
    ['inward_reports.view', 'Inward Reports View', 'inward_reports', 'VIEW'],
    ['inward_reports.export', 'Inward Reports Export', 'inward_reports', 'EXPORT'],
    ['dealers.view', 'Dealer View', 'dealers', 'VIEW'],
    ['dealers.add', 'Dealer Add', 'dealers', 'ADD'],
    ['dealers.edit', 'Dealer Edit', 'dealers', 'EDIT'],
    ['dealers.delete', 'Dealer Delete', 'dealers', 'DELETE'],
    ['dealer_sim_activation.view', 'Dealer SIM Activation View', 'dealer_sim_activation', 'VIEW'],
    ['dealer_sim_activation.edit', 'Dealer SIM Activation Edit', 'dealer_sim_activation', 'EDIT'],
    ['dealer_sim_activation.edit_activated', 'Dealer SIM Activation Edit Activated SIM', 'dealer_sim_activation', 'EDIT_ACTIVATED'],
    ['dealer_sim_activation.undo', 'Dealer SIM Activation Undo Renewal', 'dealer_sim_activation', 'UNDO'],
    ['dealer_sim_activation.delete', 'Dealer SIM Activation Delete', 'dealer_sim_activation', 'DELETE'],
    ['dealer_sim_activation.import', 'Dealer SIM Activation Import', 'dealer_sim_activation', 'IMPORT'],
    ['dealer_sim_activation.activate', 'Dealer SIM Activation Activate', 'dealer_sim_activation', 'ACTIVATE'],
    ['dealers.import', 'Dealer Import', 'dealers', 'IMPORT'],
    ['dealers.export', 'Dealer Export', 'dealers', 'EXPORT'],
    ['technicians.view', 'Technician View', 'technicians', 'VIEW'],
    ['technicians.add', 'Technician Add', 'technicians', 'ADD'],
    ['technicians.edit', 'Technician Edit', 'technicians', 'EDIT'],
    ['technicians.delete', 'Technician Delete', 'technicians', 'DELETE'],
    ['technicians.import', 'Technician Import', 'technicians', 'IMPORT'],
    ['technicians.export', 'Technician Export', 'technicians', 'EXPORT'],
    ['outward_reports.view', 'Outward Reports View', 'outward_reports', 'VIEW'],
    ['outward_reports.export', 'Outward Reports Export', 'outward_reports', 'EXPORT'],
    ['stock.view', 'Stock Management View', 'stock', 'VIEW'],
    ['stock_management.edit', 'Stock Management Edit', 'stock_management', 'EDIT'],
    ['stock_management.delete', 'Stock Management Delete', 'stock_management', 'DELETE'],
    ['stock.update', 'Stock Management Update', 'stock', 'UPDATE'],
    ['stock.delete_dealer_allocation', 'Stock Delete Dealer Allocation', 'stock', 'DELETE_DEALER_ALLOCATION'],
    ['stock.edit_sim_given_date', 'Stock Edit SIM Given Date', 'stock', 'EDIT_SIM_GIVEN_DATE'],
    ['stock.export', 'Stock Management Export', 'stock', 'EXPORT'],
    ['stock_transfer.view', 'Stock Transfer View', 'stock_transfer', 'VIEW'],
    ['stock_transfer.add', 'Stock Transfer Add', 'stock_transfer', 'ADD'],
    ['stock_transfer.edit', 'Stock Transfer Edit', 'stock_transfer', 'EDIT'],
    ['stock_transfer.delete', 'Stock Transfer Delete', 'stock_transfer', 'DELETE'],
    ['customers.view', 'Customer Details View', 'customers', 'VIEW'],
    ['transaction_ids.lookup', 'Transaction ID Lookup', 'transaction_ids', 'LOOKUP'],
    ['customer_payment_verification.review', 'Customer Payment Verification Review', 'customer_payment_verification', 'REVIEW'],
    ['customer_payment_verification.approve', 'Customer Payment Verification Approve', 'customer_payment_verification', 'APPROVE'],
    ['customer_payment_verification.reject', 'Customer Payment Verification Reject', 'customer_payment_verification', 'REJECT'],
    ['customer_payment_verification.delete', 'Customer Payment Verification Delete', 'customer_payment_verification', 'DELETE'],
    ['customer_verification.delete_draft', 'Customer Verification Delete Draft', 'customer_verification', 'DELETE_DRAFT'],
    ['renewal_verification.approve', 'Renewal Verification Approve', 'renewal_verification', 'APPROVE'],
    ['renewal_verification.reject', 'Renewal Verification Reject', 'renewal_verification', 'REJECT'],
    ['renewal_verification.review', 'Renewal Verification Review', 'renewal_verification', 'REVIEW'],
    ['cash_collections.settle', 'Cash Collections Settle', 'cash_collections', 'SETTLE'],
    ['pending_payments.view', 'Pending Payments View', 'pending_payments', 'VIEW'],
    ['pending_payments.export', 'Pending Payments Export', 'pending_payments', 'EXPORT'],
    ['personnel_assets.view', 'Personnel Available Assets View', 'personnel_assets', 'VIEW'],
    ['customers.add', 'Customer Details Add', 'customers', 'ADD'],
    ['customers.edit', 'Customer Details Edit', 'customers', 'EDIT'],
    ['customers.delete', 'Customer Details Delete', 'customers', 'DELETE'],
    ['customers.export', 'Customer Details Export', 'customers', 'EXPORT'],
    ['customers.update', 'Customer Details Update', 'customers', 'UPDATE'],
    ['customer_reports.view', 'Customer Reports View', 'customer_reports', 'VIEW'],
    ['reports.export', 'Reports Export', 'reports', 'EXPORT'],
    ['customer_renewals.view', 'Customer Renewals View', 'customer_renewals', 'VIEW'],
    ['customer_renewals.edit', 'Customer Renewals Edit', 'customer_renewals', 'EDIT'],
    ['customer_renewals.assign', 'Customer Renewals Assign', 'customer_renewals', 'ASSIGN'],
    ['customer_renewals.transfer', 'Customer Renewals Transfer', 'customer_renewals', 'TRANSFER'],
    ['customer_renewals.undo_request', 'Customer Renewals Request Undo', 'customer_renewals', 'UNDO_REQUEST'],
    ['customer_renewals.followup', 'Customer Renewal Follow-up', 'customer_renewals', 'FOLLOWUP'],
    ['renewal_followups.view', 'Renewal Follow-ups View', 'renewal_followups', 'VIEW'],
    ['renewal_followups.add', 'Renewal Follow-ups Add', 'renewal_followups', 'ADD'],
    ['renewal_followup_statuses.view', 'Renewal Follow-up Statuses View', 'renewal_followup_statuses', 'VIEW'],
    ['renewal_followup_statuses.add', 'Renewal Follow-up Statuses Add', 'renewal_followup_statuses', 'ADD'],
    ['renewal_followup_statuses.edit', 'Renewal Follow-up Statuses Edit', 'renewal_followup_statuses', 'EDIT'],
    ['renewal_followup_statuses.activate', 'Renewal Follow-up Statuses Activate', 'renewal_followup_statuses', 'ACTIVATE'],
    ['renewals.delete', 'Customer Renewals Delete', 'renewals', 'DELETE'],
    ['customer_renewals.renew', 'Customer Renewals Renew', 'customer_renewals', 'RENEW'],
    ['customer_renewals.history', 'Customer Renewals History', 'customer_renewals', 'HISTORY'],
    ['sim_lifecycle.view', 'SIM Lifecycle View', 'sim_lifecycle', 'VIEW'],
    ['sim_lifecycle.edit', 'SIM Lifecycle Edit', 'sim_lifecycle', 'EDIT'],
    ['history.view', 'History View', 'history', 'VIEW'],
    ['roles.view', 'Roles View', 'roles', 'VIEW'],
    ['roles.add', 'Roles Add', 'roles', 'ADD'],
    ['roles.edit', 'Roles Edit', 'roles', 'EDIT'],
    ['roles.delete', 'Roles Delete', 'roles', 'DELETE'],
    ['permissions.view', 'Permissions View', 'permissions', 'VIEW'],
    ['permissions.assign', 'Permissions Assign', 'permissions', 'ASSIGN'],
    ['users.view', 'Users View', 'users', 'VIEW'],
    ['users.add', 'Users Add', 'users', 'ADD'],
    ['users.edit', 'Users Edit', 'users', 'EDIT'],
    ['users.reset_password', 'Users Reset Password', 'users', 'RESET_PASSWORD'],
    ['users.reveal_credential', 'Users Reveal Credential', 'users', 'REVEAL_CREDENTIAL'],
    ['users.delete', 'Users Delete', 'users', 'DELETE'],
    ['users.status', 'Users Status', 'users', 'STATUS'],
    ['device_alert.view', 'Device Alert View', 'device_alert', 'VIEW'],
    ['device_alert.add', 'Device Alert Add', 'device_alert', 'ADD'],
    ['device_alert.edit', 'Device Alert Edit', 'device_alert', 'EDIT'],
    ['device_alert.delete', 'Device Alert Delete', 'device_alert', 'DELETE'],
    ['device_types.view', 'Device Types View', 'device_types', 'VIEW'],
    ['device_types.add', 'Device Types Add', 'device_types', 'ADD'],
    ['device_types.edit', 'Device Types Edit', 'device_types', 'EDIT'],
    ['device_types.delete', 'Device Types Delete', 'device_types', 'DELETE'],
    ['sim_validity.view', 'SIM Validity View', 'sim_validity', 'VIEW'],
    ['sim_validity.add', 'SIM Validity Add', 'sim_validity', 'ADD'],
    ['sim_validity.edit', 'SIM Validity Edit', 'sim_validity', 'EDIT'],
    ['sim_validity.delete', 'SIM Validity Delete', 'sim_validity', 'DELETE'],
    ['password.change', 'Change Password', 'password', 'CHANGE']
    ,['platforms.view', 'Platform View', 'platforms', 'VIEW']
    ,['platforms.add', 'Platform Add', 'platforms', 'ADD']
    ,['platforms.edit', 'Platform Edit', 'platforms', 'EDIT']
    ,['platforms.delete', 'Platform Delete', 'platforms', 'DELETE']
    ,['payment_modes.view', 'Payment Modes View', 'payment_modes', 'VIEW']
    ,['payment_modes.add', 'Payment Modes Add', 'payment_modes', 'ADD']
    ,['payment_modes.edit', 'Payment Modes Edit', 'payment_modes', 'EDIT']
    ,['payment_modes.delete', 'Payment Modes Delete', 'payment_modes', 'DELETE']
    ,['vehicle_types.view', 'Vehicle Types View', 'vehicle_types', 'VIEW']
    ,['vehicle_types.add', 'Vehicle Types Add', 'vehicle_types', 'ADD']
    ,['vehicle_types.edit', 'Vehicle Types Edit', 'vehicle_types', 'EDIT']
    ,['vehicle_types.delete', 'Vehicle Types Delete', 'vehicle_types', 'DELETE']
    ,['lead_closures.view', 'Lead Closure View', 'lead_closures', 'VIEW']
    ,['lead_closures.add', 'Lead Closure Add', 'lead_closures', 'ADD']
    ,['lead_closures.edit', 'Lead Closure Edit', 'lead_closures', 'EDIT']
    ,['lead_closures.delete', 'Lead Closure Delete', 'lead_closures', 'DELETE']
    ,['sale_amounts.view', 'Sale Amount View', 'sale_amounts', 'VIEW']
    ,['sale_amounts.add', 'Sale Amount Add', 'sale_amounts', 'ADD']
    ,['sale_amounts.edit', 'Sale Amount Edit', 'sale_amounts', 'EDIT']
    ,['sale_amounts.delete', 'Sale Amount Delete', 'sale_amounts', 'DELETE']
    ,['crm_pipelines.view', 'CRM Pipelines View', 'crm_pipelines', 'VIEW']
    ,['crm_pipelines.add', 'CRM Pipelines Add', 'crm_pipelines', 'ADD']
    ,['crm_pipelines.edit', 'CRM Pipelines Edit', 'crm_pipelines', 'EDIT']
    ,['crm_pipelines.delete', 'CRM Pipelines Delete', 'crm_pipelines', 'DELETE']
    ,['crm_campaigns.view', 'CRM Campaigns View', 'crm_campaigns', 'VIEW']
    ,['crm_campaigns.add', 'CRM Campaigns Add', 'crm_campaigns', 'ADD']
    ,['crm_campaigns.edit', 'CRM Campaigns Edit', 'crm_campaigns', 'EDIT']
    ,['crm_campaigns.delete', 'CRM Campaigns Delete', 'crm_campaigns', 'DELETE']
    ,['crm_lead_status.view', 'CRM Lead Status View', 'crm_lead_status', 'VIEW']
    ,['crm_lead_status.add', 'CRM Lead Status Add', 'crm_lead_status', 'ADD']
    ,['crm_lead_status.edit', 'CRM Lead Status Edit', 'crm_lead_status', 'EDIT']
    ,['crm_lead_status.activate', 'CRM Lead Status Activate', 'crm_lead_status', 'ACTIVATE']
    ,['crm_lead_stage.view', 'CRM Lead Stage View', 'crm_lead_stage', 'VIEW']
    ,['crm_lead_stage.add', 'CRM Lead Stage Add', 'crm_lead_stage', 'ADD']
    ,['crm_lead_stage.edit', 'CRM Lead Stage Edit', 'crm_lead_stage', 'EDIT']
    ,['crm_lead_stage.activate', 'CRM Lead Stage Activate', 'crm_lead_stage', 'ACTIVATE']
    ,['crm_leads.view', 'CRM Leads View', 'crm_leads', 'VIEW']
    ,['crm_leads.add', 'CRM Leads Add', 'crm_leads', 'ADD']
    ,['crm_leads.edit', 'CRM Leads Edit', 'crm_leads', 'EDIT']
    ,['crm_leads.delete', 'CRM Leads Delete', 'crm_leads', 'DELETE']
    ,['crm_leads.assign', 'CRM Leads Assign', 'crm_leads', 'ASSIGN']
    ,['crm_leads.my_view', 'CRM My Leads View', 'crm_leads', 'MY_VIEW']
    ,['crm_leads.transfer', 'CRM Lead Transfer', 'crm_leads', 'TRANSFER']
    ,['crm_leads.transfer_bulk', 'CRM Bulk Lead Transfer', 'crm_leads', 'BULK_TRANSFER']
    ,['crm_leads.transfer_history', 'CRM Lead Transfer History View', 'crm_leads', 'TRANSFER_HISTORY']
    ,['crm_followups.view', 'CRM Follow-ups View', 'crm_followups', 'VIEW']
    ,['crm_followups.add', 'CRM Follow-ups Add', 'crm_followups', 'ADD']
    ,['crm_followups.edit', 'CRM Follow-ups Edit', 'crm_followups', 'EDIT']
    ,['crm_closures.view', 'CRM Closures View', 'crm_closures', 'VIEW']
    ,['crm_closures.add', 'CRM Closures Add', 'crm_closures', 'ADD']
    ,['crm_closures.edit', 'CRM Closures Edit', 'crm_closures', 'EDIT']
    ,['crm_closures.approve', 'CRM Closures Approve', 'crm_closures', 'APPROVE']
    ,['crm_rejected_vehicles.view', 'CRM Reject List View', 'crm_rejected_vehicles', 'VIEW']
    ,['crm_installations.view', 'CRM Installations View', 'crm_installations', 'VIEW']
    ,['crm_installations.assign', 'CRM Installations Assign', 'crm_installations', 'ASSIGN']
    ,['crm_installations.manage', 'CRM Installations Manage', 'crm_installations', 'MANAGE']
    ,['crm_notifications.view', 'CRM Notifications View', 'crm_notifications', 'VIEW']
    ,['support.view', 'Support View', 'support', 'VIEW']
    ,['support.add', 'Support Add', 'support', 'ADD']
    ,['support.edit', 'Support Edit', 'support', 'EDIT']
    ,['support.delete', 'Support Delete', 'support', 'DELETE']
    ,['support.assign', 'Support Assign', 'support', 'ASSIGN']
    ,['support.close', 'Support Close', 'support', 'CLOSE']
    ,['support.qa.view', 'Support Questions View', 'support', 'QA_VIEW']
    ,['support.qa.manage', 'Support Questions Manage', 'support', 'QA_MANAGE']
    ,['attendance.view', 'Attendance Reports View', 'attendance', 'VIEW']
    ,['attendance.settings', 'Attendance Settings Manage', 'attendance', 'SETTINGS']
    ,['attendance.self.view', 'My Attendance View', 'attendance', 'SELF_VIEW']
    ,['employee_working_reports.view', 'View Employee Working Reports', 'employee_working_reports', 'VIEW']
    ,['employee_working_reports.own.view', 'View Own Employee Working Reports', 'employee_working_reports', 'OWN_VIEW']
    ,['employee_working_reports.download', 'Download Employee Working Reports', 'employee_working_reports', 'DOWNLOAD']
];

foreach ($permissionDefinitions as $permission) {
    [$key, $name, $module, $action] = $permission;
    $safeKey = $conn->real_escape_string($key);
    $safeName = $conn->real_escape_string($name);
    $safeModule = $conn->real_escape_string($module);
    $safeAction = $conn->real_escape_string($action);
    $conn->query("INSERT INTO permissions (permission_key, permission_name, module, action) VALUES ('$safeKey', '$safeName', '$safeModule', '$safeAction') ON DUPLICATE KEY UPDATE permission_name = VALUES(permission_name), module = VALUES(module), action = VALUES(action)");
}

$conn->query("INSERT IGNORE INTO attendance_settings (id, office_start_time, office_end_time, full_day_hours, half_day_hours, inactivity_minutes, timezone) VALUES (1, '09:30:00', '18:30:00', 8.00, 4.00, 5, 'Asia/Kolkata')");
$conn->query("INSERT INTO attendance_settings_history (office_start_time, office_end_time, full_day_hours, half_day_hours, inactivity_minutes, timezone, updated_by_user_id, effective_at_utc) SELECT office_start_time, office_end_time, full_day_hours, half_day_hours, inactivity_minutes, timezone, updated_by_user_id, UTC_TIMESTAMP() FROM attendance_settings WHERE id = 1 AND NOT EXISTS (SELECT 1 FROM attendance_settings_history)");
$conn->query("INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r JOIN permissions p ON p.permission_key IN ('attendance.view', 'attendance.settings') WHERE LOWER(TRIM(r.role_name)) = 'admin'");
$conn->query("INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r JOIN permissions p ON p.permission_key = 'transaction_ids.lookup' WHERE LOWER(TRIM(r.role_name)) = 'admin'");
$conn->query("INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r JOIN permissions p ON p.permission_key = 'attendance.self.view' WHERE LOWER(TRIM(r.role_name)) IN ('employee', 'tl')");
$conn->query("INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r JOIN permissions p ON p.permission_key = 'customer_renewals.followup' WHERE LOWER(REPLACE(REPLACE(REPLACE(TRIM(r.role_name), ' ', ''), '_', ''), '-', '')) NOT IN ('dealer', 'technician')");
$conn->query("INSERT IGNORE INTO role_permissions (role_id, permission_id)
    SELECT r.id, p.id
    FROM roles r
    JOIN permissions p ON p.permission_key IN (
        'customer_renewals.view',
        'customer_renewals.edit',
        'customer_renewals.renew',
        'customer_renewals.history'
    )
    WHERE LOWER(REPLACE(REPLACE(REPLACE(TRIM(r.role_name), ' ', ''), '_', ''), '-', '')) IN ('employee', 'tl')");

$roleCheck = $conn->query("SELECT id FROM roles WHERE role_name = 'Super Admin' LIMIT 1");
if ($roleCheck && $roleCheck->num_rows === 0) {
    $conn->query("INSERT INTO roles (role_name, description, status, is_system_role) VALUES ('Super Admin', 'System-level administrator with unrestricted access.', 'active', 1)");
}

$superRoleId = $conn->query("SELECT id FROM roles WHERE role_name = 'Super Admin' LIMIT 1")->fetch_assoc()['id'];
if ($superRoleId) {
    $permResult = $conn->query("SELECT id FROM permissions");
    while ($row = $permResult->fetch_assoc()) {
        $permId = (int)$row['id'];
        $conn->query("INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES ($superRoleId, $permId)");
    }
}

$adminUserId = $conn->query("SELECT id FROM users WHERE username = 'admin' LIMIT 1")->fetch_assoc()['id'] ?? null;
if ($adminUserId) {
    $conn->query("UPDATE users SET employee_name = 'Admin User', mobile_no = '9876543210', role = 'super_admin', role_id = $superRoleId, status = 'active' WHERE id = $adminUserId");
}

$adminPassword = password_hash('admin123', PASSWORD_DEFAULT);
$conn->query("INSERT INTO users (username, password, employee_name, mobile_no, role, role_id, status) VALUES ('admin', '$adminPassword', 'Admin User', '9876543210', 'super_admin', $superRoleId, 'active') ON DUPLICATE KEY UPDATE password = VALUES(password), employee_name = VALUES(employee_name), mobile_no = VALUES(mobile_no), role = VALUES(role), role_id = VALUES(role_id), status = VALUES(status)");

$deviceTypes = ['Basic', 'Voice', 'AC', 'Dashcam', 'S20', 'S15', 'G60', 'OBD', 'AIS140', '12V Relay', '24V Relay'];
foreach ($deviceTypes as $model) {
    $safeModel = $conn->real_escape_string($model);
    $conn->query("INSERT INTO device_types (device_type) VALUES ('$safeModel') ON DUPLICATE KEY UPDATE device_type = VALUES(device_type)");
}

try {
    backfillTransactionIdRegistry($conn);
} catch (Throwable $error) {
    $conn->close();
    die("Transaction ID migration failed: " . $error->getMessage() . "\n");
}

$conn->close();
echo "RBAC bootstrap completed.\n";
?>
