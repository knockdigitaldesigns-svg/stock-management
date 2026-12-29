-- Allow assigned technicians/dealers to record why an installation cannot be completed.
-- Notify the lead closure person and administrators while keeping the assignment active.
USE stock_management;

ALTER TABLE crm_closure_installation_devices
    ADD COLUMN IF NOT EXISTS technician_rejection_status ENUM('Not Rejected', 'Rejected') NOT NULL DEFAULT 'Not Rejected',
    ADD COLUMN IF NOT EXISTS technician_rejection_note TEXT DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS technician_rejected_by_user_id INT DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS technician_rejected_at DATETIME DEFAULT NULL;
