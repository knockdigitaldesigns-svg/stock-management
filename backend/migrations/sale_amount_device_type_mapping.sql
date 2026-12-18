-- Allows preset sale amounts to be associated with one or more device types.
-- Apply to an initialized stock_management database.

CREATE TABLE IF NOT EXISTS sale_amount_device_types (
    device_type_id INT NOT NULL,
    sale_amount_id INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (device_type_id, sale_amount_id),
    KEY idx_sale_amount_device_type_amount (sale_amount_id),
    CONSTRAINT fk_sale_amount_device_type_device
        FOREIGN KEY (device_type_id) REFERENCES device_types(id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_sale_amount_device_type_amount
        FOREIGN KEY (sale_amount_id) REFERENCES sale_amounts(id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
