-- Online payments through PayMongo (GCash, Maya, cards). The order keeps the PayMongo
-- checkout session (payment_reference), how it was paid and when.
ALTER TABLE orders
  MODIFY payment_method ENUM('cod','sandbox','online') NOT NULL DEFAULT 'cod',
  ADD COLUMN payment_reference VARCHAR(64) NULL AFTER payment_status,
  ADD COLUMN paid_via VARCHAR(20) NULL AFTER payment_reference,
  ADD COLUMN paid_at DATETIME NULL AFTER paid_via,
  ADD INDEX idx_orders_payment_reference (payment_reference);

-- Customers can turn off order update emails on their Profile page.
ALTER TABLE users
  ADD COLUMN order_emails TINYINT(1) NOT NULL DEFAULT 1 AFTER must_change_password;
