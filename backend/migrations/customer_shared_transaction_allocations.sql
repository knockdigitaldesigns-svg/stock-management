-- Additive schema only. Existing per-vehicle payment history is preserved;
-- legacy transaction amounts are not backfilled because they were not stored.
CREATE TABLE IF NOT EXISTS customer_shared_payment_transactions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    transaction_id CHAR(6) NOT NULL,
    original_amount DECIMAL(12,2) NOT NULL,
    payment_mode VARCHAR(50) NOT NULL,
    customer_id INT NOT NULL,
    created_by_user_id INT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_customer_shared_payment_transaction_id (transaction_id),
    KEY idx_customer_shared_payment_customer (customer_id, id),
    CONSTRAINT fk_customer_shared_payment_customer
        FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_customer_shared_payment_user
        FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_payment_allocations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    shared_transaction_id BIGINT UNSIGNED NOT NULL,
    payment_id INT NOT NULL,
    customer_id INT NOT NULL,
    vehicle_id INT DEFAULT NULL,
    allocated_amount DECIMAL(12,2) NOT NULL,
    status ENUM('Active', 'Released') NOT NULL DEFAULT 'Active',
    active_payment_id INT GENERATED ALWAYS AS (
        CASE WHEN status = 'Active' THEN payment_id ELSE NULL END
    ) STORED,
    created_by_user_id INT DEFAULT NULL,
    released_by_user_id INT DEFAULT NULL,
    released_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_customer_payment_active_allocation (active_payment_id),
    KEY idx_customer_payment_allocations_transaction (shared_transaction_id, status, id),
    KEY idx_customer_payment_allocations_customer (customer_id, vehicle_id),
    CONSTRAINT fk_customer_payment_allocation_transaction
        FOREIGN KEY (shared_transaction_id)
        REFERENCES customer_shared_payment_transactions(id) ON DELETE RESTRICT,
    CONSTRAINT fk_customer_payment_allocation_payment
        FOREIGN KEY (payment_id) REFERENCES customer_payments(id) ON DELETE CASCADE,
    CONSTRAINT fk_customer_payment_allocation_customer
        FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
    CONSTRAINT fk_customer_payment_allocation_vehicle
        FOREIGN KEY (vehicle_id) REFERENCES customer_vehicle_details(id) ON DELETE SET NULL,
    CONSTRAINT fk_customer_payment_allocation_created_by
        FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_customer_payment_allocation_released_by
        FOREIGN KEY (released_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
