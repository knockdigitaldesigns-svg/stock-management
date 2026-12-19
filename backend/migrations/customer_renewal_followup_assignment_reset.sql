ALTER TABLE customer_renewals
    ADD COLUMN followup_assignment_after_id INT UNSIGNED NOT NULL DEFAULT 0
        AFTER assigned_at;
