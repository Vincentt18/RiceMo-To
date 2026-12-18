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
