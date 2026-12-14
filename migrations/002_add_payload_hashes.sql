-- Add missing columns without resetting existing synchronization state.
SET @ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shop_skladbot_product_sync' AND COLUMN_NAME='synced_hash'), 'SELECT 1', 'ALTER TABLE shop_skladbot_product_sync ADD COLUMN synced_hash CHAR(64) NULL');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
SET @ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shop_skladbot_product_sync' AND COLUMN_NAME='pending_hash'), 'SELECT 1', 'ALTER TABLE shop_skladbot_product_sync ADD COLUMN pending_hash CHAR(64) NULL');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
