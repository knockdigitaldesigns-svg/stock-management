-- Add notes captured during installation assignment approval or reassignment.
-- Safe to rerun against stock_management.

ALTER TABLE crm_lead_closure_forms
    ADD COLUMN IF NOT EXISTS installation_assignment_notes TEXT DEFAULT NULL AFTER rejection_reason;
