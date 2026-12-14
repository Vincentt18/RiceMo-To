<?php
declare(strict_types=1);

/**
 * The support chat assistant. No outside AI service: questions are matched against intents
 * (English plus common Tagalog/Taglish words, tolerant of small typos) and the shared FAQ
 * (src/includes/faq.php), and answers use live data: menu prices, store hours, delivery rates,
 * contact details and the signed-in customer's orders.
 *
 * Every answer is ['reply' => string, 'suggestions' => list<string>].
 */
final class ChatbotService
{
    private const DEFAULT_SUGGESTIONS = ['Track my order', 'Best sellers', 'Store hours', 'Delivery rates'];

    /** Intent => words that point to it. Multi-word phrases count extra. */
    private const INTENTS = [
        'greeting' => ['hi', 'hello', 'hey', 'good morning', 'good afternoon', 'good evening', 'kumusta', 'kamusta', 'musta', 'magandang', 'yo'],
        'thanks' => ['thanks', 'thank you', 'salamat', 'ty', 'thx'],
        'track' => ['track', 'tracking', 'status', 'where is my order', 'order ko', 'nasaan', 'asan', 'my order', 'latest order', 'last order'],
        'best' => ['best', 'popular', 'favorite', 'favourite', 'recommend', 'bestseller', 'best seller', 'masarap', 'patok', 'top'],
        'hours' => ['hours', 'hour', 'open', 'opening', 'closed', 'close', 'closing', 'bukas', 'sarado', 'oras', 'anong oras', 'what time'],
        'delivery' => ['delivery', 'deliver', 'fee', 'rate', 'rates', 'shipping', 'padala', 'hatid', 'km', 'distance'],
        'contact' => ['contact', 'phone', 'number', 'call', 'email', 'address', 'location', 'where are you', 'saan', 'located', 'tawag', 'store info'],
        'payment' => ['pay', 'payment', 'gcash', 'maya', 'paymaya', 'card', 'cash', 'cod', 'bayad', 'magbayad', 'online payment'],
        'menu' => ['menu', 'price', 'how much', 'magkano', 'presyo', 'cost', 'do you have', 'meron', 'available', 'sell'],
    ];

    /** Words that carry no meaning for matching. */
    private const STOP_WORDS = ['the', 'a', 'an', 'is', 'are', 'do', 'does', 'you', 'your', 'i', 'my', 'me', 'can', 'to', 'of', 'for', 'and', 'or', 'it', 'in', 'on', 'what', 'how', 'ba', 'po', 'ang', 'ng', 'sa', 'mga', 'na', 'ko', 'yung', 'pa', 'have', 'there', 'with', 'be', 'if', 'please', 'pls'];

    /** Words in many dish names that say nothing about which dish is meant ("Rice Mo'To" is not a dish). */
    private const GENERIC_MENU_WORDS = ['rice', 'meal', 'meals', 'combo', 'special', 'extra', 'with', 'plus', 'regular', 'large', 'small', 'moto'];

    public function __construct(private PDO $pdo) {}

    /** @return array{reply:string,suggestions:list<string>} */
    public function answer(string $message, ?int $userId = null): array
    {
        $text = self::normalize($message);
        $words = self::words($text);

        // An order number always wins: "RM261209ABC123" or "where is RM2612..."
        if (preg_match('/\b(RM[0-9A-Z]{12})\b/i', $message, $match) === 1) {
            return $this->orderStatus($userId, strtoupper($match[1]));
        }

        $scores = [];
        foreach (self::INTENTS as $intent => $keywords) {
            $scores[$intent] = self::score($text, $words, $keywords);
        }
        arsort($scores);
        $intent = (string)array_key_first($scores);
        $best = $scores[$intent];

        // A dish name beats a vague "menu" or "price" match: "magkano tapsilog?"
        $item = $this->findMenuItem($words);
        if ($item && (in_array($intent, ['menu', 'best', 'payment', 'greeting'], true) || $best < 1.0)) {
            return $this->menuItemReply($item);
        }

        $faq = $this->bestFaq($text, $words);
        // An FAQ that matches clearly better than any live-data intent answers the question.
        if ($faq && $faq['score'] >= 1.5 && $faq['score'] > $best + 0.5) {
            return self::reply(faq_answer_text($faq['html']), ['Track my order', 'Delivery rates']);
        }

        if ($best >= 1.0) {
            return match ($intent) {
                'greeting' => self::reply('Hi! I’m the Rice Mo’To assistant. I can track your order, share prices and best sellers, store hours, delivery rates and how to reach us.'),
                'thanks' => self::reply('You’re welcome! Enjoy your meal. 🍚'),
                'track' => $this->orderStatus($userId, null),
                'best' => $this->bestSellers(),
                'hours' => $this->storeHours(),
                'delivery' => $this->deliveryRates(),
                'contact' => $this->contact(),
                'payment' => $this->payment(),
                'menu' => $this->menuOverview(),
                default => $this->fallback(),
            };
        }
        if ($faq && $faq['score'] >= 1.0) {
            return self::reply(faq_answer_text($faq['html']));
        }
        return $this->fallback();
    }

