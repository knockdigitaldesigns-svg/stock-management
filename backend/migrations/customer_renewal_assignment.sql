ALTER TABLE customer_renewals
    ADD COLUMN assigned_user_id INT DEFAULT NULL,
    ADD COLUMN assigned_by_user_id INT DEFAULT NULL,
    ADD COLUMN assigned_at DATETIME DEFAULT NULL,
    ADD INDEX idx_customer_renewal_assignee (assigned_user_id),
    ADD CONSTRAINT fk_customer_renewal_assignee
        FOREIGN KEY (assigned_user_id) REFERENCES users(id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    ADD CONSTRAINT fk_customer_renewal_assigner
        FOREIGN KEY (assigned_by_user_id) REFERENCES users(id)
        ON UPDATE CASCADE ON DELETE SET NULL;
