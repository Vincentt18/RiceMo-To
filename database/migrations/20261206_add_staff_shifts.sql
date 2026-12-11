-- Time in / time out for staff and riders. One row per shift; clock_out_at is NULL while the shift is open.
-- *_by columns hold who pressed the button (the person themself, or an admin correcting the record).
CREATE TABLE IF NOT EXISTS staff_shifts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  clock_in_at DATETIME NOT NULL,
  clock_out_at DATETIME NULL,
  clock_in_by BIGINT UNSIGNED NULL,
  clock_out_by BIGINT UNSIGNED NULL,
  edited_by BIGINT UNSIGNED NULL,
  edited_at DATETIME NULL,
  edit_reason VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_shift_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_shift_in_by FOREIGN KEY (clock_in_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_shift_out_by FOREIGN KEY (clock_out_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_shift_edited_by FOREIGN KEY (edited_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_shift_user_in (user_id, clock_in_at),
  INDEX idx_shift_in (clock_in_at),
  INDEX idx_shift_open (clock_out_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
