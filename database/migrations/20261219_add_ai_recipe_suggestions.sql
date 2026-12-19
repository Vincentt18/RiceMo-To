-- AI recipe suggestions (Admin -> Menu -> Add menu item -> Suggest with AI, RecipeSuggester).
-- cost_per_unit: what one gram / ml / piece of an ingredient costs, in pesos (food cost per dish).
-- ai_suggestions: one row per AI request, for checking how well the suggestions work.
ALTER TABLE ingredients ADD COLUMN cost_per_unit DECIMAL(12,4) NULL AFTER low_stock_threshold;

CREATE TABLE ai_suggestions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  feature VARCHAR(40) NOT NULL,
  requested_by BIGINT UNSIGNED NULL,
  provider VARCHAR(120) NOT NULL,
  model VARCHAR(120) NOT NULL,
  input_text VARCHAR(500) NOT NULL,
  output_json TEXT NULL,
  status ENUM('ok','invalid','failed') NOT NULL,
  error VARCHAR(255) NULL,
  duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
  outcome ENUM('accepted','edited') NULL,
  menu_item_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ai_suggestion_user FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_ai_suggestion_menu_item FOREIGN KEY (menu_item_id) REFERENCES menu_items(id) ON DELETE SET NULL,
  INDEX idx_ai_suggestions_feature (feature, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
