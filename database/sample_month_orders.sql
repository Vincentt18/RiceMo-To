-- Rice Mo'To: about one month of SAMPLE orders, for testing reports, the dashboard and rider cash
-- on a LOCAL database only. Never run this on the live site.
--
-- What it makes, for the last 30 days and today up to an hour ago (lunch and dinner peaks, busier weekends):
--   * POS sales paid in cash or by GCash (with a reference number), takeout and dine-in
--   * customer deliveries paid in cash to a rider (most cash already handed over; some from the
--     last two days still with the rider)
--   * online orders paid through PayMongo (GCash, Maya or card)
--   * a few cancelled orders, some add-ons (Fried Egg), spice choices and customer ratings
-- Every order is finished (completed or cancelled), so the kitchen board stays empty.
-- Stock is not deducted. Ingredients without a cost get sample costs (for profit per dish).
-- Sample orders have the note 'Sample order'; sample people have
-- emails ending in @sample.test and no password, so nobody can sign in as them.
--
-- Running it again replaces the earlier sample orders. To remove them, run the block at the end.
--
-- phpMyAdmin: click the rice_moto database, open the SQL tab, paste everything and click Go.
-- Command line: C:\xampp\mysql\bin\mysql.exe -u root -p rice_moto < database\sample_month_orders.sql

-- The sample people.
INSERT INTO users (name, email, phone, role, staff_position, is_active, email_verified_at) VALUES
  ('Ana Santos (sample)', 'ana@sample.test', '09171234501', 'customer', 'all', 1, NOW()),
  ('Ben Reyes (sample)', 'ben@sample.test', '09171234502', 'customer', 'all', 1, NOW()),
  ('Carla Mendoza (sample)', 'carla@sample.test', '09171234503', 'customer', 'all', 1, NOW()),
  ('Dino Garcia (sample)', 'dino@sample.test', '09171234504', 'customer', 'all', 1, NOW()),
  ('Ella Cruz (sample)', 'ella@sample.test', '09171234505', 'customer', 'all', 1, NOW()),
  ('Rico Rider (sample)', 'rico@sample.test', '09171234510', 'rider', 'all', 1, NOW()),
  ('Cora Cashier (sample)', 'cora@sample.test', '09171234520', 'staff', 'cashier', 1, NOW())
ON DUPLICATE KEY UPDATE name = VALUES(name);

-- Sample ingredient costs (pesos per gram, ml or piece; e.g. rice at ₱55 a kilo = 0.055), so the
-- reports can show profit per dish. Only where no cost is set yet: real costs are never replaced.
UPDATE ingredients SET cost_per_unit = CASE name
    WHEN 'Rice' THEN 0.055 WHEN 'Chicken' THEN 0.22 WHEN 'Pork' THEN 0.30 WHEN 'Beef' THEN 0.45
    WHEN 'Egg' THEN 8 WHEN 'Packaging' THEN 6 WHEN 'Cooking Oil' THEN 0.12 WHEN 'Bottled Drink' THEN 15
    WHEN 'Potatoes' THEN 0.08 WHEN 'Vegetables' THEN 0.08 WHEN 'Noodles' THEN 0.12 WHEN 'Salmon' THEN 0.90
    WHEN 'Calamansi' THEN 1.50 WHEN 'Berries' THEN 0.60 END
WHERE cost_per_unit IS NULL
  AND name IN ('Rice','Chicken','Pork','Beef','Egg','Packaging','Cooking Oil','Bottled Drink','Potatoes','Vegetables','Noodles','Salmon','Calamansi','Berries');

-- Replace earlier sample orders (items, history, delivery proofs and ratings go with them).
DELETE FROM orders WHERE notes = 'Sample order';

