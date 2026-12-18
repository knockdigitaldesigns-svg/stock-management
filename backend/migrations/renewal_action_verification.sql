CREATE TABLE IF NOT EXISTS renewal_action_verification_requests (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    renewal_id INT NOT NULL,
    request_type ENUM('action', 'delete', 'undo') NOT NULL,
    action_type VARCHAR(50) NOT NULL,
    payload LONGTEXT NOT NULL,
    status ENUM('Pending Verification', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending Verification',
    submitter_user_id INT NOT NULL,
    reviewer_user_id INT DEFAULT NULL,
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_at DATETIME DEFAULT NULL,
    rejection_reason VARCHAR(500) DEFAULT NULL,
    INDEX idx_renewal_verification_status (status, submitted_at),
    INDEX idx_renewal_verification_renewal (renewal_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
