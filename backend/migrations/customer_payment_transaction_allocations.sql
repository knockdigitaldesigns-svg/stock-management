-- Apply after customer_shared_transaction_allocations.sql and customer_payment_transactions.sql.
CREATE TABLE IF NOT EXISTS customer_payment_transaction_allocations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    payment_transaction_id BIGINT NOT NULL,
    shared_transaction_id BIGINT UNSIGNED NOT NULL,
    payment_id INT NOT NULL,
    customer_id INT NOT NULL,
    vehicle_id INT DEFAULT NULL,
    allocated_amount DECIMAL(12,2) NOT NULL,
    status ENUM('Active', 'Released') NOT NULL DEFAULT 'Active',
    created_by_user_id INT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_customer_payment_transaction_allocation (payment_transaction_id),
    KEY idx_customer_payment_transaction_allocations_transaction (shared_transaction_id, status, id),
    KEY idx_customer_payment_transaction_allocations_payment (payment_id, customer_id, vehicle_id),
    CONSTRAINT fk_customer_payment_transaction_allocation_history
        FOREIGN KEY (payment_transaction_id)
        REFERENCES customer_payment_transactions(id) ON DELETE CASCADE,
    CONSTRAINT fk_customer_payment_transaction_allocation_shared
        FOREIGN KEY (shared_transaction_id)
        REFERENCES customer_shared_payment_transactions(id) ON DELETE RESTRICT,
    CONSTRAINT fk_customer_payment_transaction_allocation_payment
        FOREIGN KEY (payment_id) REFERENCES customer_payments(id) ON DELETE CASCADE,
    CONSTRAINT fk_customer_payment_transaction_allocation_customer
        FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
    CONSTRAINT fk_customer_payment_transaction_allocation_vehicle
        FOREIGN KEY (vehicle_id) REFERENCES customer_vehicle_details(id) ON DELETE SET NULL,
    CONSTRAINT fk_customer_payment_transaction_allocation_created_by
        FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
