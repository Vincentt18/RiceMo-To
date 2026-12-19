// End-to-end: real pages in a real browser, against the isolated test site (see global-setup.js).
const { test, expect } = require('@playwright/test');

const site = () => JSON.parse(process.env.E2E_SITE);
const url = (path) => site().baseUrl + path;

/** Fails the test on any script error or Content-Security-Policy block on our own pages. */
function watchForPageErrors(page) {
  const problems = [];
  page.on('pageerror', (error) => problems.push(`Script error: ${error.message}`));
  page.on('console', (message) => {
    const text = message.text();
    if (message.type() === 'error' && /Content Security Policy|Refused to (load|execute|apply)/i.test(text)) {
      problems.push(`Blocked by the CSP: ${text}`);
    }
  });
  return problems;
}

async function signIn(page, role) {
  const account = site().accounts[role];
  await page.goto(url('/login.php'));
  await page.locator('#email').fill(account.email);
  await page.locator('#password').fill(account.password);
  await page.locator('button.login-submit').click();
  await expect(page).not.toHaveURL(/login\.php/);
}

test('a customer orders from the menu and the kitchen confirms it', async ({ browser }) => {
  // The customer: menu → cart → checkout (pickup, cash) → order page.
  const customerContext = await browser.newContext();
  const customer = await customerContext.newPage();
  const customerProblems = watchForPageErrors(customer);
  await signIn(customer, 'customer');
  await customer.goto(url('/index.php'));
  const orderButton = customer.locator('[data-add-item]').first();
  await orderButton.scrollIntoViewIfNeeded();
  await orderButton.click();
  await expect(orderButton).toContainText('Added');

  await customer.goto(url('/customer/checkout.php'));
  await customer.locator('label.checkout-segment', { hasText: 'Pickup' }).click();
  await customer.locator('#legal-acceptance').check();
  const placeOrder = customer.locator('button.checkout-place-order-desktop');
  await expect(placeOrder).toBeEnabled();
  await expect(placeOrder).toContainText('₱');
  await placeOrder.click();

  await expect(customer).toHaveURL(/\/customer\/orders\.php\?number=RM/);
  const orderNumber = new URL(customer.url()).searchParams.get('number');
  await expect(customer.getByText(orderNumber).first()).toBeVisible();
  expect(customerProblems).toEqual([]);

  // The kitchen: the new order is on the board; confirm it.
  const kitchenContext = await browser.newContext();
  const kitchen = await kitchenContext.newPage();
  const kitchenProblems = watchForPageErrors(kitchen);
  await signIn(kitchen, 'staff');
  await kitchen.goto(url('/staff/kitchen-board.php'));
  const card = kitchen.locator('article.kitchen-order-card').filter({ has: kitchen.locator('.kitchen-order-number', { hasText: orderNumber }) });
  await expect(card).toBeVisible();
  await card.locator('[data-next="confirmed"]').click();
  await expect(card.locator('[data-next="preparing"]')).toBeVisible();
  expect(kitchenProblems).toEqual([]);

  // The customer sees the change.
  await customer.reload();
  await expect(customer.getByText(/confirmed/i).first()).toBeVisible();

  await customerContext.close();
  await kitchenContext.close();
});

