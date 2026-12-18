<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/includes/bootstrap.php';
$pageTitle = 'Rice Mo’To — Hot, fresh rice meals delivered fast';
$showPreloader = true;
$showDeliveryAreaChecker = true;
$items = [];
$categories = [];
$addons = [];
$businessHours = null;
$recentDeliveryCount = null;
$recentDeliveryAverageMinutes = null;
$settings = null;
$storeOpen = null;
$testimonials = [
    ['name' => 'Camille Mendoza', 'initials' => 'CM', 'rating' => 5.0, 'content' => "The Tapsilog Supreme is hands-down my go-to lunch order! The beef tapa is super tender, not overly sweet, and the garlic rice actually tastes freshly toasted. Still hot when it arrived."],
    ['name' => 'Joshua Villanueva', 'initials' => 'JV', 'rating' => 5.0, 'content' => "Tried the Chicken Inasal Bowl with extra atchara and I was seriously impressed. Smoky, juicy, and the serving size is super sulit for the price."],
    ['name' => 'Bea Morales', 'initials' => 'BM', 'rating' => 5.0, 'content' => "Ordered Crispy Porksilog and Iced Tea for dinner—the pork belly still had its crunch even after delivery! Packaging was neat and zero spills."],
    ['name' => 'Rafael Santos', 'initials' => 'RS', 'rating' => 5.0, 'content' => "Best Bicol Express Bowl in town! Creamy coconut sauce with just the right amount of chili kick. Pairs perfectly with their garlic rice."],
    ['name' => 'Katrina Reyes', 'initials' => 'KR', 'rating' => 5.0, 'content' => "Super fast delivery and very easy to order online. Love that I can customize my add-ons and track the rider right on the map."],
    ['name' => 'Miguel Ocampo', 'initials' => 'MO', 'rating' => 4.5, 'content' => "Generous portions and very affordable student-friendly prices. The golden fried egg on the silog meals always comes with a runny yolk—just how it should be."],
    ['name' => 'Alyssa Bautista', 'initials' => 'AB', 'rating' => 5.0, 'content' => "We ordered 6 bowls for our group study session and every single order was accurate and labeled properly. Everyone loved the Chicken Inasal and Tapsilog."],
    ['name' => 'Daniel Navarro', 'initials' => 'DN', 'rating' => 5.0, 'content' => "You can tell they don't skimp on quality. The atchara balances the richness of the Crispy Porksilog so well, and their house iced tea tastes freshly brewed."],
    ['name' => 'Clarissa Tolentino', 'initials' => 'CT', 'rating' => 5.0, 'content' => "Craving late-afternoon comfort food and this hit the spot. Smooth checkout, fair delivery fee, and piping hot rice meals."],
    ['name' => 'Paolo De Guzman', 'initials' => 'PD', 'rating' => 5.0, 'content' => "10/10 flavor and consistency. I've ordered three times this week already—Tapsilog Supreme never misses!"],
];
$testimonialsPerRow = (int) ceil(count($testimonials) / 2);
$testimonialRows = [
    array_slice($testimonials, 0, $testimonialsPerRow),
    array_slice($testimonials, $testimonialsPerRow),
];
$deliverySettings = ['address'=>'Manila, Philippines','lat'=>14.5995,'lng'=>120.9842,'baseFee'=>39,'perKm'=>12,'maxKm'=>15];
$menuError = null;
try {
    $pdo = db();
    $menu = new MenuRepository($pdo);
    $items = $menu->all();
    $categories = $menu->categories();
    $addons = $menu->availableAddons();
    $settings = $pdo->query('SELECT address,business_hours,open_time,close_time,is_open,latitude,longitude,base_delivery_fee,per_km_rate,max_delivery_km FROM store_settings WHERE id=1')->fetch();
    if ($settings) {
        $businessHours = store_hours_label($settings);
        $storeOpen = store_is_effectively_open($settings);
        $deliverySettings = ['address'=>(string)$settings['address'],'lat'=>(float)$settings['latitude'],'lng'=>(float)$settings['longitude'],'baseFee'=>(string)$settings['base_delivery_fee'],'perKm'=>(string)$settings['per_km_rate'],'maxKm'=>(float)$settings['max_delivery_km']];
    }
} catch (Throwable $e) {
    if (is_database_unavailable($e) || $e instanceof PDOException) {
        throw $e;
    }
    report_error($e);
    $menuError = 'Menu is temporarily unavailable. Please try again shortly.';
}
try {
    $metricsPdo = db();
    $deliveryMetrics = $metricsPdo->query("
        SELECT COUNT(*) AS order_count,
               ROUND(AVG(TIMESTAMPDIFF(SECOND, created_at, completed_at)) / 60) AS average_minutes
        FROM orders
        WHERE order_type='delivery'
          AND status='completed'
          AND completed_at > created_at
          AND completed_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
    ")->fetch();
    $recentDeliveryCount = (int)$deliveryMetrics['order_count'];
    $recentDeliveryAverageMinutes = $deliveryMetrics['average_minutes'] === null
        ? null
        : (int)$deliveryMetrics['average_minutes'];
} catch (Throwable $e) {
    if (is_database_unavailable($e) || $e instanceof PDOException) {
        throw $e;
    }
    error_log('Unable to load homepage order metrics: ' . (string)$e);
}
$galleryImages = [
    ['src' => '/assets/images/gallery-dining-area.webp', 'title' => 'Our dining area', 'caption' => 'Light-filled seating and our signature bicycle display.', 'alt' => 'Rice Mo’To dining area with wooden tables and a bicycle on the wall.'],
    ['src' => '/assets/images/about-us-interior.webp', 'title' => 'Inside Rice Mo’To', 'caption' => 'A cozy evening in our dining space.', 'alt' => 'Warmly lit Rice Mo’To interior with wooden tables and counter.'],
    ['src' => '/assets/images/gallery-photo-03.webp', 'title' => 'A table of friends', 'caption' => 'Thanks for dining with us!', 'alt' => 'Photo collage of friends sharing a meal at Rice Mo’To.'],
    ['src' => '/assets/images/gallery-photo-04.webp', 'title' => 'Dinner with family', 'caption' => 'Good food is better when shared.', 'alt' => 'Photo collage of a mother and daughter enjoying dinner at Rice Mo’To.'],
    ['src' => '/assets/images/gallery-photo-05.webp', 'title' => 'Sharing a meal', 'caption' => 'Making memories around the table.', 'alt' => 'Photo collage of a family sharing a meal at Rice Mo’To.'],
    ['src' => '/assets/images/gallery-photo-06.webp', 'title' => 'Friends at the bike wall', 'caption' => 'A good meal and even better company.', 'alt' => 'Photo collage of three friends dining beneath the bicycle display.'],
    ['src' => '/assets/images/gallery-photo-07.webp', 'title' => 'Dinner for two', 'caption' => 'A favorite spot for a cozy dinner.', 'alt' => 'Photo collage of a couple enjoying a meal together.'],
    ['src' => '/assets/images/gallery-photo-08.webp', 'title' => 'Student group dinner', 'caption' => 'Gathering together after a busy day.', 'alt' => 'Photo collage of friends sharing dinner around a table.'],
    ['src' => '/assets/images/gallery-photo-09.webp', 'title' => 'Friends at Rice Mo’To', 'caption' => 'Good times, generous servings.', 'alt' => 'Photo collage of friends enjoying a meal at Rice Mo’To.'],
    ['src' => '/assets/images/gallery-photo-10.webp', 'title' => 'Hotpot with friends', 'caption' => 'Pull up a chair and dig in.', 'alt' => 'Photo collage of two friends sharing hotpot at Rice Mo’To.'],
    ['src' => '/assets/images/gallery-photo-11.webp', 'title' => 'Family dinner', 'caption' => 'A table full of smiles.', 'alt' => 'Photo collage of a family dining together at Rice Mo’To.'],
    ['src' => '/assets/images/gallery-photo-12.webp', 'title' => 'Good food, good company', 'caption' => 'Thank you for making Rice Mo’To part of your day.', 'alt' => 'Photo collage of friends sharing a meal beneath the glowing bicycle display.'],
];
require __DIR__ . '/../src/includes/head.php';
?>
<body class="home-page">
<?php if ($showPreloader) require __DIR__ . '/../src/includes/preloader.php'; ?>
<?php require __DIR__ . '/../src/includes/navbar.php'; ?>
<main id="main-content">
  <section class="hero" data-hero>
    <div class="mx-auto grid max-w-7xl items-center gap-10 px-5 py-12 md:grid-cols-2 md:py-20 lg:px-8">
      <div class="hero-copy">
        <span class="eyebrow" data-enter><span>✦</span> Made fresh. Delivered with love.</span>
        <h1 data-enter>Hot, fresh rice meals <em>for your ride.</em></h1>
        <p data-enter>Your comfort-food favorites, cooked to order and on their way. Big flavor, generous portions, zero fuss.</p>
        <div class="mt-7 flex flex-wrap gap-3">
          <a class="primary-button" href="#menu" data-enter>Order now <span>→</span></a>
          <a class="primary-button dark-button" href="<?= h($trackUrl ?? (current_user() ? '/customer/orders.php' : '/login.php')) ?>" data-enter>Track an order</a>
        </div>
        <div class="mt-8 flex flex-wrap items-center gap-6 text-sm text-zinc-500">
          <span data-enter data-store-hours-display><?= $businessHours === null ? '⚪ Hours unavailable' : (trim($businessHours) === '' ? '⚪ Hours not set' : '🕒 ' . h($businessHours)) ?></span>
          <?php if ($recentDeliveryCount === null): ?>
            <span data-enter>⚪ Delivery data unavailable</span>
          <?php elseif ($recentDeliveryCount === 0): ?>
            <span data-enter>⚪ No recent delivery data</span>
          <?php elseif ($recentDeliveryAverageMinutes === null): ?>
            <span data-enter>⚪ Delivery duration unavailable</span>
          <?php else: ?>
            <span data-enter aria-label="<?= h('Average order-to-door time: ' . number_format($recentDeliveryAverageMinutes) . ' minutes, based on delivery data from the last 30 days') ?>">⚡ <b class="text-zinc-800"><?= number_format($recentDeliveryAverageMinutes) ?> min</b> average delivery</span>
          <?php endif; ?>
          <?php
            $storeStatusSettings = is_array($settings) ? $settings : [];
            $statusLabel = $storeStatusSettings !== [] ? store_status_text($storeStatusSettings) : 'Status unavailable';
            $statusPrefix = !isset($storeOpen) || $storeOpen === null ? '⚪ ' : ($storeOpen ? '🟢 ' : '🔴 ');
          ?>
          <span data-enter data-store-status data-manual-open="<?= isset($storeStatusSettings['is_open']) ? (int)$storeStatusSettings['is_open'] : '' ?>" data-open-time="<?= h((string)($storeStatusSettings['open_time'] ?? '')) ?>" data-close-time="<?= h((string)($storeStatusSettings['close_time'] ?? '')) ?>"><?= h($statusPrefix . $statusLabel) ?></span>
        </div>
        <form id="delivery-area-check" class="delivery-area-card mt-8 max-w-lg" data-area-check data-enter>
          <div class="delivery-area-row">
            <label class="sr-only" for="area-address">Your delivery area</label>
            <input id="area-address" class="delivery-area-input" placeholder="Enter your neighborhood" autocomplete="address-level3" required>
            <button class="delivery-area-submit" type="submit" data-area-submit>Check delivery</button>
          </div>
          <div class="delivery-area-row delivery-area-secondary-row">
            <?php if (current_user()): ?>
              <button class="delivery-area-location" type="button" data-area-location>Use my location</button>
            <?php else: ?>
              <a class="delivery-area-location" href="/login.php">Sign in to use location</a>
            <?php endif; ?>
          </div>
          <p class="delivery-area-caption">Approximate area and delivery fee check · OpenStreetMap.</p>
          <div class="delivery-area-result hidden" data-area-result role="status" aria-live="polite" aria-atomic="true">
            <strong data-area-name></strong>
            <p data-area-feedback></p>
          </div>
        </form>
      </div>
    </div>
  </section>

  <?php
    $featuredItems = array_slice(array_values(array_filter($items, static fn(array $item): bool => (int)($item['is_featured'] ?? 0) === 1)), 0, 3);
    $featuredIngredients = [
        'tapsilog supreme' => ['Garlic Rice', 'Fried Egg', 'Beef Tapa'],
        'chicken inasal bowl' => ['Chicken Inasal', 'Garlic Rice', 'Atchara'],
        'crispy porksilog' => ['Crispy Pork Belly', 'Garlic Rice', 'Fried Egg'],
    ];
  ?>
  <?php if ($featuredItems): ?>
    <section class="featured-showcase py-16 md:py-20" aria-labelledby="featured-heading">
      <div class="featured-showcase-inner mx-auto max-w-7xl px-5 lg:px-8">
        <div class="featured-heading">
          <div>
            <p class="featured-eyebrow">Fan favorites</p>
            <h2 id="featured-heading">The good stuff, <em>on repeat.</em></h2>
          </div>
          <a class="featured-menu-link" href="#menu">See full menu <span aria-hidden="true">→</span></a>
        </div>
        <div class="featured-grid">
          <?php foreach ($featuredItems as $featured):
            $featuredName = (string)$featured['name'];
            $featuredKey = mb_strtolower($featuredName);
            $ingredients = $featuredIngredients[$featuredKey] ?? [];
            $featuredImage = ($featured['image_url'] ?? '') ?: 'https://images.unsplash.com/photo-1512058564366-18510be2db19?auto=format&fit=crop&w=900&q=85';
            $orderData = ['id' => (int)$featured['id'], 'name' => $featuredName, 'price' => (string)$featured['price'], 'image' => $featuredImage];
          ?>
            <article class="featured-dish" data-reveal>
              <img class="featured-dish-image" src="<?= h($featuredImage) ?>" alt="<?= h($featuredName) ?>" loading="lazy">
              <h3><?= h($featuredName) ?></h3>
              <svg class="featured-flourish" viewBox="0 0 76 16" aria-hidden="true" focusable="false">
                <path d="M2 8c6-7 12-7 18 0s12 7 18 0 12-7 18 0 12 7 18 0" />
              </svg>
              <?php if ($ingredients): ?>
                <ul class="featured-ingredients" aria-label="Key ingredients">
                  <?php foreach ($ingredients as $ingredient): ?><li><?= h($ingredient) ?></li><?php endforeach; ?>
                </ul>
              <?php endif; ?>
              <p class="featured-description"><?= h($featured['description'] ?? '') ?></p>
              <?php if ((int)($featured['is_available'] ?? 0) === 1): ?>
                <button class="featured-order" type="button" data-add-item="<?= h(json_encode($orderData)) ?>">
                  <span class="featured-order-price">
                    <span>₱<?= Money::display((string)$featured['price']) ?></span>
                    <span class="featured-price-arrow" aria-hidden="true">›</span>
                  </span>
                  <span class="featured-order-label" data-add-label aria-live="polite">Order Now</span>
                </button>
              <?php else: ?>
                <button class="featured-order is-unavailable" type="button" disabled>
                  <span class="featured-order-label">Unavailable</span>
                </button>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        </div>
      </div>
    </section>
  <?php endif; ?>

  <section id="about" class="about-section" data-nav-section aria-labelledby="about-heading">
    <div class="about-shell">
      <header class="about-heading" data-reveal>
        <p class="about-eyebrow">// About us</p>
        <h2 id="about-heading">Comfort food, <em>made for every ride.</em></h2>
        <p>Filipino favorites, made fresh and served with the warmth of a place that feels like yours.</p>
      </header>
      <div class="about-layout">
        <div class="about-gallery" data-about-carousel role="group" aria-label="Photos of Rice Mo’To">
          <figure class="about-gallery-slide is-active" data-about-slide data-caption="A cozy stop, made for good food." aria-hidden="false">
            <img src="assets/images/about-us-interior.webp" alt="Inside Rice Mo’To, with warm lighting, wooden tables, a service counter, and a motorcycle display." loading="lazy">
          </figure>
          <figure class="about-gallery-slide" data-about-slide data-caption="Pull up a chair and stay awhile." aria-hidden="true">
            <img src="assets/images/gallery-dining-area.webp" alt="Rice Mo’To dining area with wooden tables and the signature bicycle display." loading="lazy">
          </figure>
          <figure class="about-gallery-slide" data-about-slide data-caption="Good evenings start around the table." aria-hidden="true">
            <img src="assets/images/gallery-dining-evening.webp" alt="Warm evening light inside the Rice Mo’To dining area." loading="lazy">
          </figure>
          <div class="about-gallery-shade" aria-hidden="true"></div>
          <div class="about-gallery-caption">
            <span>Rice Mo’To · Manila</span>
            <strong data-about-caption>A cozy stop, made for good food.</strong>
          </div>
          <div class="about-gallery-controls">
            <span class="about-gallery-count" data-about-count aria-live="polite">01 / 03</span>
            <div class="about-gallery-dots" aria-label="Choose a restaurant photo">
              <button type="button" data-about-go-to="0" aria-label="Show photo 1" aria-current="true"></button>
              <button type="button" data-about-go-to="1" aria-label="Show photo 2" aria-current="false"></button>
              <button type="button" data-about-go-to="2" aria-label="Show photo 3" aria-current="false"></button>
            </div>
            <div class="about-gallery-arrows">
              <button type="button" data-about-previous aria-label="Previous photo"><span aria-hidden="true">←</span></button>
              <button type="button" data-about-next aria-label="Next photo"><span aria-hidden="true">→</span></button>
            </div>
          </div>
        </div>
        <div class="about-cards">
          <article class="about-story-card about-kitchen-card" data-reveal>
            <div class="about-card-heading">
              <span class="about-card-kicker"><span class="about-kitchen-dot" aria-hidden="true"></span>From our kitchen</span>
              <img class="about-kitchen-seal" src="assets/images/rice-moto-seal.png" alt="" width="72" height="72" loading="lazy">
            </div>
            <div class="about-kitchen-body">
              <h3>Comfort in <em>every bowl.</em></h3>
              <p>Silog classics and hearty rice bowls, cooked fresh and packed with care.</p>
              <ul class="about-kitchen-tags" aria-label="Kitchen highlights">
                <li>Silog</li>
                <li>Rice bowls</li>
                <li>Cooked to order</li>
              </ul>
            </div>
          </article>
          <details class="about-story-card about-sharing-card" data-reveal>
            <summary class="about-sharing-summary">
              <span class="about-card-kicker">Around our table</span>
              <span class="about-photo-stack" aria-hidden="true">
                <img src="assets/images/gallery-dining-area.webp" alt="">
                <img src="assets/images/gallery-dining-evening.webp" alt="">
                <img src="assets/images/about-us-interior.webp" alt="">
              </span>
              <span class="about-sharing-title">Good food is better shared.</span>
              <span class="about-sharing-action">Take a look <span aria-hidden="true">↗</span></span>
            </summary>
            <div class="about-sharing-details">
              <p>Drop by for a meal, bring your favorite people, and make yourself at home.</p>
            </div>
          </details>
          <article class="about-story-card about-promise-card" data-reveal>
            <svg class="about-promise-road" viewBox="0 0 400 200" preserveAspectRatio="none" aria-hidden="true" focusable="false">
              <path d="M-10 170 C 90 170, 120 60, 220 80 S 340 20, 410 30" />
            </svg>
            <div class="about-promise-copy">
              <span class="about-card-kicker">Good food travels</span>
              <h3>A little comfort, <em>wherever the day takes you.</em></h3>
              <ol class="about-promise-route" aria-label="How your order travels">
                <li>Kitchen</li>
                <li>On the road</li>
                <li>Your door</li>
              </ol>
            </div>
            <a class="about-menu-link" href="#menu">Explore the menu <span aria-hidden="true">→</span></a>
          </article>
        </div>
      </div>
    </div>
  </section>

  <section id="menu" class="mx-auto max-w-7xl px-5 py-16 lg:px-8" data-nav-section>
    <div class="flex flex-wrap items-end justify-between gap-5">
      <div><p class="mb-2 text-sm font-bold uppercase tracking-[.15em] text-amber-700">Made for every craving</p><h2 class="section-title">Good food, <em>no detours.</em></h2></div>
      <div class="menu-search-wrap">
        <label class="menu-search-field" for="menu-search"><span aria-hidden="true">⌕</span><input id="menu-search" data-menu-search class="border-0 bg-transparent text-sm outline-none" placeholder="Search the menu" aria-label="Search menu" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="menu-search-suggestions"></label>
        <div id="menu-search-suggestions" class="menu-search-suggestions hidden" data-menu-suggestions role="listbox" aria-label="Menu suggestions"></div>
      </div>
    </div>
    <div class="menu-tools mt-5 mb-6 flex flex-wrap gap-2.5" data-filters>
      <button class="filter-pill active" data-filter="all">All meals</button>
      <?php foreach ($categories as $category): ?><button class="filter-pill" data-filter="<?= h($category) ?>"><?= h($category) ?></button><?php endforeach; ?>
    </div>
    <?php if ($menuError): ?><div class="my-8 rounded-xl border border-red-200 bg-red-50 p-4 text-red-800"><?= h($menuError) ?></div><?php elseif (!$items): ?>
      <div class="my-8 rounded-xl bg-white p-8 text-center text-zinc-600">Our menu is being prepared. Please check back soon.</div>
    <?php else: ?>
      <?php // The menu comes best sellers first (MenuRepository::all); the top 3 that sold at least 3 in that time get a badge.
      $bestSellerIds = array_slice(array_map('intval', array_column(array_filter($items, static fn (array $item): bool => (int)$item['is_available'] === 1 && (int)$item['sold_recently'] >= 3), 'id')), 0, 3); ?>
      <div id="menu-grid" class="mt-4 grid gap-5 sm:grid-cols-2 lg:grid-cols-4" data-menu-grid>
      <?php foreach ($items as $item): $image = $item['image_url'] ?: 'https://images.unsplash.com/photo-1512058564366-18510be2db19?auto=format&fit=crop&w=900&q=85'; $customization = MenuRepository::customization((string)$item['slug']); ?>
        <article class="food-card" data-reveal data-category="<?= h($item['category'] ?? '') ?>" data-name="<?= h(mb_strtolower($item['name'])) ?>">
          <div class="relative"><img src="<?= h($image) ?>" alt="<?= h($item['name']) ?>" loading="lazy"><?php if (in_array((int)$item['id'], $bestSellerIds, true)): ?><span class="menu-best-seller" data-best-seller>★ Best seller</span><?php endif; ?><?php if (!(int)$item['is_available']): ?><span class="absolute left-3 top-3 rounded-full bg-red-600 px-3 py-1 text-xs font-bold text-white">Sold out</span><?php endif; ?></div>
          <div class="food-card-body"><div class="flex items-start justify-between gap-2"><h3 class="font-display text-lg font-bold"><?= h($item['name']) ?></h3><span class="whitespace-nowrap font-bold">₱<?= Money::display((string)$item['price']) ?></span></div>
            <p class="mt-2 min-h-10 text-sm leading-6 text-zinc-500"><?= h($item['description']) ?></p>
            <?php if ((int)$item['is_available']): ?><button class="primary-button mt-4 w-full" data-featured="<?= (int)$item['is_featured'] ?>" data-customize-item="<?= h(json_encode(['id'=>(int)$item['id'],'name'=>$item['name'],'price'=>(string)$item['price'],'image'=>$image,'extras'=>$customization['extras'],'spice'=>$customization['spice']])) ?>">Add</button><?php else: ?><button disabled class="mt-auto w-full cursor-not-allowed rounded-full bg-zinc-100 py-2.5 text-sm font-bold text-zinc-400">Unavailable</button><?php endif; ?>
          </div>
        </article>
      <?php endforeach; ?>
      </div>
      <?php /* Shown by menu.js when the menu is longer than the first few dishes, so phones don't scroll through all of it. */ ?>
      <div class="menu-more" data-menu-more hidden>
        <p class="menu-more-count" data-menu-more-count aria-live="polite"></p>
        <button class="menu-more-button" type="button" data-menu-more-toggle aria-controls="menu-grid" aria-expanded="false">See full menu</button>
      </div>
      <div class="hidden mt-8 rounded-xl bg-white p-8 text-center text-zinc-600" data-menu-empty aria-live="polite">
        <p>No meals match your search and selected category.</p>
        <button class="mt-3 font-bold text-amber-700 underline" type="button" data-menu-search-all>Search all categories</button>
      </div>
    <?php endif; ?>
    <dialog class="customize-dialog" data-customize-panel aria-labelledby="customize-title">
      <div class="customize-dialog-content">
        <div class="customize-dialog-header"><div><p class="text-xs font-bold uppercase tracking-widest text-amber-700">Make it yours</p><h2 class="mt-1 font-display text-2xl font-extrabold" id="customize-title" data-customize-title>Customize</h2></div><button class="customize-close" type="button" data-customize-close aria-label="Close customization">×</button></div>
        <fieldset class="customize-extras" data-customize-extras>
          <legend>Choose your extras</legend>
          <div class="customize-addon-list"><?php foreach($addons as $addon): ?><label class="customize-addon-row"><input type="checkbox" data-customize-addon="<?= (int)$addon['id'] ?>" data-addon-name="<?= h($addon['name']) ?>" data-addon-price="<?= h($addon['price']) ?>"><span><?= h($addon['name']) ?></span><span class="customize-addon-price">+₱<?= Money::display((string)$addon['price']) ?></span></label><?php endforeach; ?></div>
        </fieldset>
        <div class="form-field customize-spice" data-customize-spice><label for="spice-level">Spice level</label><select id="spice-level"><option value="regular">Regular</option><option value="mild">Mild</option><option value="extra-hot">Extra hot</option></select></div>
        <div class="customize-quantity"><span>Quantity</span><div class="quantity-stepper"><button type="button" data-customize-quantity="-1" aria-label="Decrease quantity">−</button><output data-customize-quantity-value aria-live="polite">1</output><button type="button" data-customize-quantity="1" aria-label="Increase quantity">+</button></div></div>
        <button class="primary-button customize-add" type="button" data-customize-add>Add to cart · ₱0.00</button>
      </div>
    </dialog>
  </section>

  <section id="services" class="services-showcase py-16 md:py-20" data-nav-section>
    <div class="services-container mx-auto px-5">
      <h2 class="services-heading">Our <em>Services</em></h2>
      <div class="services-banner">
        <img src="/assets/images/services-storefront.webp" alt="Rice Mo’To storefront sign lit up at night" loading="lazy">
      </div>
      <div class="services-grid">
        <article class="service-card" data-reveal>
          <div class="service-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
              <path d="M3 3v7a3 3 0 0 0 6 0V3M6 3v18M18 3v18M18 3a4 4 0 0 1 4 4v4h-4" />
            </svg>
          </div>
          <h3>Freshly Made Meals</h3>
          <p>Build your meal with rice favorites, freshly cooked sides, and add-ons.</p>
          <a href="#menu" aria-label="Explore the menu and customize a meal">MORE</a>
        </article>
        <article class="service-card" data-reveal>
          <div class="service-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
              <path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z" />
              <circle cx="12" cy="10" r="2.5" />
            </svg>
          </div>
          <h3>Delivery &amp; Pickup</h3>
          <p>Check your neighborhood and estimated delivery fee before you order.</p>
          <a href="#delivery-area-check" aria-label="Check your delivery area and fee">MORE</a>
        </article>
        <article class="service-card" data-reveal>
          <div class="service-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
              <path d="M12 8v4l2.5 2.5M20.2 12a8.2 8.2 0 1 1-2.4-5.8L20 8" />
              <path d="M16 4h4v4" />
            </svg>
          </div>
          <h3>Order Tracking</h3>
          <p>Keep up with every step, from kitchen preparation to your doorstep.</p>
          <a href="<?= h($trackUrl) ?>" aria-label="Track your order">MORE</a>
        </article>
      </div>
    </div>
  </section>
  <section id="testimonials" class="testimonials-section" data-nav-section aria-labelledby="testimonials-heading">
    <div class="testimonials-heading" data-reveal>
      <div class="testimonials-badge">
        <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
          <path d="m12 2.5 2.95 5.98 6.6.96-4.77 4.65 1.13 6.57L12 17.56l-5.91 3.1 1.13-6.57-4.77-4.65 6.6-.96L12 2.5Z" />
        </svg>
        <span><?= count($testimonials) ?> customer reviews</span>
      </div>
      <h2 id="testimonials-heading">Good food is <em>better shared.</em></h2>
      <p>Hear directly from customers about the meals, flavors, and delivery details they love.</p>
      <a class="primary-button testimonials-cta" href="#menu">Explore the menu <span aria-hidden="true">→</span></a>
    </div>
    <div class="testimonial-marquees" role="region" aria-label="Customer testimonials">
      <?php foreach ($testimonialRows as $rowIndex => $row): ?>
        <div class="testimonial-marquee" role="group" aria-label="<?= $rowIndex === 0 ? 'First' : 'Second' ?> row of customer reviews" tabindex="0">
          <div class="testimonial-marquee-track<?= $rowIndex === 1 ? ' is-reversed' : '' ?>">
            <?php for ($copy = 0; $copy < 2; $copy++): ?>
              <div class="testimonial-marquee-group"<?= $copy === 1 ? ' aria-hidden="true"' : '' ?>>
                <?php foreach ($row as $testimonial):
                  $rating = (float) $testimonial['rating'];
                  $ratingText = number_format($rating, 1);
                  $ratingPercent = number_format(($rating / 5) * 100, 1, '.', '');
                ?>
                  <article class="testimonial-marquee-card">
                    <div class="testimonial-marquee-card-header">
                      <div class="testimonial-marquee-author">
                        <span class="testimonial-marquee-avatar" aria-hidden="true"><?= h($testimonial['initials']) ?></span>
                        <span><strong><?= h($testimonial['name']) ?></strong><small>Rice Mo’To customer</small></span>
                      </div>
                      <span class="testimonial-marquee-rating" role="img" aria-label="<?= h($ratingText) ?> out of 5 stars">
                        <span aria-hidden="true" style="--testimonial-rating: <?= h($ratingPercent) ?>%">★★★★★</span><strong><?= h($ratingText) ?></strong>
                      </span>
                    </div>
                    <p><?= h($testimonial['content']) ?></p>
                  </article>
                <?php endforeach; ?>
              </div>
            <?php endfor; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
  <section id="gallery" class="gallery-section" data-nav-section aria-labelledby="gallery-heading">
    <div class="gallery-heading">
      <p class="gallery-eyebrow">Good times at Rice Mo’To</p>
      <h2 id="gallery-heading">The Rice Mo’To <em>experience.</em></h2>
      <p>Our favorite moments, hanging out together.</p>
    </div>
    <div class="polaroid-carousel" data-polaroid-carousel role="region" aria-roledescription="carousel" aria-label="Rice Mo’To photo gallery" tabindex="0">
      <svg class="polaroid-string" data-polaroid-string aria-hidden="true">
        <path data-polaroid-string-path fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"></path>
      </svg>
      <div class="polaroid-track" data-polaroid-track>
        <?php foreach ($galleryImages as $index => $galleryImage): ?>
          <button
            type="button"
            class="polaroid-card"
            data-polaroid-card
            data-polaroid-index="<?= $index ?>"
            data-title="<?= h($galleryImage['title']) ?>"
            data-caption="<?= h($galleryImage['caption']) ?>"
            aria-label="<?= h($galleryImage['title']) ?>. <?= h((string)($index + 1)) ?> of <?= count($galleryImages) ?>"
            aria-pressed="<?= $index === 0 ? 'true' : 'false' ?>"
            tabindex="<?= $index === 0 ? '0' : '-1' ?>"
          >
            <span class="polaroid-print">
              <span class="polaroid-photo"><img src="<?= h($galleryImage['src']) ?>" alt="<?= h($galleryImage['alt']) ?>" loading="<?= $index < 3 ? 'eager' : 'lazy' ?>" decoding="async" draggable="false"></span>
              <span class="polaroid-note"><?= h($galleryImage['title']) ?></span>
            </span>
            <span class="polaroid-peg" aria-hidden="true"></span>
          </button>
        <?php endforeach; ?>
      </div>
      <div class="polaroid-controls">
        <div class="polaroid-caption" aria-live="polite">
          <strong data-polaroid-title><?= h($galleryImages[0]['title']) ?></strong>
          <span data-polaroid-caption><?= h($galleryImages[0]['caption']) ?></span>
        </div>
        <span class="polaroid-count" aria-hidden="true"><b data-polaroid-current>01</b> / <?= count($galleryImages) ?></span>
        <button type="button" class="polaroid-button" data-polaroid-previous aria-label="Previous photo">
          <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M10 3 5 8l5 5"></path></svg>
        </button>
        <button type="button" class="polaroid-button" data-polaroid-next aria-label="Next photo">
          <svg viewBox="0 0 16 16" aria-hidden="true"><path d="m6 3 5 5-5 5"></path></svg>
        </button>
      </div>
      <span class="polaroid-live sr-only" data-polaroid-live aria-live="polite"></span>
    </div>
  </section>
  <section id="faqs" class="faq-showcase" data-nav-section aria-labelledby="faqs-heading">
    <div class="faq-shell">
      <header class="faq-header">
        <svg class="faq-header-icon" viewBox="0 0 40 40" aria-hidden="true" focusable="false">
          <circle cx="20" cy="20" r="16" fill="none" stroke="currentColor" stroke-width="2.5"></circle>
          <path d="M15.8 15.2a4.4 4.4 0 1 1 7.3 3.3c-1.8 1.5-3.1 2.1-3.1 4.5" fill="none" stroke="currentColor" stroke-linecap="round" stroke-width="2.5"></path>
          <circle cx="20" cy="28.4" r="1.3" fill="currentColor"></circle>
        </svg>
        <h2 id="faqs-heading">Frequently asked <em>questions</em></h2>
        <p class="faq-description">Answers to common questions about ordering, delivery, and support.</p>
      </header>
      <?php $faqCategories = faq_categories(); $faqFirst = array_key_first($faqCategories); ?>
      <div class="faq-tabs" role="tablist" aria-label="FAQ categories" data-faq-tabs>
        <?php foreach ($faqCategories as $faqKey => $faqCategory): $faqSelected = $faqKey === $faqFirst; ?>
        <button id="faq-tab-<?= h($faqKey) ?>" class="faq-tab" type="button" role="tab" aria-selected="<?= $faqSelected ? 'true' : 'false' ?>" aria-controls="faq-category-<?= h($faqKey) ?>" tabindex="<?= $faqSelected ? '0' : '-1' ?>" data-faq-tab="faq-category-<?= h($faqKey) ?>"><span><?= h($faqCategory['label']) ?></span></button>
        <?php endforeach; ?>
      </div>
      <div class="faq-list">
        <?php foreach ($faqCategories as $faqKey => $faqCategory): ?>
        <div id="faq-category-<?= h($faqKey) ?>" class="faq-category" role="tabpanel" aria-labelledby="faq-tab-<?= h($faqKey) ?>" data-faq-category<?= $faqKey === $faqFirst ? '' : ' hidden inert' ?>>
          <?php foreach ($faqCategory['items'] as $faq): ?>
          <article class="faq-item" data-faq-item>
            <h3><button type="button" class="faq-toggle" aria-expanded="false" aria-controls="<?= h($faq['id']) ?>" data-faq-toggle><?= h($faq['question']) ?><span class="faq-chevron" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m6 9 6 6 6-6"></path></svg></span></button></h3>
            <div id="<?= h($faq['id']) ?>" class="faq-panel" aria-hidden="true" inert><div class="faq-panel-inner"><p><?= str_replace('{track_url}', h($trackUrl), $faq['html']) /* trusted HTML written in src/includes/faq.php */ ?></p></div></div>
          </article>
          <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </section>
  <section class="mx-auto max-w-7xl px-5 py-16 lg:px-8"><div class="rounded-3xl bg-ink px-7 py-10 text-white md:flex md:items-center md:justify-between md:px-12"><div><p class="text-sm font-bold uppercase tracking-widest text-amber-400">Ready when you are</p><h2 class="closing-cta-title mt-3">Your next favorite is <em>one tap away.</em></h2></div><a class="primary-button mt-6 md:mt-0" href="#menu">Explore the menu →</a></div></section>
</main>
<script nonce="<?= h(csp_nonce()) ?>">window.RiceMotoAreaCheck=<?= json_encode($deliverySettings, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;</script>
<script src="/assets/js/menu.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/menu.js') ?>"></script>
<script src="<?= h(asset_url('/assets/js/gallery.js')) ?>"></script>
<script src="assets/js/about-us.js"></script>
<script src="<?= h(asset_url('/assets/js/faq-tabs.js')) ?>"></script>
<?php require __DIR__ . '/../src/includes/footer.php'; ?>
