ALTER TABLE support_tickets
    ADD COLUMN details_completed TINYINT(1) NOT NULL DEFAULT 1 AFTER issue;