test('the kitchen marks a dish sold out, and the menu stops offering it until it is back on sale', async ({ browser }) => {
  const kitchenContext = await browser.newContext();
  const kitchen = await kitchenContext.newPage();
  const kitchenProblems = watchForPageErrors(kitchen);
  await signIn(kitchen, 'staff');
  await kitchen.goto(url('/staff/kitchen-board.php'));
  const openButton = kitchen.locator('[data-sold-out-open]');
  await openButton.click();
  const drawer = kitchen.locator('[data-sold-out-drawer]');
  await expect(drawer).toBeVisible();
  await drawer.locator('[data-sold-out-search]').fill('tapsilog');
  await drawer.getByRole('button', { name: 'Mark Tapsilog Supreme sold out' }).click();
  await expect(drawer.getByRole('button', { name: 'Put Tapsilog Supreme back on sale' })).toBeVisible();
  await expect(drawer.getByText(/^Back at /)).toBeVisible();
  await expect(kitchen.locator('[data-sold-out-count]')).toHaveText('1');

  // A customer sees it as sold out and can't add it.
  const visitor = await browser.newPage();
  await visitor.goto(url('/index.php'));
  // Sold-out dishes go to the end of the menu, past the first few shown.
  await visitor.locator('[data-menu-more-toggle]').click();
  const card = visitor.locator('article.food-card[data-name="tapsilog supreme"]');
  await expect(card.getByText('Sold out')).toBeVisible();
  await expect(card.getByRole('button', { name: 'Unavailable' })).toBeDisabled();

  // Back on sale.
  await drawer.getByRole('button', { name: 'Put Tapsilog Supreme back on sale' }).click();
  await expect(drawer.getByRole('button', { name: 'Mark Tapsilog Supreme sold out' })).toBeVisible();
  await expect(kitchen.locator('[data-sold-out-count]')).toBeHidden();
  await visitor.reload();
  await expect(card.getByText('Sold out')).toHaveCount(0);
  expect(kitchenProblems).toEqual([]);

  await visitor.close();
  await kitchenContext.close();
});

test('on a phone the menu shows a few dishes until "See full menu" is pressed', async ({ page }) => {
  const problems = watchForPageErrors(page);
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(url('/index.php'));
  const cards = page.locator('[data-menu-grid] .food-card');
  const total = await cards.count();
  expect(total).toBeGreaterThan(4);
  await expect(cards.filter({ visible: true })).toHaveCount(4);
  await expect(page.locator('[data-menu-more-count]')).toHaveText(`Showing 4 of ${total} dishes`);

  const toggle = page.locator('[data-menu-more-toggle]');
  await expect(toggle).toHaveText(`See full menu (${total} dishes)`);
  await toggle.click();
  await expect(cards.filter({ visible: true })).toHaveCount(total);
  await expect(toggle).toHaveAttribute('aria-expanded', 'true');
  await expect(toggle).toHaveText('Show less');
  await toggle.click();
  await expect(cards.filter({ visible: true })).toHaveCount(4);

  // The category pills are one row that scrolls sideways; the chosen one is scrolled into view.
  const pillRow = page.locator('[data-filters]');
  const pillTops = await page.locator('[data-filter]').evaluateAll((pills) => [...new Set(pills.map((pill) => Math.round(pill.getBoundingClientRect().top)))]);
  expect(pillTops).toHaveLength(1);
  expect(await pillRow.evaluate((row) => row.scrollWidth > row.clientWidth)).toBe(true);
  const lastPill = page.locator('[data-filter]').last();
  await lastPill.click();
  await expect.poll(() => pillRow.evaluate((row) => row.scrollLeft)).toBeGreaterThan(0);
  await expect(lastPill).toBeInViewport();
  await page.locator('[data-filter="all"]').click();

  // A category or a search shows every match, without the button.
  await page.locator('[data-filter]').filter({ hasText: 'Chicken & Pork Bowls' }).click();
  await expect(page.locator('[data-menu-more]')).toBeHidden();
  const inCategory = await page.locator('[data-menu-grid] .food-card[data-category="Chicken & Pork Bowls"]').count();
  await expect(cards.filter({ visible: true })).toHaveCount(inCategory);
  await page.locator('[data-filter="all"]').click();
  await page.locator('[data-menu-search]').fill('salmon');
  await expect(cards.filter({ visible: true })).toHaveCount(1);
  await expect(page.locator('[data-menu-more]')).toBeHidden();
  expect(problems).toEqual([]);
});

