<?php
$db = new mysqli('127.0.0.1','root','','stock_management');
$db->query("CREATE TABLE IF NOT EXISTS sim_types (id INT AUTO_INCREMENT PRIMARY KEY, sim_type VARCHAR(100) NOT NULL UNIQUE)");
$db->query("INSERT IGNORE INTO sim_types (id, sim_type) VALUES (1, 'Voice'), (2, 'Non Voice')");
$db->query("INSERT INTO sim_types (sim_type)
    SELECT 'Camera SIM'
    WHERE NOT EXISTS (
        SELECT 1 FROM sim_types WHERE LOWER(TRIM(sim_type)) = 'camera sim'
    )");
echo $db->error;
