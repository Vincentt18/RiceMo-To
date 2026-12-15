-- QR table ordering. Each dining table has a secret code printed in its QR (an admin can replace it,
-- which retires the printed QR). Diners' orders from one sitting share an open bill
-- (table_sessions) that the counter settles in cash, which closes it. The feature is off until an
-- admin turns it on (store_settings.qr_ordering_enabled).
CREATE TABLE dining_tables (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  label VARCHAR(40) NOT NULL UNIQUE,
  code CHAR(32) NOT NULL UNIQUE,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE table_sessions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  table_id INT UNSIGNED NOT NULL,
  opened_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  closed_at DATETIME NULL,
  closed_by BIGINT UNSIGNED NULL,
  CONSTRAINT fk_table_session_table FOREIGN KEY (table_id) REFERENCES dining_tables(id),
  CONSTRAINT fk_table_session_closer FOREIGN KEY (closed_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_table_sessions_open (table_id, closed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- guest_token_hash: SHA-256 of the diner's browser token. Once staff accept a phone's first order
-- at a table, its later orders in the same sitting go straight to the kitchen.
ALTER TABLE orders
  ADD COLUMN table_session_id BIGINT UNSIGNED NULL AFTER rider_id,
  ADD COLUMN guest_token_hash CHAR(64) NULL AFTER table_session_id,
  ADD CONSTRAINT fk_order_table_session FOREIGN KEY (table_session_id) REFERENCES table_sessions(id) ON DELETE SET NULL,
  ADD INDEX idx_orders_table_session (table_session_id);

ALTER TABLE store_settings
  ADD COLUMN qr_ordering_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER is_open;