test('on a phone a cart bar shows the cart and leads to checkout', async ({ page }) => {
  const problems = watchForPageErrors(page);
  await signIn(page, 'customer');
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(url('/index.php'));
  const bar = page.locator('[data-cart-bar]');
  await expect(bar).toBeHidden();

  const add = page.locator('[data-add-item]').first();
  await add.scrollIntoViewIfNeeded();
  await add.click();
  await expect(bar).toBeVisible();
  await expect(bar.locator('[data-cart-bar-count]')).toHaveText('1 item');
  await expect(bar.locator('[data-cart-bar-total]')).toHaveText(/^₱\d+\.\d{2}$/);

  // Tapping the summary opens the cart.
  await bar.locator('[data-cart-bar-open]').click();
  await expect(page.locator('[data-cart-drawer]')).toHaveAttribute('aria-hidden', 'false');
  await page.locator('[data-cart-close]').click();

  // Only where people shop: not on account or legal pages.
  for (const path of ['/profile.php', '/privacy.php']) {
    await page.goto(url(path));
    await expect(page.locator('[data-cart-bar]')).toHaveCount(0);
  }
  await page.goto(url('/index.php'));

  // Not on wide screens, and not on the checkout page it leads to.
  await page.setViewportSize({ width: 1280, height: 800 });
  await expect(bar).toBeHidden();
  await page.setViewportSize({ width: 390, height: 844 });
  await bar.getByRole('link', { name: /Checkout/ }).click();
  await expect(page).toHaveURL(/\/customer\/checkout\.php/);
  await expect(page.locator('[data-cart-bar]')).toHaveCount(0);
  expect(problems).toEqual([]);
});

test('the counter prints an order slip and the kitchen prints a ticket', async ({ page }) => {
  // No print dialog in a test browser: record which page asked to print instead.
  await page.addInitScript(() => {
    window.print = () => { window.top.printed = [...(window.top.printed || []), document.title]; };
  });
  const problems = watchForPageErrors(page);
  await signIn(page, 'staff');

  // POS: a cash sale, then its slip.
  await page.goto(url('/staff/pos.php'));
  await page.locator('[data-pos-item]').first().click();
  await page.locator('#cash-received').fill('1000');
  await page.locator('[data-pos-submit]').click();
  await expect(page.locator('[data-pos-message]')).toContainText('sent to the kitchen');
  const orderNumber = (await page.locator('[data-pos-message]').textContent()).match(/RM\w+/)[0];
  await page.getByRole('button', { name: 'Print slip' }).click();
  await expect.poll(() => page.evaluate(() => window.printed)).toEqual([`Order slip ${orderNumber} — Rice Mo’To`]);

  // Paper width is remembered on this device.
  const paper = page.locator('[data-print-paper]');
  await expect(paper).toHaveText('Paper: 80 mm');
  await paper.click();
  await expect(paper).toHaveText('Paper: 58 mm');

  // Kitchen board: the same order's ticket, on 58 mm paper.
  await page.goto(url('/staff/kitchen-board.php'));
  await page.getByRole('button', { name: `Print kitchen ticket for order ${orderNumber}` }).click();
  await expect.poll(() => page.evaluate(() => window.printed)).toEqual([`Kitchen ticket ${orderNumber} — Rice Mo’To`]);
  const preview = await page.request.get(url(`/staff/print-order.php?order=${orderNumber}`));
  expect(await preview.text()).toContain('paper-58');
  expect(problems).toEqual([]);
});

test('the counter sells a dish with extras and takes GCash', async ({ page }) => {
  const problems = watchForPageErrors(page);
  await signIn(page, 'staff');
  await page.goto(url('/staff/pos.php'));

  // "+ Extras": an add-on, a spice level and a quantity.
  await page.locator('[data-pos-extras]').first().click();
  const dialog = page.locator('[data-pos-extras-dialog]');
  await expect(dialog).toBeVisible();
  const addon = dialog.locator('[data-pos-extras-addons] input[type="checkbox"]').first();
  const addonName = await addon.getAttribute('data-addon-name');
  await addon.check();
  await dialog.locator('#pos-extras-spice').selectOption('mild');
  await dialog.locator('#pos-extras-qty').fill('2');
  await dialog.getByRole('button', { name: 'Add to sale' }).click();
  await expect(dialog).toBeHidden();
  const cart = page.locator('[data-pos-cart]');
  await expect(cart).toContainText('2 ×');
  await expect(cart).toContainText(`${addonName} · Mild`);

  // GCash: no cash or change, an optional reference number.
  await page.getByLabel('GCash', { exact: true }).check();
  await expect(page.locator('#cash-received')).toBeHidden();
  await expect(page.locator('[data-pos-submit]')).toHaveText('Submit GCash order');
  await page.locator('#pos-reference').fill('1012 345 678');
  await page.locator('[data-pos-submit]').click();
  await expect(page.locator('[data-pos-message]')).toContainText('paid by GCash and sent to the kitchen');
  const orderNumber = (await page.locator('[data-pos-message]').textContent()).match(/RM\w+/)[0];

  const slip = await page.request.get(url(`/staff/print-order.php?order=${orderNumber}&copy=slip`));
  const slipText = await slip.text();
  expect(slipText).toContain('GCash · Ref 1012345678');
  expect(slipText).toContain(addonName);

  await page.goto(url('/staff/kitchen-board.php'));
  const card = page.locator('article.kitchen-order-card').filter({ has: page.locator('.kitchen-order-number', { hasText: orderNumber }) });
  await expect(card).toContainText('GCASH · PAID');
  expect(problems).toEqual([]);
});