    // ---- Matching -------------------------------------------------------------------------

    public static function normalize(string $message): string
    {
        $text = mb_strtolower(trim($message), 'UTF-8');
        $text = strtr($text, ['’' => "'", 'ñ' => 'n', 'é' => 'e', 'á' => 'a', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
        $text = (string)preg_replace("/[^a-z0-9' -]+/", ' ', $text);
        return trim((string)preg_replace('/\s+/', ' ', $text));
    }

    /** @return list<string> */
    public static function words(string $normalized): array
    {
        $words = [];
        foreach (explode(' ', str_replace("'", '', $normalized)) as $word) {
            if ($word !== '' && !in_array($word, self::STOP_WORDS, true)) {
                $words[] = $word;
            }
        }
        return $words;
    }

    /**
     * How well the message matches a list of keywords. A phrase found in the text scores 1.5,
     * a single word 1, a word within one typo (for words of 5+ letters) 0.6.
     *
     * @param list<string> $words
     * @param list<string> $keywords
     */
    public static function score(string $text, array $words, array $keywords): float
    {
        $score = 0.0;
        $padded = ' ' . $text . ' ';
        foreach ($keywords as $keyword) {
            if (str_contains($keyword, ' ')) {
                if (str_contains($padded, ' ' . $keyword . ' ')) $score += 1.5;
                continue;
            }
            if (in_array($keyword, $words, true)) {
                $score += 1.0;
                continue;
            }
            if (strlen($keyword) >= 5) {
                foreach ($words as $word) {
                    if (abs(strlen($word) - strlen($keyword)) <= 1 && levenshtein($word, $keyword) === 1) {
                        $score += 0.6;
                        break;
                    }
                }
            }
        }
        return $score;
    }

    /** @param list<string> $words @return array{html:string,score:float}|null */
    private function bestFaq(string $text, array $words): ?array
    {
        $best = null;
        foreach (faq_categories() as $category) {
            foreach ($category['items'] as $faq) {
                $questionWords = array_values(array_filter(self::words(self::normalize($faq['question'])), fn($w) => strlen($w) >= 4));
                $score = self::score($text, $words, $faq['keywords']) + 0.5 * self::score($text, $words, $questionWords);
                if ($best === null || $score > $best['score']) {
                    $best = ['html' => $faq['html'], 'score' => $score];
                }
            }
        }
        return $best;
    }

    /**
     * The available menu item the message names, matched by its significant words
     * ("tapsilog" finds "Tapsilog Supreme"; "porksilog" with a typo still matches).
     *
     * @param list<string> $words
     */
    private function findMenuItem(array $words): ?array
    {
        $words = array_values(array_filter($words, fn($w) => strlen($w) >= 4));
        if (!$words) return null;
        $items = $this->pdo->query('SELECT name, price, description, sold_out_until FROM menu_items WHERE is_available=1')->fetchAll();
        $best = null;
        $bestScore = 0.0;
        foreach ($items as $item) {
            $nameWords = array_values(array_filter(
                self::words(self::normalize((string)$item['name'])),
                fn($w) => strlen($w) >= 4 && !in_array($w, self::GENERIC_MENU_WORDS, true)
            ));
            if (!$nameWords) continue;
            $score = self::score(implode(' ', $words), $words, $nameWords);
            if ($score > $bestScore) {
                $best = $item;
                $bestScore = $score;
            }
        }
        if ($bestScore < 0.6 || $best === null) return null;
        // Sold out by the kitchen: still found, so the answer can say so instead of "not on the menu".
        $best['sold_out'] = $best['sold_out_until'] !== null && (string)$best['sold_out_until'] > date('Y-m-d H:i:s');
        return $best;
    }

    // ---- Answers ----------------------------------------------------------------------------

    /** @param list<string> $suggestions @return array{reply:string,suggestions:list<string>} */
    private static function reply(string $text, array $suggestions = self::DEFAULT_SUGGESTIONS): array
    {
        return ['reply' => $text, 'suggestions' => $suggestions];
    }

    private function orderStatus(?int $userId, ?string $orderNumber): array
    {
        if (!$userId) {
            return self::reply('Please sign in first so I can securely look up your order. Then ask me “Where is my order?”', ['Store hours', 'Best sellers']);
        }
        if ($orderNumber !== null) {
            $stmt = $this->pdo->prepare('SELECT order_number,status,order_type,created_at FROM orders WHERE order_number=? AND user_id=?');
            $stmt->execute([$orderNumber, $userId]);
        } else {
            $stmt = $this->pdo->prepare('SELECT order_number,status,order_type,created_at FROM orders WHERE user_id=? ORDER BY created_at DESC, id DESC LIMIT 1');
            $stmt->execute([$userId]);
        }
        $order = $stmt->fetch();
        if (!$order) {
            return $orderNumber !== null
                ? self::reply('I could not find that order on your account. Please check the number (it starts with RM).')
                : self::reply('You don’t have any orders yet. Browse the menu to place your first one!', ['Best sellers', 'Delivery rates']);
        }
        $status = self::statusSentence((string)$order['status'], (string)$order['order_type']);
        $prefix = $orderNumber !== null ? 'Order ' : 'Your latest order, ';
        $suffix = $orderNumber !== null ? '' : ',';
        return self::reply($prefix . $order['order_number'] . $suffix . ' ' . $status . ' See every update on the Track Order page.', ['Contact the store', 'Best sellers']);
    }

    public static function statusSentence(string $status, string $orderType): string
    {
        return match ($status) {
            'pending' => 'is waiting for the kitchen to confirm it. You can still cancel it from Track Order.',
            'confirmed' => 'has been confirmed by the kitchen.',
            'preparing' => 'is being prepared now.',
            'ready' => $orderType === 'delivery' ? 'is ready and waiting for a rider.' : 'is ready for you to pick up!',
            'out_for_delivery' => 'is on the way with your rider.',
            'completed' => 'has been completed. Enjoy!',
            'cancelled' => 'was cancelled.',
            default => 'is ' . str_replace('_', ' ', $status) . '.',
        };
    }

    private function bestSellers(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT m.name,m.price,COALESCE(SUM(CASE WHEN o.status='completed' THEN oi.quantity ELSE 0 END),0) AS sold
             FROM menu_items m
             LEFT JOIN order_items oi ON oi.menu_item_id=m.id
             LEFT JOIN orders o ON o.id=oi.order_id
             WHERE m.is_available=1
               AND (m.sold_out_until IS NULL OR m.sold_out_until <= ?)
               AND EXISTS (SELECT 1 FROM recipes r WHERE r.menu_item_id=m.id)
               AND NOT EXISTS (
                 SELECT 1 FROM recipes r JOIN ingredients i ON i.id=r.ingredient_id
                 WHERE r.menu_item_id=m.id
                   AND (i.quantity<r.quantity OR (i.low_stock_threshold>0 AND i.quantity<=i.low_stock_threshold))
               )
             GROUP BY m.id
             ORDER BY sold DESC,m.is_featured DESC,m.name LIMIT 3"
        );
        // The time is passed in (not NOW()) so the same query runs on SQLite in the tests.
        $stmt->execute([date('Y-m-d H:i:s')]);
        $items = $stmt->fetchAll();
        if (!$items) {
            return self::reply('Our menu is being refreshed. Please check back soon.');
        }
        return self::reply('Customer favorites: ' . implode(', ', array_map(fn($i) => $i['name'] . ' (₱' . Money::display((string)$i['price']) . ')', $items)) . '.', ['Delivery rates', 'Store hours']);
    }

    private function menuItemReply(array $item): array
    {
        if (!empty($item['sold_out'])) {
            return self::reply(
                'Sorry, ' . $item['name'] . ' is sold out for now. It will be back on the menu when we next open. Try one of our best sellers!',
                ['Best sellers', 'Store hours']
            );
        }
        $description = trim((string)($item['description'] ?? ''));
        if (mb_strlen($description) > 140) {
            $description = rtrim(mb_substr($description, 0, 137)) . '…';
        }
        return self::reply(
            'Yes! ' . $item['name'] . ' is ₱' . Money::display((string)$item['price']) . '.' . ($description !== '' ? ' ' . $description : '') . ' Add it from the menu.',
            ['Best sellers', 'Delivery rates']
        );
    }

    private function menuOverview(): array
    {
        $row = $this->pdo->query('SELECT COUNT(*) AS n, MIN(price) AS lo, MAX(price) AS hi FROM menu_items WHERE is_available=1')->fetch();
        if (!$row || (int)$row['n'] === 0) {
            return self::reply('Our menu is being refreshed. Please check back soon.');
        }
        return self::reply(
            'We have ' . (int)$row['n'] . ' dishes and drinks on the menu today, from ₱' . Money::display((string)$row['lo']) . ' to ₱' . Money::display((string)$row['hi']) . '. Ask me about a dish (for example “how much is tapsilog?”) or see the full menu on the homepage.',
            ['Best sellers', 'Delivery rates']
        );
    }

    private function storeHours(): array
    {
        $store = $this->pdo->query('SELECT is_open, open_time, close_time, business_hours FROM store_settings WHERE id=1')->fetch();
        if (!$store) {
            return self::reply('Store hours are currently unavailable. Please try again later.');
        }
        $hours = store_hours_label($store);
        if (store_is_effectively_open($store)) {
            return self::reply('We are open now and ready for your order!' . ($hours !== '' ? ' Hours: ' . $hours . '.' : ''), ['Best sellers', 'Delivery rates']);
        }
        return self::reply(store_status_text($store) . '.' . ($hours !== '' ? ' Hours: ' . $hours . '.' : ' Please check back later.'));
    }

    private function deliveryRates(): array
    {
        $settings = $this->pdo->query('SELECT base_delivery_fee,per_km_rate,max_delivery_km FROM store_settings WHERE id=1')->fetch();
        if (!$settings) {
            return self::reply('Delivery rates are currently unavailable. Please try again later.');
        }
        return self::reply(
            'Delivery starts at ₱' . Money::display((string)$settings['base_delivery_fee']) . ' plus ₱' . Money::display((string)$settings['per_km_rate'])
            . ' per km, within ' . rtrim(rtrim((string)$settings['max_delivery_km'], '0'), '.') . ' km. Use the Delivery Area & Fee Checker on the homepage for your exact fee. Pickup and dine-in have no delivery fee.',
            ['Store hours', 'Payment options']
        );
    }

    private function contact(): array
    {
        $store = $this->pdo->query('SELECT store_name, address, contact_phone, contact_email FROM store_settings WHERE id=1')->fetch();
        if (!$store) {
            return self::reply('Our contact details are in Store Info at the bottom of the homepage.');
        }
        return self::reply(
            $store['store_name'] . ' is at ' . $store['address'] . '. Call or text ' . $store['contact_phone'] . ', or email ' . $store['contact_email'] . '.',
            ['Store hours', 'Track my order']
        );
    }

    private function payment(): array
    {
        $online = function_exists('paymongo_enabled') && paymongo_enabled();
        $text = $online
            ? 'You can pay online with GCash, Maya or card at checkout (choose “Pay online”), or pay cash when your order arrives or at pickup.'
            : 'We accept cash: pay the rider when your order arrives, or at the counter for pickup and dine-in.';
        return self::reply($text, ['Delivery rates', 'Best sellers']);
    }

    private function fallback(): array
    {
        return self::reply('Sorry, I didn’t catch that. I can help with order tracking, prices and best sellers, store hours, delivery rates, payment and how to reach us. Try one of these:');
    }
}
