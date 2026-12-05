ALTER TABLE stock_allocations
MODIFY COLUMN sim_status ENUM(
    'Available',
    'Active',
    'Renewed',
    'Deactive',
    'Expired',
    'Safe Custody'
) DEFAULT 'Available';