test('with auto-print on, confirming an order prints its kitchen ticket once', async ({ page }) => {
  await page.addInitScript(() => {
    window.print = () => { window.top.printed = [...(window.top.printed || []), document.title]; };
  });
  const problems = watchForPageErrors(page);
  await signIn(page, 'staff');

  // A counter sale waits in New.
  await page.goto(url('/staff/pos.php'));
  await page.locator('[data-pos-item]').first().click();
  await page.locator('#cash-received').fill('1000');
  await page.locator('[data-pos-submit]').click();
  await expect(page.locator('[data-pos-message]')).toContainText('sent to the kitchen');
  const orderNumber = (await page.locator('[data-pos-message]').textContent()).match(/RM\w+/)[0];

  await page.goto(url('/staff/kitchen-board.php'));
  const autoPrint = page.locator('[data-kitchen-autoprint]');
  await expect(autoPrint).toHaveText('Auto-print: off');
  await autoPrint.click();
  await expect(autoPrint).toHaveText('Auto-print: on');

  const card = page.locator('article.kitchen-order-card').filter({ has: page.locator('.kitchen-order-number', { hasText: orderNumber }) });
  await card.locator('[data-next="confirmed"]').click();
  await expect.poll(() => page.evaluate(() => window.printed)).toEqual([`Kitchen ticket ${orderNumber} — Rice Mo’To`]);

  // Still on after a reload, and the ticket is not printed again.
  await page.reload();
  await expect(autoPrint).toHaveText('Auto-print: on');
  await expect(page.locator('[data-kitchen-updated]')).toContainText('Updated');
  await page.waitForTimeout(1500);
  expect(await page.evaluate(() => window.printed)).toBeUndefined();
  expect(problems).toEqual([]);
});

