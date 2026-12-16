ALTER TABLE customer_installations
    ADD COLUMN IF NOT EXISTS lead_closure_by_user_id INT DEFAULT NULL AFTER lead_closure_id,
    ADD COLUMN IF NOT EXISTS lead_closure_by_type ENUM('ET Office', 'Technician') NOT NULL DEFAULT 'ET Office' AFTER lead_closure_by_user_id,
    ADD COLUMN IF NOT EXISTS lead_closure_by_technician_id INT DEFAULT NULL AFTER lead_closure_by_type,
    ADD KEY IF NOT EXISTS idx_customer_installation_closure_user (lead_closure_by_user_id),
    ADD KEY IF NOT EXISTS idx_customer_installation_closure_technician (lead_closure_by_technician_id);
