ALTER TABLE promos
  ADD COLUMN max_uses INT UNSIGNED NOT NULL DEFAULT 100 AFTER minimum_order,
  ADD COLUMN max_uses_per_user INT UNSIGNED NOT NULL DEFAULT 1 AFTER max_uses;

ALTER TABLE orders
  ADD INDEX idx_orders_promo_user (promo_code, user_id);
