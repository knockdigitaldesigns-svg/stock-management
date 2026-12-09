ALTER TABLE dealers
    ADD COLUMN dealer_code VARCHAR(16) DEFAULT NULL AFTER id;

ALTER TABLE technicians
    ADD COLUMN technician_code VARCHAR(16) DEFAULT NULL AFTER id;

CREATE TABLE IF NOT EXISTS personnel_display_id_sequences (
    personnel_type ENUM('dealer', 'technician') NOT NULL PRIMARY KEY,
    next_value INT UNSIGNED NOT NULL
);

INSERT IGNORE INTO personnel_display_id_sequences (personnel_type, next_value)
VALUES ('dealer', 1), ('technician', 1);

CREATE TEMPORARY TABLE dealer_display_id_backfill (
    sequence_no INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    dealer_record_id INT NOT NULL UNIQUE
);

INSERT INTO dealer_display_id_backfill (dealer_record_id)
SELECT id FROM dealers ORDER BY created_at ASC, id ASC;

UPDATE dealers d
INNER JOIN dealer_display_id_backfill b ON b.dealer_record_id = d.id
SET d.dealer_code = CONCAT('ETD', LPAD(b.sequence_no, 3, '0'));

DROP TEMPORARY TABLE dealer_display_id_backfill;

CREATE TEMPORARY TABLE technician_display_id_backfill (
    sequence_no INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    technician_record_id INT NOT NULL UNIQUE
);

INSERT INTO technician_display_id_backfill (technician_record_id)
SELECT id FROM technicians ORDER BY created_at ASC, id ASC;

UPDATE technicians t
INNER JOIN technician_display_id_backfill b ON b.technician_record_id = t.id
SET t.technician_code = CONCAT('ETT', LPAD(b.sequence_no, 3, '0'));

DROP TEMPORARY TABLE technician_display_id_backfill;

UPDATE personnel_display_id_sequences
SET next_value = (SELECT COUNT(*) + 1 FROM dealers)
WHERE personnel_type = 'dealer';

UPDATE personnel_display_id_sequences
SET next_value = (SELECT COUNT(*) + 1 FROM technicians)
WHERE personnel_type = 'technician';

ALTER TABLE dealers
    MODIFY COLUMN dealer_code VARCHAR(16) NOT NULL,
    ADD UNIQUE KEY dealer_code_unique (dealer_code);

ALTER TABLE technicians
    MODIFY COLUMN technician_code VARCHAR(16) NOT NULL,
    ADD UNIQUE KEY technician_code_unique (technician_code);
