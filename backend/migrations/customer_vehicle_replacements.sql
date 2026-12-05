CREATE TABLE IF NOT EXISTS customer_vehicle_replacements (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_key VARCHAR(64) NOT NULL,
    customer_id INT DEFAULT NULL,
    vehicle_id INT DEFAULT NULL,
    replacement_type ENUM(
        'Device Change',
        'SIM Change',
        'Both Change (Device + SIM)'
    ) NOT NULL,
    replacement_date DATE NOT NULL,
    replaced_by_user_id INT DEFAULT NULL,
    replaced_by_name VARCHAR(150) NOT NULL,
    old_device_id INT DEFAULT NULL,
    old_device_model_id INT DEFAULT NULL,
    old_imei_no VARCHAR(15) DEFAULT NULL,
    new_device_id INT DEFAULT NULL,
    new_device_model_id INT DEFAULT NULL,
    new_imei_no VARCHAR(15) DEFAULT NULL,
    old_sim_id_1 INT DEFAULT NULL,
    old_sim_no_1 VARCHAR(13) DEFAULT NULL,
    new_sim_id_1 INT DEFAULT NULL,
    new_sim_no_1 VARCHAR(13) DEFAULT NULL,
    old_sim_id_2 INT DEFAULT NULL,
    old_sim_no_2 VARCHAR(13) DEFAULT NULL,
    new_sim_id_2 INT DEFAULT NULL,
    new_sim_no_2 VARCHAR(13) DEFAULT NULL,
    old_installation_person_type VARCHAR(50) DEFAULT NULL,
    old_installation_person_id INT DEFAULT NULL,
    old_lead_closure_by_user_id INT DEFAULT NULL,
    old_installation_date DATE DEFAULT NULL,
    new_installation_person_type VARCHAR(50) NOT NULL,
    new_installation_person_id INT DEFAULT NULL,
    new_lead_closure_by_user_id INT NOT NULL,
    new_installation_date DATE NOT NULL,
    replacement_total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    replacement_amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    replacement_amount_pending DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    replacement_payment_status ENUM('Paid', 'Partially Paid', 'Not Paid') NOT NULL DEFAULT 'Not Paid',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_customer_vehicle_replacement_request (request_key),
    KEY idx_customer_vehicle_replacement_customer (customer_id, replacement_date),
    KEY idx_customer_vehicle_replacement_vehicle (vehicle_id, replacement_date),
    CONSTRAINT fk_customer_vehicle_replacement_customer
        FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL,
    CONSTRAINT fk_customer_vehicle_replacement_vehicle
        FOREIGN KEY (vehicle_id) REFERENCES customer_vehicle_details(id) ON DELETE SET NULL,
    CONSTRAINT fk_customer_vehicle_replacement_user
        FOREIGN KEY (replaced_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_customer_vehicle_replacement_old_device
        FOREIGN KEY (old_device_id) REFERENCES devices(id) ON DELETE RESTRICT,
    CONSTRAINT fk_customer_vehicle_replacement_new_device
        FOREIGN KEY (new_device_id) REFERENCES devices(id) ON DELETE RESTRICT,
    CONSTRAINT fk_customer_vehicle_replacement_old_sim_1
        FOREIGN KEY (old_sim_id_1) REFERENCES sims(id) ON DELETE RESTRICT,
    CONSTRAINT fk_customer_vehicle_replacement_new_sim_1
        FOREIGN KEY (new_sim_id_1) REFERENCES sims(id) ON DELETE RESTRICT,
    CONSTRAINT fk_customer_vehicle_replacement_old_sim_2
        FOREIGN KEY (old_sim_id_2) REFERENCES sims(id) ON DELETE RESTRICT,
    CONSTRAINT fk_customer_vehicle_replacement_new_sim_2
        FOREIGN KEY (new_sim_id_2) REFERENCES sims(id) ON DELETE RESTRICT
) ENGINE=InnoDB
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_vehicle_replacement_payments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    replacement_id BIGINT UNSIGNED NOT NULL,
    request_key VARCHAR(64) NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    payment_mode VARCHAR(50) NOT NULL,
    transaction_id CHAR(6) DEFAULT NULL,
    payment_date DATE NOT NULL,
    payment_status VARCHAR(30) NOT NULL DEFAULT 'Paid',
    notes TEXT DEFAULT NULL,
    created_by_user_id INT DEFAULT NULL,
    created_by_name VARCHAR(150) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_customer_vehicle_replacement_payment_request (request_key),
    KEY idx_customer_vehicle_replacement_payment (replacement_id, id),
    KEY idx_customer_vehicle_replacement_payment_transaction (transaction_id),
    CONSTRAINT fk_customer_vehicle_replacement_payment_replacement
        FOREIGN KEY (replacement_id) REFERENCES customer_vehicle_replacements(id) ON DELETE RESTRICT,
    CONSTRAINT fk_customer_vehicle_replacement_payment_user
        FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;
