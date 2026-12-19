CREATE TABLE IF NOT EXISTS renewal_followup_statuses (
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
    CONSTRAINT fk_renewal_followup_status_creator
        FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_renewal_followups (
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
    CONSTRAINT fk_customer_renewal_followup_renewal
        FOREIGN KEY (renewal_id) REFERENCES customer_renewals(id) ON DELETE CASCADE,
    CONSTRAINT fk_customer_renewal_followup_status
        FOREIGN KEY (renewal_status_id) REFERENCES renewal_followup_statuses(id) ON DELETE RESTRICT,
    CONSTRAINT fk_customer_renewal_followup_user
        FOREIGN KEY (recorded_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO permissions (permission_key, permission_name, module, action)
VALUES (
    'customer_renewals.followup',
    'Customer Renewal Follow-up',
    'customer_renewals',
    'FOLLOWUP'
)
ON DUPLICATE KEY UPDATE
    permission_name = VALUES(permission_name),
    module = VALUES(module),
    action = VALUES(action);

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.permission_key = 'customer_renewals.followup'
WHERE LOWER(REPLACE(REPLACE(REPLACE(TRIM(r.role_name), ' ', ''), '_', ''), '-', '')) NOT IN ('dealer', 'technician');
