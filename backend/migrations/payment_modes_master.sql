CREATE TABLE IF NOT EXISTS payment_modes (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    mode_name VARCHAR(50) NOT NULL,
    status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_payment_modes_name (mode_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @payment_modes_status_exists = (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'payment_modes'
      AND column_name = 'status'
);
SET @payment_modes_status_sql = IF(
    @payment_modes_status_exists = 0,
    'ALTER TABLE payment_modes ADD COLUMN status ENUM(''Active'', ''Inactive'') NOT NULL DEFAULT ''Active'' AFTER mode_name',
    'SELECT 1'
);
PREPARE payment_modes_status_stmt FROM @payment_modes_status_sql;
EXECUTE payment_modes_status_stmt;
DEALLOCATE PREPARE payment_modes_status_stmt;

INSERT IGNORE INTO payment_modes (mode_name) VALUES
    ('ET Gpay'),
    ('ET Phonepe'),
    ('ET Paytm'),
    ('ET Account'),
    ('8002 Gpay'),
    ('8002 Phonepe'),
    ('8002 Paytm'),
    ('Wati Gpay'),
    ('Wati Phonepe'),
    ('Wati Paytm'),
    ('PG Gateway'),
    ('Cash');

ALTER TABLE stock_allocations
    MODIFY COLUMN payment_mode VARCHAR(100) DEFAULT NULL;

INSERT INTO permissions (permission_key, permission_name, module, action)
VALUES
    ('payment_modes.view', 'Payment Modes View', 'payment_modes', 'VIEW'),
    ('payment_modes.add', 'Payment Modes Add', 'payment_modes', 'ADD'),
    ('payment_modes.edit', 'Payment Modes Edit', 'payment_modes', 'EDIT'),
    ('payment_modes.delete', 'Payment Modes Delete', 'payment_modes', 'DELETE')
ON DUPLICATE KEY UPDATE
    permission_name = VALUES(permission_name),
    module = VALUES(module),
    action = VALUES(action);
