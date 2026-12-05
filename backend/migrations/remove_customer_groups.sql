-- Remove only Customer Group structures. Customer, payment, allocation,
-- installment, and verification records are retained.
ALTER TABLE customer_shared_payment_transactions
    DROP FOREIGN KEY IF EXISTS fk_customer_shared_payment_group,
    DROP COLUMN IF EXISTS created_customer_group_id;

DROP TABLE IF EXISTS customer_group_history;
DROP TABLE IF EXISTS customer_group_members;
DROP TABLE IF EXISTS customer_groups;
