-- Apply after crm_multi_device_installations.sql and crm_installer_rejection_notes.sql.
-- Keep technician-rejected vehicles out of Form Approval until their lead owner
-- records a follow-up and converts that specific vehicle.
USE stock_management;

ALTER TABLE crm_closure_installation_devices
    ADD COLUMN IF NOT EXISTS lead_conversion_by_user_id INT DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS lead_conversion_at DATETIME DEFAULT NULL;
