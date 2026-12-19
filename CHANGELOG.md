# Rice Mo’To UI changelog

## Charts in Reports (2026-12-20)

**For the owner.** **Admin → Reports** now shows charts above its tables:
- **Sales by day** (or month): net sales as bars with paid orders as a line, and a small **average order value** chart. The day-by-day figures fold away under *Show figures by day* (they open by themselves when you print).
- **Best sellers**: the top 10 as horizontal bars.
- **Categories**, **By order type** and **By payment**: donuts with the total in the middle (bars when there are more than five parts).
- **New: When are you busy?** A weekday × hour grid of paid orders, darker when busier, with the busiest hour named, for planning cook and cashier shifts.
- **New: Estimated profit per dish.** Units sold × (menu price − food cost), from each ingredient's cost per unit (Admin → Inventory). Margins under 50% are highlighted. Dishes whose ingredients don't all have a cost yet are listed below it.
- The tables stay under each chart, for the exact numbers, printing and screen readers.

## AI suggestions for new dishes, recipes in the add-dish form, ingredient costs (2026-12-19)

**For the owner.**
- **Recipes when adding a dish.** **Admin → Menu → Add menu item** now has the recipe for one serving, so a new dish can be ordered as soon as it is saved. Before, its recipe had to be set separately in Inventory.
- **✨ Suggest with AI** (only when an AI service is set up in `.env`; see README, *AI suggestions*). Type the dish name, and optionally what's in it. The AI fills in the description, category, price and recipe, using only your own ingredients and matching your current portion sizes. Highlighted fields came from the AI; amounts that look unusual are marked red, and ingredients you don't have are listed. **Nothing is saved until you click Add item.** Works with Ollama on your own computer (free, offline), or with Groq, Google Gemini or OpenRouter. If the AI is off or fails, the form works as before.
- **Add and edit ingredients** in **Admin → Inventory** (name, unit, alert level). Until now they could only come from the starter data.
- **Cost per unit** for each ingredient. The AI suggestion then shows the dish's **food cost and margin**.
- Each AI suggestion is logged (service, model, time taken, and whether you saved it unchanged or edited it), for checking how well it works.
- **AI accuracy test** (`php scripts/ai-recipe-eval.php`): hides each real recipe, asks the AI for it, and reports how many ingredients it got right, how far off the amounts are, the category and price, and the time per dish. Run it once per AI service to compare them; results are saved as CSV files in `var/ai-eval/`.
- Run the new migration `20261219_add_ai_recipe_suggestions.sql` on the live database.

## POS add-ons and GCash at the counter (2026-12-18)

**For the counter.** **Quick POS** can now sell dishes with extras and take GCash.
- **+ Extras** under a dish opens a box to choose add-ons (such as *Fried Egg*), a spice level and a quantity. The prices match the online menu, and sold-out add-ons don't appear. Tapping the dish itself still adds it plain.
- **Cash or GCash.** Choose **GCash** when the customer pays by GCash: there is no cash or change to enter, only the **GCash reference number** (optional) from the customer's receipt. Check that the money arrived in the store's GCash first. The order slip prints *GCash · Ref …*, and the kitchen card says *GCASH · PAID*.
- **Open tables** can settle a table's bill by GCash too: pick *GCash* next to **Settle**. The printed bill says *PAID · GCash*.
- **Reports** list *GCash at the counter* separately from cash, in the payment breakdown and the Excel export.
- **Rider cash.** A delivery paid at the counter (by cash or GCash) is no longer counted as cash the rider must hand over, on the dashboard, the rider's history or the remittance list.
- Run the new migration `20261218_add_counter_payment_reference.sql` on the live database.

## Cashier and cook roles (2026-12-15)

**For the owner.** On **Admin → Team**, a team member can now be a **Cashier** or a **Cook**, as well as *Staff* (kitchen and counter, as before), *Rider* or *Admin*. Existing staff accounts keep doing everything until you change them.
- **Cooks** run the kitchen: accept new orders, *Start preparing*, *Mark ready*, mark dishes and add-ons sold out, and print kitchen tickets. They can't take sales, settle table bills, print customer slips, complete, dispatch or cancel orders. Where it's the counter's turn, their board says *The counter hands this order over.*
- **Cashiers** run the counter: the POS, *Open tables* and settling bills, order slips and bills, accepting new orders, *Complete order*, *Dispatch*, rider reassignment and cancelling. They don't move orders through cooking or mark dishes sold out.
- Each person's kitchen board shows only the buttons they can use, and the server refuses the rest. A cook doesn't see *Walk-in order*. Opening the POS anyway shows *Only a cashier or the owner can do this.*
- The sidebar shows each person's position (*Cook*, *Cashier*). The Team page can filter by Cashier or Cook, or show *All staff*.
- Run the new migration `20261215_add_staff_position.sql` on the live database.

## Privacy Notice and Terms cover table orders (2026-12-15)

**Reviewed by counsel; version 2026-12-15.** The Privacy Notice now covers QR table orders: the name and table recorded, the cookie that recognises the diner's phone for 12 hours (only a hashed copy is saved), who on the team sees table orders, and how a diner without an account can ask for their information. The Terms add *Ordering from your table*: staff check a phone's first order, and the table's bill is paid at the counter. Customers accept the new versions at their next checkout or table order. QR table ordering can now be turned on in **Admin → Tables**.

## QR table ordering, auto-print and sold-out add-ons (2026-12-15)

**QR table ordering (off until you turn it on).** Diners can scan a QR code on their table, enter their name and order from their phone. They pay at the counter when they leave.
- **Admin → Tables:** add and rename tables, print their QR codes (four to an A4 page), stop a table taking orders, and give a table a new QR code if a photo of the old one is misused. **Turn QR ordering on** switches the feature on for the whole store.
- **Staff check first orders.** A phone's first order waits in *New* on the kitchen board until staff accept it. After that, its orders at the same table go straight to the kitchen. A different phone is checked again.
- **One bill per table.** Kitchen cards and tickets show *Table 4* in large type. **Quick POS → Open tables** shows each table's orders and amount due. **Settle** takes the cash and closes the bill, and **Print bill** prints it with the cash and change. Orders still waiting in *New* must be accepted or cancelled first.
- The diner's page shows their orders and how far along each one is (*Waiting for staff*, *Sent to the kitchen*, *Being prepared*, *Ready*, *Served*), and the table's bill so far.
- **Before turning it on**, the Privacy Notice needs a short addition for table orders (a name without an account, and a cookie that recognises the phone). Suggested wording for your lawyer is in `docs/qr-ordering-privacy-draft.md`.

**Auto-print kitchen tickets.** A new **Auto-print** switch on the kitchen board prints each order's kitchen ticket as soon as it is confirmed. Each ticket prints on only one device, even with two kitchen screens. To print without a dialog every time, open the board from a Chrome shortcut with kiosk printing (README, *Auto-print*).

**Sold-out add-ons.** The kitchen board's **Sold out** list now includes add-ons, such as *Fried Egg* or *Iced Tea*. A sold-out add-on disappears from the menu's extras, can't be ordered at checkout or with *Order again*, and comes back at the next opening time. Admin → Menu shows which add-ons the kitchen has marked sold out.

