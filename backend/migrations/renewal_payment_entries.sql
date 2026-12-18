CREATE TABLE IF NOT EXISTS renewal_shared_transactions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    transaction_id CHAR(6) NOT NULL,
    original_amount DECIMAL(12,2) NOT NULL,
    payment_mode VARCHAR(50) NOT NULL,
    customer_id INT DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_renewal_shared_transaction_id (transaction_id),
    KEY idx_renewal_shared_transaction_customer (customer_id, id),
    CONSTRAINT fk_renewal_shared_transaction_customer
        FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_renewal_shared_transaction_user
        FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @renewal_shared_customer_column_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'renewal_shared_transactions'
      AND COLUMN_NAME = 'customer_id'
);
SET @renewal_shared_customer_column_sql = IF(
    @renewal_shared_customer_column_exists = 0,
    'ALTER TABLE renewal_shared_transactions ADD COLUMN customer_id INT DEFAULT NULL AFTER payment_mode',
    'SELECT 1'
);
PREPARE renewal_shared_customer_column_stmt FROM @renewal_shared_customer_column_sql;
EXECUTE renewal_shared_customer_column_stmt;
DEALLOCATE PREPARE renewal_shared_customer_column_stmt;

SET @renewal_shared_customer_index_exists = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'renewal_shared_transactions'
      AND INDEX_NAME = 'idx_renewal_shared_transaction_customer'
);
SET @renewal_shared_customer_index_sql = IF(
    @renewal_shared_customer_index_exists = 0,
    'ALTER TABLE renewal_shared_transactions ADD KEY idx_renewal_shared_transaction_customer (customer_id, id)',
    'SELECT 1'
);
PREPARE renewal_shared_customer_index_stmt FROM @renewal_shared_customer_index_sql;
EXECUTE renewal_shared_customer_index_stmt;
DEALLOCATE PREPARE renewal_shared_customer_index_stmt;

SET @renewal_shared_customer_fk_exists = (
    SELECT COUNT(*)
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'renewal_shared_transactions'
      AND COLUMN_NAME = 'customer_id'
      AND REFERENCED_TABLE_NAME = 'customers'
);
SET @renewal_shared_customer_fk_sql = IF(
    @renewal_shared_customer_fk_exists = 0,
    'ALTER TABLE renewal_shared_transactions ADD CONSTRAINT fk_renewal_shared_transaction_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT',
    'SELECT 1'
);
PREPARE renewal_shared_customer_fk_stmt FROM @renewal_shared_customer_fk_sql;
EXECUTE renewal_shared_customer_fk_stmt;
DEALLOCATE PREPARE renewal_shared_customer_fk_stmt;

CREATE TABLE IF NOT EXISTS renewal_payment_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    history_id INT UNSIGNED NOT NULL,
    shared_transaction_id BIGINT UNSIGNED DEFAULT NULL,
    transaction_id CHAR(6) DEFAULT NULL,
    amount DECIMAL(12,2) NOT NULL,
    payment_mode VARCHAR(50) NOT NULL,
    payment_date DATE NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_renewal_payment_entries_history (history_id, id),
    KEY idx_renewal_payment_entries_shared (shared_transaction_id, id),
    CONSTRAINT fk_renewal_payment_entry_history
        FOREIGN KEY (history_id) REFERENCES renewal_history(id) ON DELETE CASCADE,
    CONSTRAINT fk_renewal_payment_entry_shared
        FOREIGN KEY (shared_transaction_id) REFERENCES renewal_shared_transactions(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
