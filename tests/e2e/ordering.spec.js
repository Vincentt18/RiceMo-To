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

// Every main page loads without script errors or CSP blocks (the CSP is strict: a new script,
// style or font from another site breaks a page silently unless it is allowed).
const pages = [
  { role: null, paths: ['/index.php', '/login.php', '/register.php', '/privacy.php', '/terms.php'] },
  { role: 'customer', paths: ['/customer/checkout.php', '/customer/orders.php', '/profile.php'] },
  { role: 'staff', paths: ['/staff/kitchen-board.php', '/staff/pos.php'] },
  { role: 'admin', paths: ['/admin/dashboard.php', '/admin/menu.php', '/admin/inventory.php', '/admin/reports.php', '/admin/staff.php', '/admin/users.php', '/admin/settings.php'] },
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
