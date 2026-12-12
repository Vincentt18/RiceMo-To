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
