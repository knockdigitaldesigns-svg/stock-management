ALTER TABLE renewal_followup_statuses
    ADD COLUMN status_type ENUM('Open', 'Active', 'Resolved', 'Lost')
        NOT NULL DEFAULT 'Open' AFTER status_name,
    ADD COLUMN color VARCHAR(20)
        NOT NULL DEFAULT '#6c757d' AFTER status_type;
