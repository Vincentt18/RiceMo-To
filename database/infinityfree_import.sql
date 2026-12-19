-- Rice Mo'To database for InfinityFree / shared hosting (generated 2026-12-19 23:28).
-- Import into your EXISTING database (phpMyAdmin -> select if0_..._db -> Import),
-- or let public/install-*.php import it for you. Safe to run more than once.
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS=0;

CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL UNIQUE,
  phone VARCHAR(32) NULL,
  password_hash VARCHAR(255) NULL,
  role ENUM('customer','staff','rider','admin') NOT NULL DEFAULT 'customer',
  staff_position ENUM('all','cashier','cook') NOT NULL DEFAULT 'all',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  rider_online TINYINT(1) NOT NULL DEFAULT 1,
  rider_break_until DATETIME NULL,
  auth_version INT UNSIGNED NOT NULL DEFAULT 0,
  must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  order_emails TINYINT(1) NOT NULL DEFAULT 1,
  email_verified_at DATETIME NULL,
  verification_token_hash CHAR(64) NULL,
  verification_token_expires_at DATETIME NULL,
  google_sub VARCHAR(64) NULL UNIQUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email_hash CHAR(64) NOT NULL,
  ip_hash CHAR(64) NOT NULL,
  attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_login_attempts_email_time (email_hash, attempted_at),
  INDEX idx_login_attempts_ip_time (ip_hash, attempted_at),
  INDEX idx_login_attempts_attempted_at (attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_rate_limits (
  bucket_hash CHAR(64) NOT NULL PRIMARY KEY,
  window_started_at BIGINT UNSIGNED NOT NULL,
  request_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  INDEX idx_api_rate_limits_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS email_verification_limits (
  email_hash CHAR(64) NOT NULL PRIMARY KEY,
  failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  send_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
  send_date DATE NULL,
  last_sent_at DATETIME NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS password_reset_codes (
  email_hash CHAR(64) NOT NULL PRIMARY KEY,
  code_hash CHAR(64) NULL,
  expires_at DATETIME NULL,
  failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  send_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
  send_date DATE NULL,
  last_sent_at DATETIME NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS store_settings (
  id TINYINT UNSIGNED PRIMARY KEY DEFAULT 1,
  store_name VARCHAR(120) NOT NULL DEFAULT 'Rice Mo’To',
  is_open TINYINT(1) NOT NULL DEFAULT 1,
  qr_ordering_enabled TINYINT(1) NOT NULL DEFAULT 0,
  address VARCHAR(255) NOT NULL DEFAULT 'Manila, Philippines',
  contact_phone VARCHAR(32) NOT NULL DEFAULT '0917 000 0000',
  contact_email VARCHAR(190) NOT NULL DEFAULT 'ricemoto.store@gmail.com',
  business_hours VARCHAR(120) NOT NULL DEFAULT 'Daily · 10:00 AM – 10:00 PM',
  open_time TIME NOT NULL DEFAULT '10:00:00',
  close_time TIME NOT NULL DEFAULT '22:00:00',
  latitude DECIMAL(10,7) NOT NULL DEFAULT 13.8317970,
  longitude DECIMAL(10,7) NOT NULL DEFAULT 120.6298200,
  max_delivery_km DECIMAL(7,2) NOT NULL DEFAULT 15.00,
  base_delivery_fee DECIMAL(8,2) NOT NULL DEFAULT 39.00,
  per_km_rate DECIMAL(8,2) NOT NULL DEFAULT 12.00,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS categories (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL UNIQUE,
  slug VARCHAR(90) NOT NULL UNIQUE,
  sort_order SMALLINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS menu_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  category_id BIGINT UNSIGNED NULL,
  name VARCHAR(120) NOT NULL,
  slug VARCHAR(140) NOT NULL UNIQUE,
  description TEXT NULL,
  image_url VARCHAR(500) NULL,
  price DECIMAL(10,2) NOT NULL,
  is_available TINYINT(1) NOT NULL DEFAULT 1,
  sold_out_until DATETIME NULL,
  is_featured TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_menu_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS addons (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL UNIQUE,
  price DECIMAL(10,2) NOT NULL,
  is_available TINYINT(1) NOT NULL DEFAULT 1,
  sold_out_until DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ingredients (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL UNIQUE,
  unit ENUM('grams','ml','pcs') NOT NULL,
  quantity DECIMAL(12,3) NOT NULL DEFAULT 0,
  low_stock_threshold DECIMAL(12,3) NOT NULL DEFAULT 0,
  cost_per_unit DECIMAL(12,4) NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS recipes (
  menu_item_id BIGINT UNSIGNED NOT NULL,
  ingredient_id BIGINT UNSIGNED NOT NULL,
  quantity DECIMAL(12,3) NOT NULL,
  PRIMARY KEY (menu_item_id, ingredient_id),
  CONSTRAINT fk_recipe_item FOREIGN KEY (menu_item_id) REFERENCES menu_items(id) ON DELETE CASCADE,
  CONSTRAINT fk_recipe_ingredient FOREIGN KEY (ingredient_id) REFERENCES ingredients(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS addon_recipes (
  addon_id BIGINT UNSIGNED NOT NULL,
  ingredient_id BIGINT UNSIGNED NOT NULL,
  quantity DECIMAL(12,3) NOT NULL,
  PRIMARY KEY (addon_id, ingredient_id),
  CONSTRAINT fk_addon_recipe_addon FOREIGN KEY (addon_id) REFERENCES addons(id) ON DELETE CASCADE,
  CONSTRAINT fk_addon_recipe_ingredient FOREIGN KEY (ingredient_id) REFERENCES ingredients(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS promos (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(40) NOT NULL UNIQUE,
  discount_type ENUM('fixed','percent') NOT NULL,
  discount_value DECIMAL(10,2) NOT NULL,
  minimum_order DECIMAL(10,2) NOT NULL DEFAULT 0,
  max_uses INT UNSIGNED NOT NULL DEFAULT 100,
  max_uses_per_user INT UNSIGNED NOT NULL DEFAULT 1,
  active TINYINT(1) NOT NULL DEFAULT 1,
  starts_at DATETIME NULL,
  ends_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dining_tables (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  label VARCHAR(40) NOT NULL UNIQUE,
  code CHAR(32) NOT NULL UNIQUE,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS table_sessions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  table_id INT UNSIGNED NOT NULL,
  opened_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  closed_at DATETIME NULL,
  closed_by BIGINT UNSIGNED NULL,
  CONSTRAINT fk_table_session_table FOREIGN KEY (table_id) REFERENCES dining_tables(id),
  CONSTRAINT fk_table_session_closer FOREIGN KEY (closed_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_table_sessions_open (table_id, closed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS orders (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_number VARCHAR(24) NOT NULL UNIQUE,
  user_id BIGINT UNSIGNED NULL,
  created_by BIGINT UNSIGNED NULL,
  rider_id BIGINT UNSIGNED NULL,
  table_session_id BIGINT UNSIGNED NULL,
  guest_token_hash CHAR(64) NULL,
  order_type ENUM('delivery','takeout','dine_in') NOT NULL,
  status ENUM('pending','confirmed','preparing','ready','out_for_delivery','completed','cancelled') NOT NULL DEFAULT 'pending',
  payment_method ENUM('cod','sandbox','online') NOT NULL DEFAULT 'cod',
  payment_status ENUM('unpaid','paid','refunded') NOT NULL DEFAULT 'unpaid',
  payment_reference VARCHAR(64) NULL,
  paid_via VARCHAR(20) NULL,
  paid_at DATETIME NULL,
  counter_reference VARCHAR(40) NULL,
  subtotal DECIMAL(10,2) NOT NULL,
  discount DECIMAL(10,2) NOT NULL DEFAULT 0,
  delivery_fee DECIMAL(10,2) NOT NULL DEFAULT 0,
  total DECIMAL(10,2) NOT NULL,
  promo_code VARCHAR(40) NULL,
  customer_name VARCHAR(120) NOT NULL,
  customer_phone VARCHAR(32) NOT NULL,
  delivery_address VARCHAR(500) NULL,
  delivery_lat DECIMAL(10,7) NULL,
  delivery_lng DECIMAL(10,7) NULL,
  delivery_distance_km DECIMAL(7,2) NULL,
  delivery_route_json TEXT NULL,
  notes VARCHAR(500) NULL,
  confirmed_at DATETIME NULL,
  kitchen_ticket_printed_at DATETIME NULL,
  completed_at DATETIME NULL,
  cancelled_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_order_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_order_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_order_rider FOREIGN KEY (rider_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_order_table_session FOREIGN KEY (table_session_id) REFERENCES table_sessions(id) ON DELETE SET NULL,
  INDEX idx_orders_table_session (table_session_id),
  INDEX idx_orders_status_created (status, created_at),
  INDEX idx_orders_user_created (user_id, created_at),
  INDEX idx_orders_promo_user (promo_code, user_id),
  INDEX idx_orders_payment_reference (payment_reference)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  menu_item_id BIGINT UNSIGNED NULL,
  item_name VARCHAR(120) NOT NULL,
  quantity SMALLINT UNSIGNED NOT NULL,
  unit_price DECIMAL(10,2) NOT NULL,
  line_total DECIMAL(10,2) NOT NULL,
  options_json JSON NULL,
  CONSTRAINT fk_order_item_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
  CONSTRAINT fk_order_item_menu FOREIGN KEY (menu_item_id) REFERENCES menu_items(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_status_history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  status VARCHAR(32) NOT NULL,
  changed_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_history_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
  CONSTRAINT fk_history_user FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ingredient_id BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NULL,
  user_id BIGINT UNSIGNED NULL,
  action ENUM('stock_in','deduction','restock','wastage','adjustment') NOT NULL,
  quantity DECIMAL(12,3) NOT NULL,
  note VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_inventory_ingredient FOREIGN KEY (ingredient_id) REFERENCES ingredients(id),
  CONSTRAINT fk_inventory_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL,
  CONSTRAINT fk_inventory_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_inventory_order_action (order_id, action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS delivery_proofs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL UNIQUE,
  rider_id BIGINT UNSIGNED NOT NULL,
  image_path VARCHAR(500) NOT NULL,
  cod_remitted_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- Proof follows its order. The rider link stays RESTRICT on purpose: it records who handled the cash,
  -- so riders are deactivated, never deleted, while they have delivery records.
  CONSTRAINT fk_proof_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
  CONSTRAINT fk_proof_rider FOREIGN KEY (rider_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS activity_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NULL,
  action VARCHAR(120) NOT NULL,
  entity_type VARCHAR(80) NOT NULL,
  entity_id BIGINT UNSIGNED NULL,
  details_json JSON NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_activity_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_activity_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Time in / time out for staff and riders (clock_out_at is NULL while the shift is open).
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

-- Customer ratings: one per completed order (1-5 stars and an optional comment).
CREATE TABLE IF NOT EXISTS order_ratings (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NULL,
  rating TINYINT UNSIGNED NOT NULL,
  comment VARCHAR(500) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_rating_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
  CONSTRAINT fk_rating_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT chk_rating_range CHECK (rating BETWEEN 1 AND 5),
  UNIQUE KEY uq_rating_order (order_id),
  INDEX idx_rating_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO store_settings (id) VALUES (1) ON DUPLICATE KEY UPDATE id = VALUES(id);

CREATE TABLE IF NOT EXISTS ai_suggestions (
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

-- Seed menu/catalog data only. User accounts are not seeded here for security.
-- Create an administrator with: php database/create_admin.php

INSERT INTO categories (name,slug,sort_order) VALUES
('Sizzling & Silog','sizzling-silog',1),('Chicken & Pork Bowls','chicken-pork',2),
('Spicy Specials','spicy-specials',3),('Add-ons & Drinks','addons-drinks',4)
ON DUPLICATE KEY UPDATE name=VALUES(name);

INSERT INTO menu_items (category_id,name,slug,description,image_url,price,is_featured)
SELECT c.id, x.name, x.slug, x.description, x.image_url, x.price, x.featured
FROM (
 SELECT 'Tapsilog Supreme' name,'tapsilog-supreme' slug,'Tender beef tapa, garlic rice and a golden egg.' description,'https://images.unsplash.com/photo-1626082927389-6cd097cdc6ec?auto=format&fit=crop&w=900&q=85' image_url,189.00 price,1 featured
 UNION ALL SELECT 'Chicken Inasal Bowl','chicken-inasal','Smoky grilled chicken, atchara and fragrant rice.','https://images.unsplash.com/photo-1604908176997-125f25cc6f3d?auto=format&fit=crop&w=900&q=85',169.00,1
 UNION ALL SELECT 'Crispy Porksilog','crispy-porksilog','Crispy pork belly with garlic rice and egg.','https://images.unsplash.com/photo-1544025162-d76694265947?auto=format&fit=crop&w=900&q=85',199.00,1
 UNION ALL SELECT 'Bicol Express Bowl','bicol-express','Creamy coconut pork with a lively chili kick.','https://images.unsplash.com/photo-1512058564366-18510be2db19?auto=format&fit=crop&w=900&q=85',179.00,0
) x CROSS JOIN categories c
WHERE c.slug = CASE WHEN x.slug='bicol-express' THEN 'spicy-specials' WHEN x.slug='chicken-inasal' OR x.slug='crispy-porksilog' THEN 'chicken-pork' ELSE 'sizzling-silog' END
ON DUPLICATE KEY UPDATE name=VALUES(name);

INSERT INTO menu_items (category_id,name,slug,description,image_url,price,is_featured)
SELECT id,'Iced Tea','iced-tea','Chilled house iced tea, a bright and refreshing side.','https://images.unsplash.com/photo-1556679343-c7306c1976bc?auto=format&fit=crop&w=900&q=85',49.00,0
FROM categories WHERE slug='addons-drinks'
ON DUPLICATE KEY UPDATE name=VALUES(name);

-- More dishes and drinks (2026-12-18).
INSERT INTO menu_items (category_id,name,slug,description,image_url,price,is_featured)
SELECT c.id, x.name, x.slug, x.description, x.image_url, x.price, 0
FROM (
 SELECT 'Steak & Fries Platter' name,'steak-fries-platter' slug,'Pan-seared beef steak with crisp fries and gravy.' description,'https://images.unsplash.com/photo-1600891964092-4316c288032e?auto=format&fit=crop&w=900&q=85' image_url,229.00 price,'sizzling-silog' category
 UNION ALL SELECT 'Crispy Fried Chicken Rice','fried-chicken-rice','Golden fried chicken with steamed rice and gravy.','https://images.unsplash.com/photo-1569058242253-92a9c755a0ec?auto=format&fit=crop&w=900&q=85',159.00,'chicken-pork'
 UNION ALL SELECT 'Pork BBQ Skewers','pork-bbq-skewers','Sweet grilled pork barbecue on sticks, with rice and atchara.','https://images.unsplash.com/photo-1555939594-58d7cb561ad1?auto=format&fit=crop&w=900&q=85',169.00,'chicken-pork'
 UNION ALL SELECT 'Sweet & Sour Pork Bowl','sweet-sour-pork','Crispy pork in a tangy pineapple sauce over rice.','https://images.unsplash.com/photo-1525755662778-989d0524087e?auto=format&fit=crop&w=900&q=85',169.00,'chicken-pork'
 UNION ALL SELECT 'Adobo Fried Rice','adobo-fried-rice','Garlicky fried rice with flaked pork adobo and a fried egg.','https://images.unsplash.com/photo-1603133872878-684f208fb84b?auto=format&fit=crop&w=900&q=85',149.00,'chicken-pork'
 UNION ALL SELECT 'Pancit Canton','pancit-canton','Stir-fried egg noodles with chicken and vegetables.','https://images.unsplash.com/photo-1585032226651-759b368d7246?auto=format&fit=crop&w=900&q=85',139.00,'chicken-pork'
 UNION ALL SELECT 'Spicy Glazed Wings','spicy-glazed-wings','Sticky chili-garlic chicken wings with rice.','https://images.unsplash.com/photo-1567620832903-9fc6debc209f?auto=format&fit=crop&w=900&q=85',189.00,'spicy-specials'
 UNION ALL SELECT 'Ginataang Salmon','ginataang-salmon','Salmon simmered in spiced coconut milk with chili, over rice.','https://images.unsplash.com/photo-1574484284002-952d92456975?auto=format&fit=crop&w=900&q=85',249.00,'spicy-specials'
 UNION ALL SELECT 'Calamansi Juice','calamansi-juice','Freshly squeezed calamansi over ice.','https://images.unsplash.com/photo-1621263764928-df1444c5e859?auto=format&fit=crop&w=900&q=85',59.00,'addons-drinks'
 UNION ALL SELECT 'Berry Shake','berry-shake','Thick mixed-berry shake.','https://images.unsplash.com/photo-1553530666-ba11a7da3888?auto=format&fit=crop&w=900&q=85',99.00,'addons-drinks'
) x JOIN categories c ON c.slug = x.category
ON DUPLICATE KEY UPDATE name=VALUES(name);

INSERT INTO addons (name,price) VALUES ('Extra Garlic Rice',25.00),('Fried Egg',20.00),('Iced Tea',35.00),('Extra Chili Oil',10.00)
ON DUPLICATE KEY UPDATE price=VALUES(price);
INSERT INTO ingredients (name,unit,quantity,low_stock_threshold) VALUES
('Rice','grams',25000,5000),('Chicken','grams',10000,2000),('Pork','grams',8000,1500),
('Beef','grams',5000,1000),('Egg','pcs',80,20),('Packaging','pcs',100,20),('Cooking Oil','ml',8000,1500),('Bottled Drink','pcs',60,15),
('Potatoes','grams',6000,1000),('Vegetables','grams',6000,1000),('Noodles','grams',5000,1000),('Salmon','grams',4000,800),
('Calamansi','pcs',300,50),('Berries','grams',3000,500)
ON DUPLICATE KEY UPDATE name=VALUES(name);

INSERT INTO recipes (menu_item_id,ingredient_id,quantity)
SELECT m.id,i.id,r.qty FROM (
 SELECT 'tapsilog-supreme' slug,'Rice' ingredient,250 qty UNION ALL SELECT 'tapsilog-supreme','Beef',130 UNION ALL SELECT 'tapsilog-supreme','Egg',1 UNION ALL SELECT 'tapsilog-supreme','Packaging',1
 UNION ALL SELECT 'chicken-inasal','Rice',250 UNION ALL SELECT 'chicken-inasal','Chicken',180 UNION ALL SELECT 'chicken-inasal','Packaging',1
 UNION ALL SELECT 'crispy-porksilog','Rice',250 UNION ALL SELECT 'crispy-porksilog','Pork',160 UNION ALL SELECT 'crispy-porksilog','Egg',1 UNION ALL SELECT 'crispy-porksilog','Packaging',1
 UNION ALL SELECT 'bicol-express','Rice',250 UNION ALL SELECT 'bicol-express','Pork',150 UNION ALL SELECT 'bicol-express','Packaging',1
 UNION ALL SELECT 'iced-tea','Bottled Drink',1 UNION ALL SELECT 'iced-tea','Packaging',1
 UNION ALL SELECT 'steak-fries-platter','Beef',200 UNION ALL SELECT 'steak-fries-platter','Potatoes',150 UNION ALL SELECT 'steak-fries-platter','Packaging',1
 UNION ALL SELECT 'fried-chicken-rice','Rice',250 UNION ALL SELECT 'fried-chicken-rice','Chicken',200 UNION ALL SELECT 'fried-chicken-rice','Cooking Oil',40 UNION ALL SELECT 'fried-chicken-rice','Packaging',1
 UNION ALL SELECT 'pork-bbq-skewers','Rice',250 UNION ALL SELECT 'pork-bbq-skewers','Pork',180 UNION ALL SELECT 'pork-bbq-skewers','Packaging',1
 UNION ALL SELECT 'sweet-sour-pork','Rice',250 UNION ALL SELECT 'sweet-sour-pork','Pork',150 UNION ALL SELECT 'sweet-sour-pork','Vegetables',60 UNION ALL SELECT 'sweet-sour-pork','Packaging',1
 UNION ALL SELECT 'adobo-fried-rice','Rice',300 UNION ALL SELECT 'adobo-fried-rice','Pork',100 UNION ALL SELECT 'adobo-fried-rice','Egg',1 UNION ALL SELECT 'adobo-fried-rice','Packaging',1
 UNION ALL SELECT 'pancit-canton','Noodles',180 UNION ALL SELECT 'pancit-canton','Chicken',60 UNION ALL SELECT 'pancit-canton','Vegetables',80 UNION ALL SELECT 'pancit-canton','Packaging',1
 UNION ALL SELECT 'spicy-glazed-wings','Rice',250 UNION ALL SELECT 'spicy-glazed-wings','Chicken',220 UNION ALL SELECT 'spicy-glazed-wings','Cooking Oil',40 UNION ALL SELECT 'spicy-glazed-wings','Packaging',1
 UNION ALL SELECT 'ginataang-salmon','Rice',250 UNION ALL SELECT 'ginataang-salmon','Salmon',160 UNION ALL SELECT 'ginataang-salmon','Packaging',1
 UNION ALL SELECT 'calamansi-juice','Calamansi',6 UNION ALL SELECT 'calamansi-juice','Packaging',1
 UNION ALL SELECT 'berry-shake','Berries',120 UNION ALL SELECT 'berry-shake','Packaging',1
) r JOIN menu_items m ON m.slug=r.slug JOIN ingredients i ON i.name=r.ingredient
ON DUPLICATE KEY UPDATE quantity=VALUES(quantity);

INSERT INTO addon_recipes (addon_id,ingredient_id,quantity)
SELECT a.id,i.id,r.qty FROM (
 SELECT 'Extra Garlic Rice' addon,'Rice' ingredient,150 qty
 UNION ALL SELECT 'Fried Egg','Egg',1
 UNION ALL SELECT 'Iced Tea','Bottled Drink',1
 UNION ALL SELECT 'Extra Chili Oil','Cooking Oil',10
) r JOIN addons a ON a.name=r.addon JOIN ingredients i ON i.name=r.ingredient
ON DUPLICATE KEY UPDATE quantity=VALUES(quantity);

INSERT INTO promos (code,discount_type,discount_value,minimum_order,active)
VALUES ('RICE10','percent',10.00,200.00,1)
ON DUPLICATE KEY UPDATE discount_value=VALUES(discount_value),minimum_order=VALUES(minimum_order),active=VALUES(active);

SET FOREIGN_KEY_CHECKS=1;
