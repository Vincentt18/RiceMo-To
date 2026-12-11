USE rice_moto;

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

INSERT INTO addons (name,price) VALUES ('Extra Garlic Rice',25.00),('Fried Egg',20.00),('Iced Tea',35.00),('Extra Chili Oil',10.00)
ON DUPLICATE KEY UPDATE price=VALUES(price);
INSERT INTO ingredients (name,unit,quantity,low_stock_threshold) VALUES
('Rice','grams',25000,5000),('Chicken','grams',10000,2000),('Pork','grams',8000,1500),
('Beef','grams',5000,1000),('Egg','pcs',80,20),('Packaging','pcs',100,20),('Cooking Oil','ml',8000,1500),('Bottled Drink','pcs',60,15)
ON DUPLICATE KEY UPDATE name=VALUES(name);

INSERT INTO recipes (menu_item_id,ingredient_id,quantity)
SELECT m.id,i.id,r.qty FROM (
 SELECT 'tapsilog-supreme' slug,'Rice' ingredient,250 qty UNION ALL SELECT 'tapsilog-supreme','Beef',130 UNION ALL SELECT 'tapsilog-supreme','Egg',1 UNION ALL SELECT 'tapsilog-supreme','Packaging',1
 UNION ALL SELECT 'chicken-inasal','Rice',250 UNION ALL SELECT 'chicken-inasal','Chicken',180 UNION ALL SELECT 'chicken-inasal','Packaging',1
 UNION ALL SELECT 'crispy-porksilog','Rice',250 UNION ALL SELECT 'crispy-porksilog','Pork',160 UNION ALL SELECT 'crispy-porksilog','Egg',1 UNION ALL SELECT 'crispy-porksilog','Packaging',1
 UNION ALL SELECT 'bicol-express','Rice',250 UNION ALL SELECT 'bicol-express','Pork',150 UNION ALL SELECT 'bicol-express','Packaging',1
 UNION ALL SELECT 'iced-tea','Bottled Drink',1 UNION ALL SELECT 'iced-tea','Packaging',1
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