DROP PROCEDURE IF EXISTS rm_sample_month;
DELIMITER //
CREATE PROCEDURE rm_sample_month()
BEGIN
  DECLARE d INT DEFAULT 30;
  DECLARE n INT;
  DECLARE i INT;
  DECLARE j INT;
  DECLARE line_count INT;
  DECLARE t DATETIME;
  DECLARE done_at DATETIME;
  DECLARE r DOUBLE;
  DECLARE kind VARCHAR(20);
  DECLARE oid BIGINT;
  DECLARE sub DECIMAL(10,2);
  DECLARE fee DECIMAL(10,2);
  DECLARE km DECIMAL(7,2);
  DECLARE mid BIGINT;
  DECLARE mname VARCHAR(120);
  DECLARE mslug VARCHAR(120);
  DECLARE mprice DECIMAL(10,2);
  DECLARE unit DECIMAL(10,2);
  DECLARE qty INT;
  DECLARE opts TEXT;
  DECLARE cust BIGINT;
  DECLARE cust_name VARCHAR(120);
  DECLARE cust_phone VARCHAR(32);
  DECLARE rider BIGINT;
  DECLARE cashier BIGINT;
  DECLARE egg_id BIGINT DEFAULT NULL;
  DECLARE egg_price DECIMAL(10,2) DEFAULT 0;
  DECLARE store_lat DECIMAL(10,7);
  DECLARE store_lng DECIMAL(10,7);
  DECLARE base_fee DECIMAL(10,2);
  DECLARE per_km DECIMAL(10,2);

  SELECT id INTO rider FROM users WHERE email = 'rico@sample.test';
  SELECT id INTO cashier FROM users WHERE email = 'cora@sample.test';
  SELECT id, price INTO egg_id, egg_price FROM addons WHERE name = 'Fried Egg' LIMIT 1;
  SELECT latitude, longitude, base_delivery_fee, per_km_rate INTO store_lat, store_lng, base_fee, per_km
    FROM store_settings WHERE id = 1;

  WHILE d >= 0 DO
    SET n = 12 + FLOOR(RAND() * 12) + IF(DAYOFWEEK(CURDATE() - INTERVAL d DAY) IN (1, 6, 7), 8, 0);
    SET i = 0;
    WHILE i < n DO
      SET i = i + 1;
      -- Lunch (11-13), dinner (17-20) or any time 9-21.
      SET r = RAND();
      SET t = CURDATE() - INTERVAL d DAY
        + INTERVAL (CASE WHEN r < 0.4 THEN 11 + FLOOR(RAND() * 3) WHEN r < 0.8 THEN 17 + FLOOR(RAND() * 4) ELSE 9 + FLOOR(RAND() * 13) END) HOUR
        + INTERVAL FLOOR(RAND() * 60) MINUTE + INTERVAL FLOOR(RAND() * 60) SECOND;
      IF t <= NOW() - INTERVAL 1 HOUR THEN
        SET r = RAND();
        SET kind = CASE
          WHEN r < 0.38 THEN 'pos_cash'
          WHEN r < 0.53 THEN 'pos_gcash'
          WHEN r < 0.75 THEN 'delivery'
          WHEN r < 0.94 THEN 'online'
          ELSE 'cancelled' END;
        SELECT id, name, phone INTO cust, cust_name, cust_phone
          FROM users WHERE role = 'customer' AND email LIKE '%@sample.test' ORDER BY RAND() LIMIT 1;
        SET km = IF(kind = 'delivery', ROUND(0.8 + RAND() * 5.5, 2), NULL);
        SET fee = IF(kind = 'delivery', ROUND(base_fee + per_km * km, 2), 0);
        SET done_at = t + INTERVAL (IF(kind = 'delivery', 35, 12) + FLOOR(RAND() * 20)) MINUTE;

        INSERT INTO orders (
          order_number, user_id, created_by, rider_id, order_type, status, payment_method, payment_status,
          payment_reference, paid_via, paid_at, counter_reference, subtotal, delivery_fee, total,
          customer_name, customer_phone, delivery_address, delivery_lat, delivery_lng, delivery_distance_km,
          notes, confirmed_at, completed_at, cancelled_at, created_at
        ) VALUES (
          CONCAT('RM', DATE_FORMAT(t, '%y%m%d'), LPAD(HEX(FLOOR(RAND() * 16777215)), 6, '0')),
          IF(kind IN ('pos_cash', 'pos_gcash'), NULL, cust),
          IF(kind IN ('pos_cash', 'pos_gcash'), cashier, NULL),
          IF(kind = 'delivery', rider, NULL),
          CASE WHEN kind = 'delivery' THEN 'delivery' WHEN kind IN ('pos_cash', 'pos_gcash') AND RAND() < 0.5 THEN 'dine_in' ELSE 'takeout' END,
          IF(kind = 'cancelled', 'cancelled', 'completed'),
          IF(kind = 'online', 'online', 'cod'),
          IF(kind = 'cancelled', 'unpaid', 'paid'),
          IF(kind = 'online', CONCAT('cs_sample_', LOWER(HEX(FLOOR(RAND() * 4294967295)))), NULL),
          CASE kind WHEN 'pos_cash' THEN 'cash' WHEN 'pos_gcash' THEN 'gcash'
            WHEN 'online' THEN ELT(1 + FLOOR(RAND() * 3), 'gcash', 'paymaya', 'card') ELSE NULL END,
          CASE WHEN kind IN ('pos_cash', 'pos_gcash', 'online') THEN t WHEN kind = 'delivery' THEN done_at ELSE NULL END,
          IF(kind = 'pos_gcash' AND RAND() < 0.85, CONCAT('10', LPAD(FLOOR(RAND() * 100000000), 11, '0')), NULL),
          0, fee, 0,
          IF(kind IN ('pos_cash', 'pos_gcash'), 'Walk-in customer', cust_name),
          IF(kind IN ('pos_cash', 'pos_gcash'), '', cust_phone),
          IF(kind = 'delivery', CONCAT(FLOOR(1 + RAND() * 300), ' Sample St., Lemery, Batangas'), NULL),
          IF(kind = 'delivery', store_lat + (RAND() - 0.5) * 0.06, NULL),
          IF(kind = 'delivery', store_lng + (RAND() - 0.5) * 0.06, NULL),
          km,
          'Sample order',
          IF(kind = 'cancelled', NULL, t + INTERVAL 1 MINUTE),
          IF(kind = 'cancelled', NULL, done_at),
          IF(kind = 'cancelled', t + INTERVAL 6 MINUTE, NULL),
          t
        );
        SET oid = LAST_INSERT_ID();

        -- One to three dishes, some with a Fried Egg or a spice choice.
        SET line_count = 1 + FLOOR(RAND() * 3);
        SET j = 0;
        SET sub = 0;
        WHILE j < line_count DO
          SET j = j + 1;
          SELECT id, name, slug, price INTO mid, mname, mslug, mprice FROM menu_items ORDER BY RAND() LIMIT 1;
          SET qty = 1 + FLOOR(RAND() * 2) + IF(RAND() < 0.08, 2, 0);
          SET unit = mprice;
          SET opts = '[]';
          IF mslug NOT IN ('iced-tea', 'calamansi-juice', 'berry-shake') THEN
            IF egg_id IS NOT NULL AND RAND() < 0.3 THEN
              SET unit = mprice + egg_price;
              SET opts = JSON_ARRAY(JSON_OBJECT('addon_id', egg_id, 'name', 'Fried Egg', 'price', CAST(egg_price AS CHAR)));
            END IF;
            IF RAND() < 0.2 THEN
              SET opts = JSON_ARRAY_APPEND(opts, '$', JSON_OBJECT('spice', IF(RAND() < 0.5, 'mild', 'extra-hot')));
            END IF;
          END IF;
          INSERT INTO order_items (order_id, menu_item_id, item_name, quantity, unit_price, line_total, options_json)
            VALUES (oid, mid, mname, qty, unit, unit * qty, opts);
          SET sub = sub + unit * qty;
        END WHILE;
        UPDATE orders SET subtotal = sub, total = sub + fee WHERE id = oid;

        -- Status history, as the kitchen board would record it.
        INSERT INTO order_status_history (order_id, status, changed_by, created_at) VALUES (oid, 'pending', NULL, t);
        IF kind = 'cancelled' THEN
          INSERT INTO order_status_history (order_id, status, changed_by, created_at) VALUES (oid, 'cancelled', cashier, t + INTERVAL 6 MINUTE);
        ELSE
          INSERT INTO order_status_history (order_id, status, changed_by, created_at) VALUES
            (oid, 'confirmed', cashier, t + INTERVAL 1 MINUTE),
            (oid, 'preparing', cashier, t + INTERVAL 3 MINUTE),
            (oid, 'ready', cashier, t + INTERVAL 11 MINUTE);
          IF kind = 'delivery' THEN
            INSERT INTO order_status_history (order_id, status, changed_by, created_at) VALUES
              (oid, 'out_for_delivery', cashier, t + INTERVAL 14 MINUTE),
              (oid, 'completed', rider, done_at);
            -- Cash handed over by the end of the day, except some from the last two days.
            INSERT INTO delivery_proofs (order_id, rider_id, image_path, cod_remitted_at, created_at)
              VALUES (oid, rider, '', IF(d <= 1 AND RAND() < 0.6, NULL, done_at + INTERVAL 3 HOUR), done_at);
          ELSE
            INSERT INTO order_status_history (order_id, status, changed_by, created_at) VALUES (oid, 'completed', cashier, done_at);
          END IF;
          -- Some customers rate their order.
          IF kind IN ('delivery', 'online') AND RAND() < 0.35 THEN
            INSERT INTO order_ratings (order_id, user_id, rating, comment, created_at)
              VALUES (oid, cust, ELT(1 + FLOOR(RAND() * 6), 5, 5, 4, 5, 4, 3),
                      ELT(1 + FLOOR(RAND() * 5), 'Masarap!', 'Fast delivery', NULL, 'Generous serving', NULL),
                      done_at + INTERVAL 30 MINUTE);
          END IF;
        END IF;
      END IF;
    END WHILE;
    SET d = d - 1;
  END WHILE;
END//
DELIMITER ;

CALL rm_sample_month();
DROP PROCEDURE rm_sample_month;

-- What was made.
SELECT DATE(MIN(created_at)) AS first_day, DATE(MAX(created_at)) AS last_day, COUNT(*) AS orders,
       SUM(payment_status = 'paid' AND status <> 'cancelled') AS paid_orders,
       SUM(IF(payment_status = 'paid' AND status <> 'cancelled', total, 0)) AS sales
FROM orders WHERE notes = 'Sample order';

-- To REMOVE the sample data, run these two lines on their own:
-- DELETE FROM orders WHERE notes = 'Sample order';
-- DELETE FROM users WHERE email LIKE '%@sample.test';
