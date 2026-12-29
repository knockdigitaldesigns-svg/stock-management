-- Add installer assignments per vehicle so rejected vehicles can be reassigned
-- without changing the other vehicles in the same closure.
USE stock_management;

ALTER TABLE crm_closure_installation_devices
    ADD COLUMN IF NOT EXISTS installation_person_type
        ENUM('Technician', 'Onsite Dealer', 'Offsite Dealer') DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS installation_person_id INT DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS installation_person_user_id INT DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS installation_assigned_by_user_id INT DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS installation_assigned_at DATETIME DEFAULT NULL,
    ADD INDEX IF NOT EXISTS idx_crm_installation_device_user_status
        (installation_person_user_id, installation_status);
