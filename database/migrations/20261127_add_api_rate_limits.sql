CREATE TABLE IF NOT EXISTS api_rate_limits (
  bucket_hash CHAR(64) NOT NULL PRIMARY KEY,
  window_started_at BIGINT UNSIGNED NOT NULL,
  request_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  INDEX idx_api_rate_limits_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
