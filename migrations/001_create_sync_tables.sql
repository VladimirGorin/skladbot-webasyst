CREATE TABLE IF NOT EXISTS shop_skladbot_product_sync (
    product_id INT NOT NULL,
    synced_edit_datetime DATETIME NULL,
    pending_edit_datetime DATETIME NULL,
    attempts INT NOT NULL DEFAULT 0,
    next_attempt DATETIME NULL,
    last_error TEXT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (product_id),
    KEY idx_pending (next_attempt, pending_edit_datetime)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS shop_skladbot_order_sync (
    order_id INT NOT NULL,
    attempts INT NOT NULL DEFAULT 0,
    next_attempt DATETIME NULL,
    last_error TEXT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (order_id),
    KEY idx_retry (next_attempt)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS shop_skladbot_state (
    state_key VARCHAR(100) NOT NULL,
    state_value TEXT NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (state_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
