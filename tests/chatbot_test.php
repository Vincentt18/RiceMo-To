<?php
declare(strict_types=1);

// Run: C:\xampp\php\php.exe tests\chatbot_test.php
// The chat assistant: intent matching (English, Tagalog, typos), FAQ answers, menu lookups and order status.
require_once __DIR__ . '/../src/services/Money.php';
require_once __DIR__ . '/../src/includes/store_hours.php';
require_once __DIR__ . '/../src/includes/faq.php';
require_once __DIR__ . '/../src/services/ChatbotService.php';
date_default_timezone_set('Asia/Manila');

$assertContains = static function (string $needle, string $haystack, string $message): void {
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': expected "' . $needle . '" in "' . $haystack . '"');
    }
};

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE store_settings (id INTEGER PRIMARY KEY, store_name TEXT, is_open INTEGER, address TEXT, contact_phone TEXT, contact_email TEXT,
    business_hours TEXT, open_time TEXT, close_time TEXT, max_delivery_km TEXT, base_delivery_fee TEXT, per_km_rate TEXT)");
$pdo->exec("INSERT INTO store_settings VALUES (1, 'Rice Mo''To', 1, 'Lemery, Batangas', '0917 000 0000', 'hello@example.com', 'Daily · 10:00 AM – 10:00 PM', '00:00:00', '23:59:59', '15.00', '39.00', '12.00')");
$pdo->exec('CREATE TABLE menu_items (id INTEGER PRIMARY KEY, name TEXT, price TEXT, description TEXT, is_available INTEGER, is_featured INTEGER, sold_out_until TEXT)');
$pdo->exec("INSERT INTO menu_items VALUES (1, 'Tapsilog Supreme', '129.00', 'Beef tapa, garlic rice and egg.', 1, 1, NULL), (2, 'Crispy Porksilog', '119.00', '', 1, 0, '2000-01-01 00:00:00'), (3, 'Hidden Dish', '99.00', '', 0, 0, NULL), (4, 'Sinigang Bowl', '149.00', '', 1, 0, '" . date('Y-m-d H:i:s', time() + 3600) . "')");
$pdo->exec('CREATE TABLE recipes (menu_item_id INTEGER, ingredient_id INTEGER, quantity REAL)');
$pdo->exec('CREATE TABLE ingredients (id INTEGER PRIMARY KEY, quantity REAL, low_stock_threshold REAL)');
$pdo->exec('CREATE TABLE order_items (order_id INTEGER, menu_item_id INTEGER, quantity INTEGER)');
$pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, order_number TEXT, user_id INTEGER, status TEXT, order_type TEXT, created_at TEXT)');
$pdo->exec("INSERT INTO orders VALUES (1, 'RM261201AAAAAA', 7, 'completed', 'delivery', '2026-12-01 10:00:00'), (2, 'RM261209BBBBBB', 7, 'out_for_delivery', 'delivery', '2026-12-09 12:00:00')");

$bot = new ChatbotService($pdo);
$ask = static fn(string $message, ?int $userId = null): string => $bot->answer($message, $userId)['reply'];

// Order tracking
$assertContains('sign in', $ask('Where is my order?'), 'Guests must sign in to track');
$assertContains('RM261209BBBBBB', $ask('where is my order', 7), 'Latest order without a number');
$assertContains('on the way', $ask('nasaan na order ko?', 7), 'Tagalog tracking question');
$assertContains('has been completed', $ask('status of rm261201aaaaaa', 7), 'Order number in lower case');
$assertContains('could not find', $ask('RM261201AAAAAA', 8), 'Another customer’s order is not shown');
$assertContains('don’t have any orders', $ask('track my order', 9), 'No orders yet');

// Live data
$assertContains('₱39', $ask('How much is delivery?'), 'Delivery rates');
$assertContains('₱39', $ask('magkano ang delivery fee'), 'Delivery rates in Taglish');
$assertContains('Hours:', $ask('Are you open now?'), 'Store hours');
$assertContains('Hours:', $ask('anong oras kayo bukas'), 'Store hours in Tagalog');
$assertContains('0917 000 0000', $ask('What is your phone number?'), 'Contact details');
$assertContains('cash', $ask('Can I pay with GCash?'), 'Payment without online payments set up');

// Menu lookups, including a typo; unavailable dishes are never offered
$assertContains('₱129', $ask('how much is tapsilog?'), 'Price of a dish');
$assertContains('Crispy Porksilog', $ask('magkano porksilg'), 'Dish name with a typo');
$assertContains('dishes and drinks', $ask('what is on the menu'), 'Menu overview counts available items only');
if (str_contains($ask('do you have hidden dish'), '₱99')) throw new RuntimeException('Unavailable dish was offered');
// Marked sold out by the kitchen: the dish is named as sold out and left out of best sellers. Porksilog's mark has passed.
$assertContains('sold out', $ask('magkano sinigang?'), 'Sold-out dish');
if (str_contains($ask('how much is sinigang'), '₱149')) throw new RuntimeException('Sold-out dish was offered');
if (str_contains($ask('best sellers'), 'Sinigang')) throw new RuntimeException('Sold-out dish listed as a best seller');
$assertContains('₱119', $ask('how much is porksilog'), 'An expired sold-out mark is ignored');

// FAQ answers (from src/includes/faq.php)
$assertContains('pending', $ask('Can I cancel my order?'), 'Cancel FAQ');
$assertContains('takeout', $ask('pwede ba pickup or dine in'), 'Pickup FAQ');
$assertContains('Any email address', $ask('can I register with yahoo email'), 'Account email FAQ');

// Small talk and fallback; every answer offers follow-up suggestions
$assertContains('assistant', $ask('hello po'), 'Greeting');
$assertContains('welcome', $ask('salamat!'), 'Thanks');
$assertContains('didn’t catch', $ask('zxqv blorp'), 'Fallback');
if (count($bot->answer('zxqv')['suggestions']) < 1) throw new RuntimeException('Suggestions missing');

echo "Chatbot tests passed.\n";
