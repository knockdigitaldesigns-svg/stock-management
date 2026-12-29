ALTER TABLE courier_requests
    ADD COLUMN recipient_verification_status ENUM('Pending', 'Approved', 'Rejected') DEFAULT NULL,
    ADD COLUMN recipient_verified_by_user_id INT DEFAULT NULL,
    ADD COLUMN recipient_verified_at DATETIME DEFAULT NULL,
    ADD COLUMN recipient_verification_reason TEXT DEFAULT NULL,
    ADD KEY idx_courier_recipient_verification
        (recipient_verification_status, courier_status, courier_to_person);
