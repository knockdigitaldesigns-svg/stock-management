USE stock_management;

SET @has_crm_closure_customer_index = (
    SELECT COUNT(*)
    FROM information_schema.statistics
    WHERE table_schema = DATABASE()
      AND table_name = 'crm_lead_closure_forms'
      AND index_name = 'idx_crm_closure_customer'
);
SET @add_crm_closure_customer_index = IF(
    @has_crm_closure_customer_index = 0,
    'ALTER TABLE crm_lead_closure_forms ADD INDEX idx_crm_closure_customer (customer_id)',
    'SELECT 1'
);
PREPARE crm_closure_customer_index_stmt FROM @add_crm_closure_customer_index;
EXECUTE crm_closure_customer_index_stmt;
DEALLOCATE PREPARE crm_closure_customer_index_stmt;

SET @has_unique_crm_closure_customer = (
    SELECT COUNT(*)
    FROM information_schema.statistics
    WHERE table_schema = DATABASE()
      AND table_name = 'crm_lead_closure_forms'
      AND index_name = 'uq_crm_closure_customer'
);
SET @drop_crm_closure_customer_index = IF(
    @has_unique_crm_closure_customer > 0,
    'ALTER TABLE crm_lead_closure_forms DROP INDEX uq_crm_closure_customer',
    'SELECT 1'
);
PREPARE crm_closure_customer_index_stmt FROM @drop_crm_closure_customer_index;
EXECUTE crm_closure_customer_index_stmt;
DEALLOCATE PREPARE crm_closure_customer_index_stmt;