test('a diner orders from a table QR page, the kitchen accepts it and the counter settles the bill', async ({ browser }) => {
  const label = `E2E ${Date.now() % 100000}`;

  // Admin: add a table and turn QR ordering on.
  const adminContext = await browser.newContext();
  const admin = await adminContext.newPage();
  const adminProblems = watchForPageErrors(admin);
  await signIn(admin, 'admin');
  await admin.goto(url('/admin/tables.php'));
  await admin.locator('#table-label').fill(label);
  await admin.getByRole('button', { name: 'Add table' }).click();
  await expect(admin.locator('.admin-flash')).toContainText(`Table ${label} added`);
  const turnOn = admin.getByRole('button', { name: 'Turn QR ordering on' });
  if (await turnOn.count()) {
    await turnOn.click();
    await expect(admin.locator('.admin-flash')).toContainText('Table QR ordering is on');
  }
  const tablePath = await admin.locator(`[data-table-page-link="${label}"]`).getAttribute('href');
  expect(adminProblems).toEqual([]);

  // Diner (no account): pick a dish, enter a name, send.
  const dinerContext = await browser.newContext();
  const diner = await dinerContext.newPage();
  const dinerProblems = watchForPageErrors(diner);
  await diner.goto(url(tablePath));
  await expect(diner.locator('.table-order-table')).toHaveText(`Table ${label}`);
  await diner.locator('[data-table-add]').first().click();
  await diner.locator('[data-table-customize] button[value="add"]').click();
  await diner.locator('[data-table-cart-open]').click();
  await diner.locator('#table-name').fill('Table Tester');
  await diner.locator('#table-legal').check();
  await diner.locator('[data-table-send]').click();
  await expect(diner.locator('[data-table-message]')).toContainText('A staff member will check it shortly');
  const orderNumber = (await diner.locator('[data-table-message]').textContent()).match(/RM\w+/)[0];
  await expect(diner.locator('[data-table-yours]')).toContainText('Waiting for staff to accept');

  // Kitchen: the order shows its table; accept it.
  const staffContext = await browser.newContext();
  const staff = await staffContext.newPage();
  await staff.addInitScript(() => {
    window.print = () => { window.top.printed = [...(window.top.printed || []), document.title]; };
  });
  const staffProblems = watchForPageErrors(staff);
  await signIn(staff, 'staff');
  await staff.goto(url('/staff/kitchen-board.php'));
  const card = staff.locator('article.kitchen-order-card').filter({ has: staff.locator('.kitchen-order-number', { hasText: orderNumber }) });
  await expect(card.locator('.kitchen-table-badge')).toHaveText(`Table ${label}`);
  await card.locator('[data-next="confirmed"]').click();
  await expect(card.locator('[data-next="preparing"]')).toBeVisible();

  await diner.reload();
  await expect(diner.locator('[data-table-yours]')).toContainText('Sent to the kitchen');

  // Counter: settle the table's bill in cash and print it.
  await staff.goto(url('/staff/pos.php'));
  const bill = staff.locator('.pos-table-bill').filter({ hasText: `Table ${label}` });
  await expect(bill).toContainText(orderNumber);
  await bill.locator('[data-bill-cash]').fill('5000');
  await bill.locator('[data-bill-settle]').click();
  await expect(bill).toContainText('Paid');
  await bill.locator('[data-bill-print]').click();
  await expect.poll(() => staff.evaluate(() => window.printed)).toEqual([`Table bill ${label} — Rice Mo’To`]);
  await bill.locator('[data-bill-done]').click();
  await expect(staff.locator('.pos-table-bill').filter({ hasText: `Table ${label}` })).toHaveCount(0);

  expect(dinerProblems).toEqual([]);
  expect(staffProblems).toEqual([]);
  await adminContext.close();
  await dinerContext.close();
  await staffContext.close();
});

test('a cook cooks an order on the kitchen board but leaves handing it over to the counter', async ({ browser }) => {
  // The counter takes a walk-in sale.
  const counterContext = await browser.newContext();
  const counter = await counterContext.newPage();
  await signIn(counter, 'staff');
  await counter.goto(url('/staff/pos.php'));
  await counter.locator('[data-pos-item]').first().click();
  await counter.locator('#cash-received').fill('1000');
  await counter.locator('[data-pos-submit]').click();
  await expect(counter.locator('[data-pos-message]')).toContainText('sent to the kitchen');
  const orderNumber = (await counter.locator('[data-pos-message]').textContent()).match(/RM\w+/)[0];

  // The cook: no walk-in sales or slips; accept, prepare, mark ready, then it's the counter's turn.
  const cookContext = await browser.newContext();
  const cook = await cookContext.newPage();
  const problems = watchForPageErrors(cook);
  await signIn(cook, 'cook');
  await cook.goto(url('/staff/kitchen-board.php'));
  await expect(cook.locator('.admin-walkin-button')).toHaveCount(0);
  await expect(cook.locator('[data-sold-out-open]')).toBeVisible();
  const card = cook.locator('article.kitchen-order-card').filter({ has: cook.locator('.kitchen-order-number', { hasText: orderNumber }) });
  await expect(card.locator('[data-print-copy="slip"]')).toHaveCount(0);
  await expect(card.locator('[data-print-copy="kitchen"]')).toBeVisible();
  await card.locator('[data-next="confirmed"]').click();
  await card.locator('[data-next="preparing"]').click();
  await card.locator('[data-next="ready"]').click();
  await expect(card).toContainText('The counter hands this order over.');
  await expect(card.locator('[data-next="completed"]')).toHaveCount(0);

  const pos = await cook.goto(url('/staff/pos.php'));
  expect(pos.status()).toBe(403);
  await expect(cook.getByText('Only a cashier or the owner can do this.')).toBeVisible();
  expect(problems).toEqual([]);
  await counterContext.close();
  await cookContext.close();
});