## Fix: administrator SQL for phpMyAdmin (2026-12-15)

**For owners setting up a host without a shell.** `database\create_admin.php --sql` printed its questions (*Password …:*, *Phone number …:*) on the same output as the SQL. Copied or saved with `> admin.sql`, the SQL then started with that text and phpMyAdmin refused it (#1064 syntax error).
- The questions now go to the terminal only, so the output is just the SQL.
- `--phone=` (empty) means no phone, instead of asking anyway.
- The SQL says to select the app database first, and ends with a `SELECT` that shows the account with role `admin`, so you can see that it worked.
- `--out=admin.sql` saves the SQL to a file as UTF-8, to open and copy from (`> admin.sql` in Windows PowerShell saves UTF-16, which phpMyAdmin's Import can reject). It refuses a folder inside `public/`, where the file could be downloaded, and `admin.sql` is in `.gitignore`.
- README: use `--out` rather than copying from a wrapped terminal, and use single quotes for `--password` in PowerShell (in double quotes a `$` in the password is treated as a variable).
- New test: the generated SQL, run as phpMyAdmin would, gives an admin who can sign in, both for a new email and for an existing account.

## Printed kitchen tickets and order slips (2026-12-15)

**For the kitchen and counter.** Orders can be printed on a 58 mm or 80 mm thermal printer.
- **Kitchen board:** every order card has **Print ticket** and **Print slip**. The print dialog opens straight from the board.
- **POS:** after a sale, **Print slip** and **Print kitchen ticket** appear. The slip includes the cash received and the change.
- **Kitchen ticket:** order number, *Walk-in / Pickup / Delivery* in large type, the customer, each dish with quantity and extras in large print, notes, delivery address and payment. No prices.
- **Order slip:** store name, address and phone, the order details, each dish with its price, subtotal, discount, delivery fee, total, payment and *ORDER SLIP – NOT AN OFFICIAL RECEIPT*.
- A cancelled order prints with *CANCELLED* across the top.
- **Paper: 80 mm / 58 mm** on the kitchen board and POS sets the paper width for that device. Opened by itself (`/staff/print-order.php?order=…`), the page is a preview with Print, copy and paper-size buttons.
- Printing goes through the browser, so it works with any thermal printer installed on the tablet or PC. Choose it as the printer once, with margins set to *None*.

**Fix: walk-in sales without a phone number.** The POS treats the phone as optional, but the server refused every counter sale without a valid mobile number. A walk-in, pickup or dine-in sale at the counter now needs no phone. Deliveries still do, so the rider can call, and so do customers ordering online.

## Mark dishes sold out from the kitchen board (2026-12-14)

**For the kitchen.** A new **Sold out** button on the kitchen board opens a list of every dish on the menu, with a search box. Tap **Mark sold out** when the kitchen runs out of something, and **Back on sale** when it's available again. Sold-out dishes are listed first, each with when it will be back (for example *Back at 10:00 AM tomorrow*), and the button shows how many are sold out.

**For customers and the counter.** A sold-out dish shows *Sold out* on the menu and can't be added. Checkout, the POS, *Order again* and the chat assistant all refuse it. If it is already in a cart, placing the order says which dish is sold out.

**Comes back by itself.** A mark lasts until the store's next opening time: marked during business hours, the dish is back at the next opening; marked before opening or after closing, it lasts through the coming session. Staff and admins can both use it, and each change is recorded in the activity log. Admin → Menu shows *Sold out (kitchen)* on the dish while it lasts. The admin's *Available* switch is unchanged and still hides a dish until it is turned back on.

**Update:** run `php scripts\migrate.php` (adds `menu_items.sold_out_until`). The InfinityFree installer applies it automatically.

## Cleaner order card (2026-12-13)

**For customers.** Opening one order (for example right after placing it) no longer draws a beige frame around its card. The highlight ring (`.order-highlight` in `account-pages.css`) sat on a square box around the rounded card, and the page already shows only that order, so it is gone.

## Privacy Notice and Terms approved (2026-12-13)

**For customers.** Philippine counsel has reviewed both pages, so the *Draft for review* notice is gone. The text and versions (`2026-12-13`) are unchanged. The README now says to update and re-review them, and raise their versions, whenever the site changes what it collects, who it shares with or how ordering works.

## Delivery photos kept for 90 days; legal pages finalized for review (2026-12-13)

**For owners and riders.**
- **Delivery proof photos are deleted automatically 90 days after the delivery**, as the Privacy Notice now says (`DeliveryProofRetention`). Only the photo goes: the delivery record, the rider and the cash handover stay, so reports and the dashboard are unchanged. It runs when an admin opens the dashboard (at most once a minute) and from the scheduled clean-up (`scripts/expire-unpaid-orders.php`, `api/cron/expire-unpaid.php`).
- Once a photo is deleted, Admin → delivery proof says so instead of showing a broken image, the photo address answers “deleted after 90 days” (HTTP 410), and the rider’s history shows *Photo deleted after 90 days* instead of the link.

**Privacy Notice and Terms** (decided by the owner):
- Rice Mo’To is the registered business name; the “still to be confirmed” notes are gone.
- Orders, payments and refunds are kept 5 years (the tax record period); delivery photos 90 days.
- The Terms keep the allergy notice and drop “portions may vary”, the promise to make a wrong order right, and account suspension. Telling the store about a problem with an order stays, without a promised outcome.
- Both still say *Draft for review* until Philippine counsel has reviewed them.
- The homepage reviews stay: they are real customer reviews.

## Fonts and scripts served from the site, and a sitemap (2026-12-13)

**For customers.** Pages no longer load anything from Google Fonts or jsDelivr, so they don’t wait on those services and customers’ browsers don’t contact them.
- **Fonts:** Inter, Plus Jakarta Sans and Bricolage Grotesque are in `public/assets/fonts/` (variable fonts from Fontsource, Latin and Latin Extended, SIL Open Font License files included) and declared in `assets/css/fonts.css`. All page headers (`head.php`, `admin-head.php`, `rider-layout-start.php`) load it and preload the main Inter file.
- **Scripts:** GSAP 3.12.5 (with ScrollTrigger) is in `public/assets/vendor/gsap/` and Chart.js 4.4.1 (admin dashboard) in `public/assets/vendor/chartjs/`, the same versions as before.
- **Stricter Content-Security-Policy:** pages may now load scripts, styles and fonts only from the site itself. `cdn.jsdelivr.net`, `fonts.googleapis.com` and `fonts.gstatic.com` are no longer allowed.
- **Privacy Notice:** no longer lists Google Fonts or jsDelivr.
- **Sitemap:** `/sitemap.xml` (built by `public/sitemap.php` from `APP_URL`) lists the home page, Privacy Notice and Terms for search engines. Both `.htaccess` files route it.
- **Fix: browser libraries are now in git.** `.gitignore` ignored every folder named `vendor`, so `public/assets/vendor/leaflet` (the map library) was never committed and a fresh clone had no maps. It now ignores only Composer’s top-level `/vendor/`, and Leaflet, GSAP and Chart.js are committed.
- New browser test: no requests to Google Fonts or jsDelivr, all three fonts load, GSAP and Chart.js work, and the sitemap lists only public pages with full addresses.

## Privacy Notice and Terms rewritten to match the site (2026-12-13)

**For customers.** Both pages now describe what the site actually does. They are still marked *Draft for review* until the business confirms its registered name and a lawyer reviews them.
- **Privacy Notice:** adds PayMongo, Google sign-in, Google Fonts, jsDelivr, OpenRouteService and MapTiler, the email provider and hosting, delivery proof photos, ratings, order emails (and how to turn them off), what is kept on your device, what our team and riders see, the legal reasons for each use, the rights under the Data Privacy Act with a link to the National Privacy Commission, and how long things are kept. It removes the old line saying there is no live payment processor.
- **Terms:** adds paying online through PayMongo, automatic cancellation of orders unpaid after 30 minutes, automatic full refunds when a paid order is cancelled (usually 5–10 business days), how delivery fees and the 1 km pin rule work, store hours, promo code limits, ratings, problems with an order, allergies, and Philippine law. It removes the old lines saying online payment is only a demo and there are no refunds.
- Both versions are now `2026-12-13` (`legal_policies.php`), so new sign-ups and orders record that they accepted the new text.

## Link previews, a lighter logo, a “Page not found” page and robots.txt (2026-12-13)

**For customers.**
- **Link previews.** Sharing the site in Messenger, Facebook or Viber now shows a photo of the dining room, the page title and a short description. Search engines get the same description. The tags are in `head.php`; a page can set its own `$pageDescription` (Privacy Notice and Terms do). The preview image is `assets/images/share-preview.jpg` (1200 × 630). It needs `APP_URL` set to the live address, which the installer already does.
- **Lighter logo.** `rice-moto-seal.png` is now 320 × 320 (61 KB instead of 297 KB) and is still sharp where it is shown largest (160 px on sign-in). Every page loads it, so each first visit is about 235 KB lighter. The service worker version is now `rm-2026-12-13-1`.
- **“Page not found” page.** Mistyped or old addresses show `public/404.php` (with buttons to the menu, Track Order and the home page) instead of the host’s generic error. It doesn’t use the database or any scripts. Both `.htaccess` files set `ErrorDocument 404 /404.php`.
- **`robots.txt`.** Search engines may list the public pages and menu photos, but not admin, staff, rider, customer, API or account pages.
- New browser test covering the preview tags and image, the 404 page and `robots.txt`.

## Privacy Notice and Terms open in a pop-up (2026-12-12)

**For customers.** Clicking *Privacy Notice* or *Terms* anywhere (footer, sign-in, Create account, Continue with Google, checkout) now opens it in a pop-up over the page instead of leaving it. What you typed in a form stays there. Close it with **Close**, the **×**, the Esc key or a click outside it. *Open as a full page* opens the usual page in a new tab.
- `assets/js/legal-dialog.js`, loaded by the footer on every page, takes the text from `/privacy.php` or `/terms.php`, so there is still one copy of each policy. If it can't load the text, the link opens the page as before. Ctrl/⌘-click and middle-click still open a new tab.
- `legal-pages.css` now loads on every page (it holds the pop-up's styles), so `$legalPageStyles` is gone.
- New browser test: both policies open over the Create account form, close again, and leave the typed name and the unticked checkbox alone.

**Checkout:** the Name and Phone boxes now line up. Name used to sit lower and look taller, because it was stretched to the height of Phone with its help text (`align-content: start` on `.checkout-page .form-field`).

## Lighter site for free hosting (2026-12-12)

**For customers.** The homepage and sign-in page load faster, especially on mobile data. Photos look the same.
- **Smaller photos.** All photos are now WebP. The images folder went from 20 MB to 1.4 MB: each gallery collage dropped from about 1.1 MB to about 80 KB. `rice-moto-seal.png` and the app icons are unchanged.
- **Unused and duplicate photos removed.** Ten photos that no page used were deleted. `gallery-photo-01.jpg` and `gallery-photo-02.jpg` were copies of `gallery-dining-area` and `about-us-interior`, so the gallery now uses those.
- **Track Order checks for updates every 15 seconds instead of 8** (`REFRESH_MS` in `assets/js/orders/main.js`). This roughly halves the requests from customers watching their order, which matter on hosts that limit requests per day, such as InfinityFree.
- The service worker version is now `rm-2026-12-12-1`, so installed apps drop their cached copies of the old photos.

## No admin page runs SQL itself any more (2026-12-11)

**For developers.** Nothing changes for owners or staff. The new tests below were written first, passed on the old code, and still pass.
- **`AuditLog::record()`** adds an activity log entry. The timesheet export (`admin/staff.php`) and report exports (`admin/reports.php`) now use it. The details they save are the same.
- **`ShiftService::personName()`** gives the name shown in "Sam is timed in."
- **`SettingsService::overview()`** gives the store settings, the promos with their use counts, and the menu items for homepage favorites.
- **`MenuCatalogService::overview()`** gives menu items, categories and add-ons.
- **New tests**, which run over HTTP:
  - `AdminStaffTest` covers timing in and out, adding, correcting and deleting entries, refusals, keeping filters after a change, and the timesheet export with its log entry.
  - `AdminReportsTest` covers each CSV export and its log entry.
  - `AdminMenuTest` and `AdminSettingsTest` each gain a test of what their page lists.

## Team accounts and profile moved into services (2026-12-11)

**For developers.** Nothing changes for customers, staff or owners. The new tests below were written first, passed on the old code, and still pass.
- **`TeamAccountService`** gains two methods.
  - `updateAccess()` changes an account's role and turns its access on or off. It still refuses to remove your own admin access, to leave no active admin, or to change a rider who is still carrying deliveries.
  - `listAccounts()` gives the searchable, paged account list.
  - `TeamAccountService::ALL_ROLES` lists every role. `admin/users.php` no longer runs SQL itself.
- **`ProfileService`** handles name and phone, order update emails, and changing the password. It also reports whether the account has a password and whether it wants order emails. Field errors come back together so the page can show each one next to its field. `profile.php` only keeps the session in step.
- **New tests**, which run over HTTP:
  - `AdminUsersTest` covers role and access changes, sign-out of a changed account, the refusals, team-first ordering, search, the role filter and pages.
  - `ProfileTest` covers details, field errors, order emails, password change with other sessions signed out, a team member's first password, and Google accounts that have no password.

## Inventory and dashboard queries moved into services (2026-12-11)

**For developers.** Nothing changes for owners or staff. The new tests below were written first, passed on the old code, and still pass.
- **`IngredientCatalogService`** now holds deleting an unused ingredient, saving menu-item and add-on recipes, and loading the inventory page's lists, ordered most urgent first. `IngredientCatalogService::stockStatus()` says whether an ingredient is critical, low or healthy. Before, this code sat in `admin/inventory.php`, which now only picks the action and shows the result, like `admin/menu.php`.
- **`DashboardService::summary()`** now gives the owner dashboard's figures: revenue and completed orders for today and yesterday, active orders, cash riders still hold, the 7-day revenue chart, and refunds to make by hand. `admin/dashboard.php` no longer runs SQL itself.
- **New tests**, which run over HTTP:
  - `AdminInventoryTest` covers ingredient deletion and the uses that block it, recipe saving with its limits, page order and access.
  - `AdminDashboardTest` covers each dashboard figure, an empty store, and access.

## Order, settings and menu rules moved into services (2026-12-11)

**For developers.** Nothing changes for customers or staff. The same 46 order, payment and access tests pass before and after the move.
- **`OrderService`** now holds placing an order, cancellation by the customer, and kitchen status changes. Before, this code sat in `api/orders/create.php`, `cancel.php` and `update-status.php`, which now only read the request and call the service.
- **`SettingsService`** (store details, homepage favorites, promos) and **`MenuCatalogService`** (categories, add-ons, menu items and their photos) now hold the logic from `admin/settings.php` and `admin/menu.php`. The pages now only pick the action and show the result. **`AuditLog`** describes activity-log entries; this wording used to be written out in the settings page.
- Stock received and wastage moved into `InventoryService::adjust()`.
- New shared helpers:
  - `api_post_endpoint()` checks the role, POST and the form token.
  - `api_respond()` turns errors into the right status code.
  - `Transaction::run()` commits, or rolls back if anything fails.
  - `ServiceExceptions.php` adds `NotFoundException` (404), `PaymentGatewayException` (502) and `InvalidFieldException` (422 with the field name).
  - 12 endpoints use `api_post_endpoint()` and 6 of them also use `api_respond()`. The others (checkout quote, delivery completion, reorder, pay, payment status, refund) have their own status codes, so they keep their error handling.
- **New tests**, added before the move and passing on the old code:
  - `AdminSettingsTest`, `AdminMenuTest` (including photo upload, replacement and clean-up) and `InventoryAdjustTest`, which run over HTTP.
  - `AdminHelpersTest` checks the audit wording, menu slugs, promo times and contact phones.
- Two small changes:
  - An endpoint that uses `api_respond()` now answers 503 instead of 500 when the database is unreachable.
  - A wrong method now gets an `Allow: POST` header.

## Tests for money, stock, payments and access, plus browser tests (2026-12-11)

**For developers**
- **API tests** (`tests/Api`, 46 tests, part of `composer test`) run the real site over HTTP against an isolated test database (`rice_moto_test`) and a fake PayMongo. They cover ordering (server prices, stock reserved and returned exactly once, rollback when an ingredient runs out, store hours, promo limits, counter cash), the order lifecycle, online payments (webhook signature, replays, amounts, refunds) and access control for every API and page.
- **Browser tests** (`npm run test:e2e`, Playwright): a customer orders from the menu through checkout and the kitchen confirms it; every main page loads without script errors or Content-Security-Policy blocks.
- CI runs both against MariaDB 10.11.
- To run the site in isolation, the app now honours `RICE_MOTO_ENV_FILE` and `RICE_MOTO_VAR_DIR` (process environment only, never `.env`). With `APP_ENV=testing` emails go to `MAIL_CAPTURE_FILE` instead of being sent, and PayMongo calls may go to `PAYMONGO_API_URL`. A live site sets none of these, so nothing changes there.
- Findings: none of the tested money, stock, payment or access rules was broken. Spot checks that the tests catch real breakage: removing the payment-amount check, the pending-only cancel rule, the webhook signature check, or an allowed CSP source each made a test fail.

## Automatic checks (CI), PHPUnit, PHPStan and tracked database migrations (2026-12-11)

**For developers**
- **One command runs every test:** `composer test` (PHPUnit). The 14 existing script tests run unchanged, each in its own PHP process; new PHPUnit tests go in `tests/*Test.php`.
- **Static analysis:** `composer analyse` runs PHPStan at level 6, checking code against PHP 8.1–8.5. The 149 issues found when it was added are listed in `phpstan-baseline.neon` (they were reviewed: none was a live bug), so only new issues fail.
- **Syntax check:** `composer lint`. `composer check` runs lint, analysis and tests together.
- **GitHub Actions** (`.github/workflows/ci.yml`) runs those checks and `composer audit` on PHP 8.5, plus a syntax check on PHP 8.1, on every push and pull request.
- **Tracked migrations:** `scripts/migrate.php` applies new files in `database/migrations` once each and records them in the new `schema_migrations` table (`--status`, `--baseline`). Uses `MIGRATE_DB_USER` / `MIGRATE_DB_PASS` when set, because the app account cannot alter tables. The InfinityFree installer now baselines on its first run and applies new migration files after that; it shares the SQL splitter (`MigrationRunner::splitSql`).
- The InfinityFree build leaves development packages (PHPUnit, PHPStan) out of the upload, builds the upload's autoloader without them, restores the local one afterwards, and now includes `database/migrations`.

**Security**
- PHPMailer updated from 7.2.0 to 7.5.0 (fixes 8 published advisories, including header injection through the Priority property). The minimum is now `^7.5`.

## Scheduled clean-up of unpaid online orders, and runtime files out of git (2026-12-11)

- Online orders left unpaid for 30 minutes can now be cleared on a schedule everywhere, not only while people use the site:
  - Windows (XAMPP): `scripts\register-expiry-task.ps1` registers the task `RiceMotoExpireUnpaidOrders` (every 5 minutes; `-Remove` deletes it).
  - Hosts without cron (InfinityFree): new address `/api/cron/expire-unpaid.php?token=CRON_TOKEN` for an outside scheduler such as cron-job.org. It answers "not found" unless `CRON_TOKEN` (32+ characters) is set and matches, and still runs at most once a minute. The installer creates the token and shows the address when PayMongo is set up.
- `var/log/uptime-state.txt` and the `.lock` files are no longer tracked by git (`.gitignore` now ignores everything in `var/log/` except `.gitkeep`).

## Fix: phones showing old styles after an update (huge Google logo) (2026-12-10)

- Most stylesheets and scripts were linked without a version, so phones kept old cached copies after an update (the host and the app's offline cache both keep `/assets/` files). On the sign-in page this showed the Google logo full-screen, because the cached `login-page.css` predated the Google button.
- Every `/assets/` stylesheet and script is now linked with `asset_url()` (`src/includes/assets.php`), which adds `?v=<last modified time>`: a changed file always gets a new address. The service worker version was bumped so phones drop the old cache on their next visit.
- The Google logo also has a fixed size in the HTML, so it stays small even if styles fail to load.

## Kitchen sound alerts, shift-long staff sign-ins, and code clean-up (2026-12-10)

**For the kitchen and riders**
- **New-order sound that actually plays.** Browsers silence a page until someone taps it, so a freshly opened board used to stay quiet. The Sound button now shows **🔔 Turn on sound** until the first tap, then works as before (Mute / Unmute, now remembered on the device).
- The alert is a "ding-dong" played three times, louder than before, plus a reminder every minute while an order has waited 2+ minutes in **New**. The tab title shows the count, e.g. "(2) New".
- Online orders that aren't paid yet no longer ring (the kitchen can't start them); they ring once paid.
- In a background tab the board now checks once a minute instead of stopping, so alerts still sound.
- The rider app uses the same sound code: "Tap for sound" until the first tap.
- **Kitchen and rider sign-ins last a shift**: 12 idle hours (`STAFF_IDLE_TIMEOUT_MINUTES`, 30–1440). Admins and customers keep 30 minutes. Sessions are kept in `var/sessions` so the host's cleanup can't end them early. Everyone is signed out once when this is deployed.

**For developers**
- Composer autoloads `src/services` and `src/models` (class map); `bootstrap.php` no longer lists 20 `require_once` lines. Helper functions moved to `src/includes/service_helpers.php`. The build regenerates the class map.
- `orders.js`, `checkout.js`, `rider.js` and `kitchen.js` are now ES modules in `public/assets/js/<page>/` with shared code in `public/assets/js/shared/` (HTML escaping, money/dates, API calls, alert sound, clipboard). Pages load them with `js_module('<page>')`, which adds an import map so every module gets a `?v=` version (no stale cached modules after an update).
- An expired form token on an API call now returns JSON (`419`, "Your session has expired. Please refresh the page…") that the page shows, instead of plain text that showed as a generic error.
- Attribute values in rider cards and checkout are now attribute-escaped (a customer name containing quotes could break the card's markup).
- Tests: `tests/session_timeout_test.php`.

## Fix: unpaid online orders now expire even when no staff are signed in (2026-12-10)

- Online orders left unpaid for 30 minutes were only cancelled while staff had the kitchen board open, so overnight or on quiet days their stock stayed reserved. They are now cancelled whenever anyone uses the site (Track Order, the rider app, the kitchen board, or placing a new order), at most once a minute site-wide (`expire_unpaid_online_orders()` in `src/services/PayMongoService.php`).
- Placing an order frees stock held by abandoned orders first, so a new customer isn't told an item is out of stock because of an order that was never paid.
- Each order is still checked with PayMongo before it is cancelled; if PayMongo can't be reached it is kept for a later run. The customer gets the usual "cancelled, no payment was taken" email.
- Optional: where a scheduler exists (XAMPP Task Scheduler, a VPS cron), run `scripts/expire-unpaid-orders.php` every 5 minutes. Not needed on InfinityFree.
- Tests: `tests/paymongo_test.php` now covers expiry (which orders are cancelled, stock returned once, PayMongo unreachable).

## Fix: Reports "Illegal mix of collations" on InfinityFree (2026-12-10)

- InfinityFree creates databases as `latin1`, and the tables didn't name a character set, so they were made `latin1` while the app talks `utf8mb4`. Best sellers then failed with *Illegal mix of collations*, and characters outside latin1 (₱, ’, emoji) could be saved as `?`.
- Every table in `database/schema.sql` (and the installer's own tables) now says `DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`. **Re-running the installer converts existing latin1 tables to utf8mb4** (data kept; characters already saved as `?` can't be recovered).
- The Best sellers query no longer mixes text from different sources, so it works whatever the table encoding.
- Reports now load each part separately: if one part fails, the rest still shows, with the reason under *Technical details* (admin only).

## Continue with Google (2026-12-10)

- **Sign in and sign up with Google.** *Sign in* shows **Continue with Google** and *Create account* shows **Sign up with Google**, above the email form. Optional: set `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET` with the installer's new *Continue with Google* section (see DEPLOY.md); without them the button is hidden.
  - New people pick a Google account, then finish on one short page (`/auth/google-complete.php`): name (prefilled), mobile number, and the Privacy Notice and Terms checkbox. No email code is needed, because Google has already verified the address.
  - People who already have an account with that email are signed straight in, and their Google account is linked to it (any role). If an account for that email was created but never verified, its password is removed and old sessions end, so whoever made it can't get in. An email already linked to a *different* Google account is refused.
  - Uses Google's server-side sign-in (authorization code with PKCE, state and nonce checks; `src/services/GoogleAuthService.php`), so no Google script runs on our pages and the security policy is unchanged. Only name and email are requested.
  - Google-only accounts have no password; Profile explains how to add one with *Forgot password*. The Privacy Notice mentions what Google shares.
  - Database: `users.google_sub` (`database/migrations/20261210_google_sign_in.sql`; the installer adds it). Tests: `tests/google_auth_test.php`.

## Online payments, order updates, installable app, smarter chat, any email (2026-12-10)

- **Sign up with any email address.** Registration, sign-in help, verification, password reset and admin setup used to accept only Gmail. Any valid address now works (Yahoo, Outlook, work email…), up to 190 characters (`is_account_email()` in `src/middleware/auth_guard.php`). Labels now say "Email address".
- **Pay online with GCash, Maya or a card (PayMongo).** Optional: set `PAYMONGO_SECRET_KEY` with the installer's new *Online payments* section (see DEPLOY.md); without it checkout is cash only, as before.
  - Checkout shows **Pay online**. The order is saved (stock reserved), then the customer pays on PayMongo's page for exactly the order total and returns to Track Order, which shows "Payment received". If PayMongo can't make a payment page, the order is undone at once and the customer is asked to try again or pay cash.
  - The order is marked paid by PayMongo's webhook (`/api/payments/webhook.php`, signature checked, then confirmed with PayMongo), by the customer's return to Track Order, or when the kitchen opens it, so it works even where the host blocks webhooks. It is only marked paid when PayMongo reports a paid payment for exactly the order total.
  - The kitchen board shows **ONLINE · PAID** or **ONLINE · AWAITING PAYMENT**, and an online order can't be confirmed until it is paid. Customers get **Pay now** on Track Order to finish or retry. Orders left unpaid for 30 minutes are cancelled and their stock returned.
  - **Refunds:** cancelling a paid online order (by the store, or by the customer while it is pending) refunds it through PayMongo automatically. A payment that arrives after an order was cancelled is refunded too. If a refund fails, Admin → Dashboard shows *Online refunds to finish* with **Try refund again** and **I refunded it in PayMongo**, and the bell shows an alert.
  - Reports list "Online (GCash, Maya, card)" as a payment type. Payment events are in the audit log.
- **Order update emails.** Customers get an email when their order is confirmed, ready for pickup, on the way, delivered/completed (with a **Rate your order** button) or cancelled by the store; cancellations mention the refund when they paid online. Emails are sent after the kitchen's action has finished, so a slow mail server never slows the board. Customers can turn them off in Profile → *Order updates*. Needs SMTP.
- **Phone and desktop notifications.** On Your orders, **Notify me when my order moves** turns on notifications ("Order RM… · On the way with Ben. 🛵") while the site or installed app is open, including in the background. Tapping one opens the order.
- **Install the site as an app (PWA).** Customers can add Rice Mo’To to their home screen (footer: *Install the app*), with shortcuts to Track my order and Menu. Riders get a separate **MoTo Rider** app from the rider portal (*Install app* in the top bar). Static files load from the phone's cache for speed, and a friendly page shows when there is no connection. Pages and order data are never cached, because they hold personal details. Needs https.
- **Smarter chat assistant.** It understands more ways of asking, including Tagalog/Taglish ("magkano tapsilog?", "anong oras kayo bukas", "nasaan na order ko") and small typos. It now answers dish prices and availability, what's on the menu, contact details and location, payment options, and your latest order without typing its number. It also answers from the FAQ, and each answer suggests follow-up questions. There is still no outside AI service and no cost.
- **One FAQ list** (`src/includes/faq.php`) now feeds both the homepage FAQ and the chat assistant, with two new entries: cancelling an order, and which email to use.
- **Database:** `orders.payment_method` gains `online`; new columns `orders.payment_reference`, `paid_via`, `paid_at` and `users.order_emails` (migration `20261210_online_payments_and_order_emails.sql`). **Re-run the installer after uploading.** Until then everything else keeps working, and the email setting on Profile says it will be available after the update.
- Code: `src/services/PayMongoService.php`, `OrderNotificationService.php`, `ChatbotService.php` (rewritten), `src/includes/faq.php`, `public/api/payments/` (`pay.php`, `status.php`, `webhook.php`, `refund.php`), `public/sw.js`, `public/manifest.webmanifest`, `public/rider/manifest.webmanifest`, `public/offline.html`, `public/assets/js/pwa.js`, `public/assets/icons/`. Tests: `tests/chatbot_test.php`, `tests/paymongo_test.php`, plus new cases in `tests/order_status_rules_test.php` and `tests/validation_test.php`.

## Bug fixes (2026-12-09)

- **Stock adjustments could wreck an ingredient's count.** Admin → Inventory accepted any amount (a typo like "1e300" or an extra zero), and the database silently capped it. One change is now at most 1,000,000, amounts are rounded to 3 decimals, and the result must fit what the system can record.
- **The database now runs in strict mode on every connection** (`src/config/database.php`). Numbers that are too large and text that is too long are refused instead of silently changed, and XAMPP now behaves like the live host. Every form was retested with it.
- **Clear limits on admin number fields**, with friendly messages instead of a general error: menu and add-on prices up to ₱100,000; delivery fees up to ₱10,000 and delivery distance up to 500 km; promo discounts and minimum orders up to ₱100,000; recipe amounts up to 1,000,000.
- **New menu items and categories lost their capital letters in their web address IDs (slugs):** "Tapsilog Supreme" became "apsilog-upreme". Fixed, accents are handled ("Bañera" becomes "banera"), and two items with the same name now get "-2", "-3" instead of failing.
- **A pasted menu image link over 500 characters** caused a general error. It now says the link is too long and suggests uploading the photo.
- **Riders got a misleading message** ("Use the proof-of-delivery form…") from the kitchen's order-status service. It is now for staff and admins only, and riders get a plain "Forbidden" before any order is looked up.
- The Profile password form now tells password managers which account the new password is for.
- The menu service now answers "temporarily unavailable" (503) instead of a server error (500) when the database is down.
## Team accounts, daily summary, error alerts, ratings and "Order again" (2026-12-09)

- **Polish:** the dashboard no longer shows low stock and late orders twice. The two alert cards at the top and the "Low-stock items" number card were removed; Today's summary shows both, and the bell still warns about orders waiting over 10 minutes. Customer order dates now read "Dec 9, 4:33 PM" (the year is added for other years) instead of "12/9/2026, 4:33:44 PM". The inventory count says "1 ingredient" instead of "1 ingredients".
- **Admins create staff and rider accounts directly.** Admin → Team → **＋ Add team member**: name, email, optional mobile and role (Staff, Rider or Admin; making an admin asks first). The account is ready at once (no email code) and a **temporary password** (like `K7mP-x4Qa-9vRt`) is shown **once** with a Copy button, together with the sign-in page and email to give the person.
  - On first sign-in they are taken to their Profile page with "Welcome! Choose your own password", and can't use the kitchen board, rider app or admin pages until they do. Then "Your password is saved. You're all set."
  - **Reset password** on any team member makes a new temporary password and signs them out of every device. Admins change their own password on the Profile page; customers use "Forgot password".
  - New riders start Offline. Creating accounts and resets are in the audit log ("Owner added team member Ben", "Owner made a temporary password for Ben").
- **Today's summary on the dashboard:** four cards: **Sales** (net sales, paid orders, average, best seller, today's customer rating), **On shift now** (who is timed in and since when), **Low stock** (ingredients at or under their alert level, lowest first) and **Late orders** (open orders older than 20 minutes, oldest first), each with a link to the right page. If one card can't load, the others still show.
- **Error alert emails.** When the live site has a server error (the "Something went wrong" page, an uncaught error or a crash), the admin gets an email: when, which page, the kind of error and where in the code. At most one email every 15 minutes; errors in between are counted in the next email. Email addresses and phone numbers are blanked out. Database outages keep their own "down / recovered" emails. Set the address with the installer's new *Error alert email* field (`ERROR_ALERT_EMAIL`); blank uses the downtime alert email. Needs SMTP to be set up. If the email can't be sent, the page still works and the problem goes to the error log.
- **Customers rate their orders.** Completed orders (up to 14 days after) show **Rate this order**: 1 to 5 stars and an optional comment (up to 500 characters). The rating shows on the order with a **Change** button. Admin → Reports has a new **Customer ratings** panel (average, compared with the previous period, how many of each star, latest comments), and the summary CSV includes it.
- **"Order again" (renamed from "Reorder") works when the menu has changed.** Meals that are no longer available are skipped and unavailable extras left off, and the message says which ("Added to your cart at today’s prices. Not on the menu right now: Crispy Porksilog. Extras no longer offered were left off: Extra Chili Oil."). Before, one unavailable item stopped the whole reorder. A spice level the menu no longer offers falls back to Regular. Prices are always today's prices.
- **Database:** new column `users.must_change_password` and new table `order_ratings` (migration `20261209_team_accounts_and_ratings.sql`). The InfinityFree installer adds both: **re-run it after uploading**. Until then, sign-in, the dashboard and orders keep working; ratings just don't show.
- Code: `src/services/TeamAccountService.php`, `DailySummaryService.php`, `ErrorAlertService.php`, `OrderRatingService.php`, `public/api/orders/rate.php`; changes in `public/admin/users.php`, `public/admin/dashboard.php`, `public/admin/reports.php`, `public/profile.php`, `public/api/orders/reorder.php`, `public/assets/js/orders.js`, `src/middleware/auth_guard.php` and `src/includes/error_handling.php` (all server errors now go through `report_error()`). Tests: `tests/team_account_test.php`, `tests/order_rating_test.php`, `tests/error_alert_test.php`.

## Staff time in / time out (2026-12-06)

- **Staff and riders time in and out themselves.** A bar at the top of the kitchen workspace and the rider portal shows "You’re not timed in" or "On shift since 8:02 AM · 2h 15m so far · today 5h 20m", with one **Time in** / **Time out** button (time out asks first). Times come from the server’s clock, not the phone. Double taps or two open tabs can’t create two shifts.
- **Riders:** timing in makes them Online for deliveries (and ends a break); timing out makes them Offline. Deliveries they are carrying stay theirs.
- **New Admin → Staff page** (`/admin/staff.php`, admins only):
  - **Working now:** every staff member and rider with their status (on shift since…, or last time out), hours today, and Time in / Time out buttons for when someone forgets. Shifts open over 14 hours are highlighted ("did they forget to time out?"), and the bell shows a reminder.
  - **Timesheet** for any period (same choices as Reports) and person: totals per person (days worked, shifts, total and average time) and every entry with time in, time out and hours. Overnight shifts count on the day they started.
  - **Corrections:** "Correct" changes an entry’s times or deletes it; "Add missed entry" adds one. A reason is required and shown on the entry ("Changed by Ana: forgot to time out"). Entries can’t overlap, be in the future, or be longer than 24 hours.
  - **Export to Excel (CSV)** with hours in decimals (7.50) for payroll, plus totals per person.
- Every time in/out, correction, deletion and export is in the audit log ("Ana timed in", "Owner corrected a time entry for Ben").
- **Database:** new table `staff_shifts` (migration `20261206_add_staff_shifts.sql`). The InfinityFree installer adds it to existing databases: re-run it after uploading.
- **Clearer "no access" page:** opening a page your role can’t use (for example a rider opening Admin → Reports) used to show a bare "Forbidden". It now says who is signed in and with which role, links to that person’s own home page, and has a "Sign out and use another account" button (`src/includes/forbidden-page.php`).
- Code: `src/services/ShiftService.php`, `public/api/staff/shift.php`, `src/includes/shift-bar.php`, `public/assets/js/shift-clock.js`, `public/assets/css/shift-bar.css`, `public/admin/staff.php`, `public/assets/js/staff.js`. Tests: `tests/shift_test.php`.

## Sales reports for admins (2026-12-06)

- **New Admin → Reports page** (`/admin/reports.php`, admins only; staff get "forbidden"). Pick Today, Yesterday, Last 7 days, Last 30 days, This month, Last month, or your own dates (up to 366 days). Impossible or missing dates show a message and fall back to the last 7 days.
- **Sales summary:** net sales, orders, average order, item sales, discounts and delivery fees, each compared with the previous period of the same length (for months, the previous month). Sales use the dashboard rule: paid orders that weren’t cancelled, by the day they were placed. A sales-by-day table (by month for periods over 62 days).
- **Best and slow sellers:** items ranked by quantity sold with revenue and share (top 10, "Show all" for the rest), slow sellers, menu items not ordered at all, revenue by category, and add-ons sold. Items since removed from the menu are still counted and marked "no longer on the menu".
- **Breakdowns:** by order type (Delivery, Pickup, Dine-in), by payment (Cash, Online), and cancellations: orders placed, cancelled with rate and value, orders still open, plus a warning when completed orders are still unpaid.
- **Export and print:** "Export to Excel (CSV)" downloads a summary, an item list or an order list (opens correctly in Excel, including ₱ and accents). Cells that a spreadsheet could run as formulas are neutralized. Each export is recorded in the audit log. "Print" gives a clean page without the menu or buttons.
- Code: `src/services/ReportService.php`, `public/admin/reports.php`, `public/assets/js/reports.js`. Tests: `tests/report_test.php`.

## Map services you can switch, Leaflet served from the site (2026-12-05)

- **Leaflet is served from the site** (`public/assets/vendor/leaflet/`, version 1.9.4, files checked against the official checksums). Maps no longer depend on unpkg.com, and unpkg has been removed from the Content-Security-Policy. Every map page now loads it through `src/includes/map_config.php` (`map_styles()`, `map_scripts()`).
- **Delivery distances can use OpenRouteService.** When `ORS_API_KEY` is set, it is tried first, then OSRM (`OSRM_URL`, or the free demo server), then the straight-line estimate, so checkout never stops. The key is sent in a header, never in a URL.
- **Map images can come from MapTiler** (`MAPTILER_API_KEY`), or from any https tile address (`MAP_TILE_URL` + `MAP_TILE_ATTRIBUTION`). Without these, OpenStreetMap is used as before.
- **The installer has an optional "Maps" section** for both keys, so re-running it doesn't wipe them. DEPLOY.md explains how to get free keys.
- **The menu page's delivery-area check and the walk-in (POS) map** now get distance and fee from the new `GET /api/delivery/estimate.php` (20 checks a minute per visitor). They used to call the OSRM demo server from the browser. Their estimates now match checkout exactly, including the outage fallback. OSRM was removed from the browser's allowed connections.
- New tests: `tests/map_config_test.php`, plus provider tests in `tests/delivery_estimate_test.php`.

## Route maps for riders and customers, alert chime (2026-12-05)

- **Riders see the route on each delivery card:** a map from the kitchen (R) to the customer (⌂), the road route the fee was based on, and the distance and travel time. "Open in Maps" stays for turn-by-turn directions. Maps survive the 15-second refresh without losing the rider's zoom.
- **Customers can track their delivery:** while an order is out for delivery, the order card shows "Out for delivery with Juan" (first name only), "Arriving around 10:20 PM · about 5 min left" (updated every 30 seconds), and the route map.
- **Travel times use the slower of two estimates:** the routing service's figure (car speed) and a motorbike estimate (25 km/h, at least 5 minutes), so customers aren't promised too much.
- **Route storage:** the route is saved on the order when it is placed, in new column `orders.delivery_route_json` (migration `20261205_add_delivery_route.sql`, also added by the installer). Older orders, and orders placed while the routing service was down, show a dashed straight line instead.
- **Bell chime and pop-ups:** the bell plays a short chime when something needing action appears, such as a new order, a late order, or a delivery waiting for a rider. It also works when the tab isn't in front. "Turn on pop-ups" in the bell panel enables browser notifications, shown when the tab is in the background; clicking one opens the right page. "Sound on/off" is remembered per browser. Loading a page never chimes, and on the kitchen board the bell doesn't repeat the board's own new-order beep. Pop-ups need HTTPS.
- **Fixed:** on phones, order cards on "Your orders" were wider than the screen, because the delivery progress bar stretched the whole page sideways. Now only the progress bar scrolls.
- New shared files: `public/assets/js/route-map.js` and `public/assets/css/route-map.css`. Route save/read tests are in `tests/delivery_estimate_test.php`.

## Delivery route line on the checkout map (2026-12-05)

- **The checkout map now draws the route from the kitchen to the customer's pin**, along the roads the distance and fee are based on, and zooms to show the whole trip. It re-zooms only when the pin moves, so changing a promo or the cart doesn't undo the customer's own zoom.
- If the routing service (OSRM) is down and the distance is estimated, a dashed straight line is shown instead. The line is removed for Pickup and Dine-in.
- `DeliveryService` asks OSRM for the route shape and returns it as `route_path` in the checkout quote. Long routes are cut to 300 points. Covered in `tests/delivery_estimate_test.php`.

## Working notifications bell (2026-12-05)

- **The bell in the admin and kitchen top bar now shows live alerts** instead of a fixed message. Alerts: orders waiting over 10 minutes, deliveries ready for a rider (marked urgent when no rider is available), new orders to confirm, and orders ready for pickup. Admins also see low-stock ingredients and cash still to collect from riders. Each alert links to the page where it can be handled.
- A red badge counts the items that need action. Pickup and cash reminders don't count toward it. The list refreshes every 30 seconds, when the bell is opened, and when the tab becomes visible again.
- On phones the panel spans the top bar instead of running off the screen.
- The alerts come from `src/includes/admin_notifications.php` and `GET /api/admin/notifications.php` (staff and admin only). Polling doesn't count as activity, so an idle tab still signs out after 30 minutes.

## Bug fixes from the system review (2026-12-05)

- **Counter cash orders now count as revenue.** Completing a takeout or dine-in cash order on the kitchen board now marks it paid, so it appears in the dashboard revenue. Older completed orders are corrected by migration `20261205_fix_proof_fk_and_counter_payments.sql` (also run by the installer).
- **Reassign a delivery.** Kitchen cards for orders out for delivery have **Reassign rider**, which lists the other available riders with their workload. The old rider loses access and the new one sees the order. Each reassignment is logged, and delivery times are measured from the latest assignment.
- **A rider carrying deliveries can't be deactivated** (or have their role changed) until those deliveries are reassigned. Before, their orders could get stuck for good.
- **The server checks status changes itself** instead of relying on the kitchen screen: a delivery can't be sent out without a rider, and takeout or dine-in orders can't be sent out at all. The rules are in `src/services/OrderStatusRules.php`.
- **Delivery checkout survives a map-service outage.** If OSRM fails, the distance is estimated as straight-line distance × 1.3, and the 15 km service-area limit still applies.
- **The Team page reaches every account.** Search and role filtering now run on the whole database, with 50 accounts per page, and team members are listed before customers. It used to show only the newest 300 accounts.
- **Deleting an order also deletes its delivery proof.** The rider link deliberately still blocks deletion: riders are deactivated, not deleted.
- **New tests:** `tests/order_status_rules_test.php` and `tests/delivery_estimate_test.php`.

## Kitchen and rider workflow (2026-12-05)

- **Rider workload on the kitchen board:** "Assign rider" lists each rider with their active delivery count ("free", "1 active delivery"), least busy first, with a ★ on the least busy rider. Riders on a break appear greyed out with minutes left. The list refreshes on every poll. Dispatched orders show which rider has them.
- **Break timer:** Riders tap **Break** in the header and pick 15, 30, 45 or 60 minutes. While the break runs, the header shows a live countdown and "Back at" time, and the kitchen can't assign them (enforced in `update-status.php`). When the time is up they're Online again automatically. This is decided by the database clock (`users.rider_break_until`, migration `20261205_add_rider_break_until.sql`, also added by the installer), so it works even if the phone is off. "End break" stops it early. The shared rules live in `src/includes/rider_availability.php`.
- **Delivery history:** Today / Last 7 days / Last 30 days / All time filters. Four stats: deliveries, average delivery time, cash collected, and cash still to remit (all time). Deliveries are grouped by day, and each card shows the address, item count, delivery time and payment status, with "View proof photo" (riders can open only their own). "Show older deliveries" loads 20 at a time.
- **Phones:** the rider header now hides the name and status note below 560 px. The old ≤430 px rule never applied because it was nested inside a desktop media query.

## Finished half-built features (2026-12-05)

- **Category order is saved:** Dragging or using the arrow buttons on Admin → Menu now saves the order to `categories.sort_order` automatically (one request per burst of changes). The customer menu shows categories in that order. If saving fails, the previous order is restored.
- **Rider Online/Offline is saved on the server:** New column `users.rider_online` (migration `20261205_add_rider_online.sql`; the InfinityFree installer adds it to existing databases). Riders switch it from the header, and it is saved through `POST /api/deliveries/availability.php`. Offline riders are hidden from the kitchen board's "Assign rider" list (refreshed on every poll), and `update-status.php` refuses to assign them. Going offline does not take away deliveries already assigned.
- **Menu photo upload:** The add and edit item dialogs accept a JPG, PNG or WebP photo up to 5 MB, or an HTTPS link as before. Photos are stored in `public/uploads/menu/` with random names. Replaced or deleted photos are removed. The upload checks live in `src/includes/image_upload.php`, which delivery-proof uploads now use too. `public/uploads/.htaccess` blocks scripts in that folder, and the build script leaves local uploads out of the package.


## Rider portal — steps 1–2

- **Shared rider layout:** Added a dedicated charcoal header, name and device-only availability preference, mobile-safe Deliveries/History/Profile tabs, shared rider tokens, cards, buttons, dialogs, and toasts. Rider pages avoid the public navigation, cart, footer, and chat.
- **Deliveries:** Reworked the active delivery list for mobile, with live/manual refresh, new-assignment sound/vibration and mute, expandable order items, COD/paid labels, a progress stepper, call/Maps/copy actions, and a confirm-plus-proof-photo flow using the existing completion endpoint.

### Rider assumptions and missing data

- Only `public/rider/deliveries.php` exists; rider profile remains on the existing `/profile.php` route. No route was added.
- ~~Online/Offline was device-local.~~ Superseded 2026-12-05: it is now saved on the server and controls assignment.
- The current API returns active `out_for_delivery` orders and status-history timestamps; sorting uses the dispatch (`out_for_delivery`) timestamp, with order creation time as fallback. Pickup is not separately recorded, so the stepper marks that step as untracked.
- Completed-delivery history and remittance totals are not returned by the rider API. The History tab is a placeholder until an existing-data endpoint can provide completed deliveries, completion times, and COD remittance status.

## Owner workspace

- **Shared workspace:** Added the responsive admin/chef shell, sidebar, top bar, profile menu, toast region, and shared design tokens/components. Admin pages no longer use the public footer or chat widget.
- **Dashboard:** Added greeting, actionable alerts, KPI cards, revenue chart/empty state, compact ingredient forecast with details, and COD remittance state.
- **Kitchen board:** Added live status, elapsed timers, wait/late indicators, sound/mute and large-text controls, and per-column empty/loading states.
- **Inventory:** Prioritized critical/low stock, added level meters, search/status filters, row actions, stock-movement drawer, and collapsible recipe/activity sections.
- **Menu:** Added searchable/filterable menu cards, availability switches, item dialogs with image preview, and category/add-on management with delete confirmation.
- **Team:** Added account search/role filters, inline role badges, autosave feedback, and administrator-change confirmation.
- **Settings & audit:** Grouped store settings into tabs, added the open-for-orders switch, audit filters/readable activity descriptions, and grouped promotions.
- **Profile & accessibility:** Added password visibility controls and a strength hint; improved responsive layouts, keyboard focus, dialog behavior, and live feedback.
- **Public navigation:** Corrected the section highlight so it follows the content currently in view.

## Assumptions and limitations

- The kitchen board is served at `public/staff/kitchen-board.php`; there is no separate `/chef` route in this project.
- Category reordering is a local preview only because the current backend has no category-sort action. Existing form actions, field names, routes, and database schema are retained.
- Settings form validation remains authoritative on the server; the tabbed form bypasses browser-native validation so hidden required fields do not block saving.
