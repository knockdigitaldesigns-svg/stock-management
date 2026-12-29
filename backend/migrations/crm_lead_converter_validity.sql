ALTER TABLE crm_lead_closure_forms
    ADD COLUMN validity_months INT DEFAULT NULL AFTER device_type;
