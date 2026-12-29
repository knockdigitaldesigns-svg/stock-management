-- Adds a separately assignable permission for lead-owner Reject List access.
INSERT INTO permissions (permission_key, permission_name, module, action)
VALUES (
    'crm_rejected_vehicles.view',
    'CRM Reject List View',
    'crm_rejected_vehicles',
    'VIEW'
)
ON DUPLICATE KEY UPDATE
    permission_name = VALUES(permission_name),
    module = VALUES(module),
    action = VALUES(action);
