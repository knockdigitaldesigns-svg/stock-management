SET @device_condition_exists = (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'devices'
      AND column_name = 'device_condition'
);
SET @device_condition_sql = IF(
    @device_condition_exists = 0,
    'ALTER TABLE devices ADD COLUMN device_condition ENUM(''New Device'', ''Old Device'') NOT NULL DEFAULT ''New Device'' AFTER device_model_id',
    'SELECT 1'
);
PREPARE device_condition_stmt FROM @device_condition_sql;
EXECUTE device_condition_stmt;
DEALLOCATE PREPARE device_condition_stmt;