// Every main page loads without script errors or CSP blocks (the CSP is strict: a new script,
// style or font from another site breaks a page silently unless it is allowed).
const pages = [
  { role: null, paths: ['/index.php', '/login.php', '/register.php', '/privacy.php', '/terms.php'] },
  { role: 'customer', paths: ['/customer/checkout.php', '/customer/orders.php', '/profile.php'] },
  { role: 'staff', paths: ['/staff/kitchen-board.php', '/staff/pos.php'] },
  { role: 'admin', paths: ['/admin/dashboard.php', '/admin/menu.php', '/admin/inventory.php', '/admin/reports.php', '/admin/staff.php', '/admin/users.php', '/admin/settings.php', '/admin/tables.php'] },
];
for (const { role, paths } of pages) {
  test(`pages load cleanly ${role ? `for ${role}` : 'when signed out'}`, async ({ page }) => {
    const problems = watchForPageErrors(page);
    if (role) await signIn(page, role);
    for (const path of paths) {
      const response = await page.goto(url(path));
      expect(response.status(), path).toBe(200);
      await page.waitForLoadState('networkidle');
    }
    expect(problems).toEqual([]);
  });
}

test('the Privacy Notice and Terms open over the sign-up form and keep what was typed', async ({ page }) => {
  const problems = watchForPageErrors(page);
  await page.goto(url('/register.php'));
  await page.locator('#name').fill('Dialog Tester');
  const dialog = page.locator('dialog.legal-dialog');

  await page.locator('#registration-policy-copy a[href="/privacy.php"]').click();
  await expect(dialog).toBeVisible();
  await expect(dialog.getByRole('heading', { level: 1 })).toHaveText('Privacy Notice');
  await expect(page).toHaveURL(/register\.php/);
  await expect(page.locator('#registration-policy-acceptance')).not.toBeChecked();
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();

  await page.locator('#registration-policy-copy a[href="/terms.php"]').click();
  await expect(dialog.getByRole('heading', { level: 1 })).toHaveText(/Terms/);
  await dialog.locator('.legal-dialog-done').click();
  await expect(dialog).toBeHidden();

  await expect(page.locator('#name')).toHaveValue('Dialog Tester');
  expect(problems).toEqual([]);
});

test('link previews, the 404 page and robots.txt', async ({ page, request }) => {
  const problems = watchForPageErrors(page);

  // Facebook/Messenger previews: description, title and a full-address preview image that loads.
  await page.goto(url('/index.php'));
  await expect(page.locator('meta[name="description"]')).toHaveAttribute('content', /rice meals/i);
  await expect(page.locator('meta[property="og:title"]')).toHaveAttribute('content', /Rice Mo’To/);
  const image = await page.locator('meta[property="og:image"]').getAttribute('content');
  expect(image).toMatch(/^https?:\/\/.+\/assets\/images\/share-preview\.jpg$/);
  const preview = await request.get(url('/assets/images/share-preview.jpg'));
  expect(preview.status()).toBe(200);
  expect(preview.headers()['content-type']).toContain('image/jpeg');

  // The page Apache shows for unknown addresses (ErrorDocument 404).
  const notFound = await page.goto(url('/404.php'));
  expect(notFound.status()).toBe(404);
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('We couldn’t find that page');
  await expect(page.getByRole('link', { name: 'See the menu' })).toHaveAttribute('href', '/index.php#menu');

  const robots = await request.get(url('/robots.txt'));
  expect(robots.status()).toBe(200);
  const rules = await robots.text();
  expect(rules).toContain('Disallow: /admin/');
  expect(rules).not.toContain('Disallow: /uploads/');

  expect(problems).toEqual([]);
});

