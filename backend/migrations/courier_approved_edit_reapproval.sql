CREATE TABLE IF NOT EXISTS courier_request_edit_revisions (
    request_id INT NOT NULL PRIMARY KEY,
    original_request_data LONGTEXT NOT NULL,
    original_device_allocation_id INT DEFAULT NULL,
    original_sim_allocation_id INT DEFAULT NULL,
    created_by_user_id INT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
