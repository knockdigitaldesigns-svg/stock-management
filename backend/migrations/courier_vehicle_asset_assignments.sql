CREATE TABLE IF NOT EXISTS courier_request_asset_assignments (
    request_id INT NOT NULL,
    asset_type ENUM('device', 'sim') NOT NULL,
    vehicle_index SMALLINT UNSIGNED DEFAULT NULL,
    customer_vehicle_id INT DEFAULT NULL,
    stock_allocation_id INT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (request_id, asset_type),
    UNIQUE KEY uq_courier_asset_assignment_stock (stock_allocation_id),
    KEY idx_courier_asset_assignment_vehicle (customer_vehicle_id),
    CONSTRAINT fk_courier_asset_assignment_request
        FOREIGN KEY (request_id) REFERENCES courier_requests(id) ON DELETE CASCADE,
    CONSTRAINT fk_courier_asset_assignment_vehicle
        FOREIGN KEY (customer_vehicle_id) REFERENCES customer_vehicle_details(id) ON DELETE SET NULL,
    CONSTRAINT fk_courier_asset_assignment_stock
        FOREIGN KEY (stock_allocation_id) REFERENCES stock_allocations(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