test('fonts and scripts come from the site itself, and the sitemap lists public pages', async ({ page, request }) => {
  const problems = watchForPageErrors(page);
  const outside = [];
  page.on('request', (req) => {
    if (/fonts\.googleapis\.com|fonts\.gstatic\.com|cdn\.jsdelivr\.net/.test(req.url())) outside.push(req.url());
  });

  await page.goto(url('/index.php'));
  await page.waitForLoadState('networkidle');
  expect(await page.evaluate(() => typeof window.gsap === 'object' && typeof window.ScrollTrigger === 'function')).toBe(true);
  // Each family loads from /assets/fonts/ (a request to Google would be caught below).
  await page.evaluate(() => Promise.all(['Inter', 'Plus Jakarta Sans', 'Bricolage Grotesque'].map((f) => document.fonts.load(`700 16px "${f}"`))));
  const loaded = await page.evaluate(() => [...document.fonts].filter((f) => f.status === 'loaded').map((f) => f.family.replace(/"/g, '')));
  expect(new Set(loaded)).toEqual(new Set(['Inter', 'Plus Jakarta Sans', 'Bricolage Grotesque']));

  await signIn(page, 'admin');
  await page.goto(url('/admin/dashboard.php'));
  await page.waitForLoadState('networkidle');
  expect(await page.evaluate(() => typeof window.Chart === 'function')).toBe(true);

  // /sitemap.xml is rewritten to sitemap.php by .htaccess; the test server has no .htaccess.
  const sitemap = await request.get(url('/sitemap.php'));
  expect(sitemap.status()).toBe(200);
  expect(sitemap.headers()['content-type']).toContain('application/xml');
  const xml = await sitemap.text();
  expect(xml).toMatch(/<loc>https?:\/\/[^<]+\/<\/loc>/);
  expect(xml).toContain('/privacy.php</loc>');
  expect(xml).not.toContain('/admin/');

  expect(outside).toEqual([]);
  expect(problems).toEqual([]);
});

test('an admin adds a dish with an AI suggestion, reviews it and saves it with its recipe', async ({ page }) => {
  const fs = require('node:fs');
  // The fake AI service answers the next request with this (tests/Support/fake-ai.php).
  fs.writeFileSync(site().aiStateFile, JSON.stringify({ requests: [], replies: [{ status: 200, content: JSON.stringify({
    description: 'Crispy pork belly over garlic rice with liver sauce.',
    category: 'Chicken & Pork Bowls',
    price: 199,
    recipe: [{ ingredient: 'Rice', quantity: 250 }, { ingredient: 'Pork', quantity: 700 }, { ingredient: 'Packaging', quantity: 1 }],
    missing_ingredients: ['Liver Sauce'],
  }) }] }));
  const problems = watchForPageErrors(page);
  await signIn(page, 'admin');
  await page.goto(url('/admin/menu.php'));
  await page.getByRole('button', { name: 'Add menu item' }).click();
  const dialog = page.locator('[data-menu-add-dialog]');
  await dialog.locator('#new-menu-name').fill('Lechon Kawali Bowl');
  await dialog.locator('[data-ai-notes]').fill('crispy pork belly, liver sauce');
  await dialog.getByRole('button', { name: 'Suggest with AI' }).click();

  const result = dialog.locator('[data-ai-result]');
  await expect(result).toContainText('Suggested by 127.0.0.1 · fake-chef');
  await expect(result).toContainText('Liver Sauce');
  await expect(result).toContainText('Pork: More than usual');
  await expect(dialog.locator('#new-menu-description')).toHaveValue('Crispy pork belly over garlic rice with liver sauce.');
  await expect(dialog.locator('#new-menu-price')).toHaveValue('199.00');
  await expect(dialog.locator('#new-menu-category option:checked')).toHaveText('Chicken & Pork Bowls');
  const amount = (name) => dialog.locator('[data-recipe-row]').filter({ hasText: name }).locator('input');
  await expect(amount('Rice')).toHaveValue('250');
  await expect(amount('Rice')).toHaveClass(/is-ai-filled/);
  await expect(amount('Pork')).toHaveClass(/is-unusual/);
  await expect(amount('Beef')).toHaveValue('0');

  // The admin corrects the odd amount, then saves.
  await amount('Pork').fill('180');
  await expect(amount('Pork')).not.toHaveClass(/is-unusual/);
  await dialog.getByRole('button', { name: 'Add item', exact: true }).click();
  await expect(page.locator('[data-menu-feedback]')).toHaveText('Menu item saved.');
  await expect(page.locator('[data-menu-item-card][data-name="lechon kawali bowl"]')).toHaveCount(1);
  expect(problems).toEqual([]);
});
