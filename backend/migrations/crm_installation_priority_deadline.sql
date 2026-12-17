-- Add superadmin-controlled installation priority and completion deadline.
-- Apply after the CRM installation assignment workflow migration.

ALTER TABLE crm_lead_closure_forms
    ADD COLUMN IF NOT EXISTS installation_priority
        ENUM('Low', 'Medium', 'High') NOT NULL DEFAULT 'Medium',
    ADD COLUMN IF NOT EXISTS installation_due_at DATETIME DEFAULT NULL;

ALTER TABLE crm_notifications
    ADD COLUMN IF NOT EXISTS priority
        ENUM('Normal', 'Low', 'Medium', 'High') NOT NULL DEFAULT 'Normal'
        AFTER notification_type;

ALTER TABLE crm_notifications
    MODIFY COLUMN priority ENUM('Normal', 'Low', 'Medium', 'High')
        NOT NULL DEFAULT 'Normal';
