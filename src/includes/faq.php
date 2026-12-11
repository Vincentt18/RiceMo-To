<?php
declare(strict_types=1);

/**
 * The site's FAQ, in one place. The homepage FAQ section and the chat assistant both read it,
 * so an answer changed here changes in both.
 *
 * - html: the answer as shown on the homepage. "{track_url}" is replaced with the Track Order link.
 * - keywords: extra words (English and Tagalog/Taglish) that point the chat assistant to this answer,
 *   on top of the words in the question itself.
 *
 * @return array<string, array{label:string, items:list<array{id:string,question:string,html:string,keywords:list<string>}>}>
 */
function faq_categories(): array
{
    return [
        'orders' => ['label' => 'Orders', 'items' => [
            [
                'id' => 'faq-order',
                'question' => 'How do I place an order?',
                'html' => 'Browse the menu, filter by category, click <strong>Add</strong> on your chosen meal or drink, select your options or add-ons, and proceed to checkout to confirm your details.',
                'keywords' => ['place', 'how to order', 'paano', 'umorder', 'mag order', 'checkout', 'buy', 'bili'],
            ],
            [
                'id' => 'faq-customize',
                'question' => 'Can I customize my meal or add extra toppings?',
                'html' => 'Yes! You can add extra rice, toppings, or drinks directly from the meal customization option before adding the item to your cart.',
                'keywords' => ['customize', 'extra', 'toppings', 'add-on', 'addon', 'add ons', 'spicy', 'spice', 'anghang', 'dagdag', 'kanin'],
            ],
            [
                'id' => 'faq-fresh',
                'question' => 'Are meals cooked fresh when ordered?',
                'html' => 'Yes, meals are prepared fresh to order so your silog, bowls, and sides arrive hot and flavorful.',
                'keywords' => ['fresh', 'cooked', 'luto', 'bago', 'hot', 'mainit'],
            ],
            [
                'id' => 'faq-track',
                'question' => 'How can I track my order?',
                'html' => 'Use <a href="{track_url}">Track Order</a> in the navigation to view your order status.',
                'keywords' => ['track', 'status', 'where is my order', 'nasaan'],
            ],
            [
                'id' => 'faq-cancel',
                'question' => 'Can I cancel my order?',
                'html' => 'Yes, while it is still <strong>pending</strong>: open <a href="{track_url}">Track Order</a> and choose <strong>Cancel order</strong>. Once the kitchen has confirmed it, please contact the store.',
                'keywords' => ['cancel', 'icancel', 'kansel', 'change order', 'palitan', 'mistake', 'mali'],
            ],
        ]],
        'delivery' => ['label' => 'Delivery', 'items' => [
            [
                'id' => 'faq-delivery',
                'question' => 'How do I know if my neighborhood or barangay is covered for delivery?',
                'html' => 'Use the <strong>Delivery Area &amp; Fee Checker</strong> on the page by typing your neighborhood or clicking <strong>Use my location</strong> to see approximate coverage and estimated delivery fees via OpenStreetMap.',
                'keywords' => ['covered', 'coverage', 'area', 'barangay', 'neighborhood', 'deliver to', 'abot', 'sakop', 'location'],
            ],
            [
                'id' => 'faq-delivery-fee',
                'question' => 'How is the delivery fee calculated?',
                'html' => 'Delivery fees are estimated based on your approximate distance from the store and your selected delivery area. Exact totals are shown before you finalize your order.',
                'keywords' => ['fee', 'calculated', 'shipping', 'bayad delivery', 'magkano delivery'],
            ],
            [
                'id' => 'faq-delivery-radius',
                'question' => 'What if my location is outside the delivery radius?',
                'html' => 'If your area is outside the current delivery range, the checker will let you know so you can adjust your pin/neighborhood or plan for pickup if available.',
                'keywords' => ['outside', 'radius', 'too far', 'malayo', 'range'],
            ],
            [
                'id' => 'faq-fulfillment',
                'question' => 'Can I choose pickup or dine-in?',
                'html' => 'Available fulfillment options are shown during checkout, including delivery, takeout, or dine-in where offered.',
                'keywords' => ['pickup', 'pick up', 'takeout', 'take out', 'dine-in', 'dine in', 'kain dito', 'kunin'],
            ],
        ]],
        'support' => ['label' => 'Support', 'items' => [
            [
                'id' => 'faq-help',
                'question' => 'How do I get help with an order?',
                'html' => 'Find our phone number and email in <a href="#visit">Store Info</a>. For order changes, please get in touch as soon as possible; options can depend on preparation status.',
                'keywords' => ['help', 'problem', 'complaint', 'support', 'tulong', 'reklamo', 'wrong order', 'missing'],
            ],
            [
                'id' => 'faq-account',
                'question' => 'Which email can I use for my account?',
                'html' => 'Any email address you can receive mail at (Gmail, Yahoo, Outlook, a work email…). We send a 6-digit code to verify it. Forgot your password? Use <a href="/forgot-password.php">Forgot password</a> on the sign-in page.',
                'keywords' => ['account', 'register', 'sign up', 'signup', 'email', 'password', 'forgot', 'login', 'log in', 'verify', 'code'],
            ],
        ]],
    ];
}

/** Plain-text form of an FAQ answer, for the chat assistant. */
function faq_answer_text(string $html): string
{
    $text = strip_tags(str_replace('{track_url}', '/customer/orders.php', $html));
    return trim((string)preg_replace('/\s+/', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
}
