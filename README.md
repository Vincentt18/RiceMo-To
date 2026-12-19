# Rice Mo’To

Rice Mo’To is a PHP 8 / MySQL 8+ ordering, kitchen, delivery, and inventory application. The Apache document root must be `Rice_Moto\public`; keep `src\` and `database\` outside the web root.

## Local setup (XAMPP)

1. Install Node dependencies and generate the production Tailwind stylesheet with `npm install` and `npm run build:css`.
2. Start Apache and MySQL.
3. For a fresh database, import `database\schema.sql`, then `database\seed.sql` using phpMyAdmin or the MySQL CLI. `seed.sql` seeds menu/catalog data only and does **not** create user accounts. Then record the included migrations with `php scripts\migrate.php --baseline` (see *Database migrations*). For an existing database, run `php scripts\migrate.php`.
   The Privacy Notice and Terms (`public/privacy.php`, `public/terms.php`) have been reviewed by Philippine counsel. When the site changes what it collects, who it shares with or how ordering works, update them, raise `PRIVACY_NOTICE_VERSION` / `TERMS_VERSION` in `src/includes/legal_policies.php`, and have the change reviewed.
4. Configure `DB_HOST`, `DB_NAME`, `DB_USER`, and `DB_PASS` in the PHP process environment or ignored `.env` file. The application rejects the MySQL `root` account; use a dedicated account with access only to `rice_moto`.
5. Configure an Apache virtual host with `DocumentRoot "C:/xampp/htdocs/Rice_Moto/public"` and grant access to that directory. Do not expose the repository root as the web root.
6. Ensure PHP has `pdo_mysql` and `fileinfo` enabled and permits outbound HTTPS requests. Delivery routing uses the public OSRM demo service; map tiles are from OpenStreetMap.

For quick local testing you can also run:

```powershell
C:\xampp\php\php.exe -S 127.0.0.1:8085 -t C:\xampp\htdocs\Rice_Moto\public
```

## Database backups

- The Windows backup script is `scripts\backup-database.ps1`. It reads the separate read-only `BACKUP_DB_USER` / `BACKUP_DB_PASS` credentials from the ignored `.env`, writes a compressed SQL dump outside the web root to `%USERPROFILE%\Backups\Rice_Moto`, verifies the compressed stream, and retains 30 days of dumps.
- The local Task Scheduler job `RiceMotoDatabaseBackup` runs daily at 2:00 AM and starts missed runs when available. It uses the current Windows account's interactive logon, so the account must be signed in for the task to run; an elevated administrator must register a service/S4U task if it must run while signed out. Its destination folder is ACL-restricted to the task account, SYSTEM, and local Administrators.
- Create the backup account separately from the app account. For local MySQL, use a unique secret:

  ```sql
  CREATE USER 'rice_moto_backup'@'127.0.0.1' IDENTIFIED BY 'REPLACE_WITH_A_SEPARATE_STRONG_PASSWORD';
  GRANT SELECT, SHOW VIEW ON rice_moto.* TO 'rice_moto_backup'@'127.0.0.1';
  ```

  Set the matching `BACKUP_DB_USER` and `BACKUP_DB_PASS` in `.env`. The script uses a single-transaction dump and stops if triggers, routines, events, or non-InnoDB tables are added, so the backup grants and dump options can be reviewed before those objects are included.
- Restore only into a new, empty database first: decompress a `.sql.gz` archive to a temporary SQL file outside the web root, import it with the MySQL client using a temporary private defaults file, and compare table names and row counts before considering a production restore. A local restore test succeeded with all 19 tables and matching row counts; its temporary database and SQL/config files were removed.
- On production, create the account and scheduled job on the database/application host, adjust the allowed account host, and keep an encrypted off-site copy. These local, ACL-protected dumps do not protect against loss of this computer or disk.

## Production security

- Keep Apache's document root pointed at `public`. PHP disables displayed errors and writes them to `var\log\php-errors.log`, rotating at 5 MiB and retaining five backups; make `var\log` writable by the PHP worker and keep it outside the document root.
- Set `UPTIME_ALERT_EMAIL` in `.env` to the operator address and configure SMTP to receive an email when database connectivity goes down and when it recovers. Set `ERROR_ALERT_EMAIL` to also get an email when the site has a server error (at most one every 15 minutes; blank uses `UPTIME_ALERT_EMAIL`). Configure an external uptime monitor to poll `/health.php`; it returns only a generic status and lets monitoring detect web-server/network outages that cannot be reported by the application itself.
- Use a dedicated database account, never `root`. For a local MySQL server, create it with a unique password and only application-level database privileges:

  ```sql
  CREATE USER 'rice_moto_app'@'127.0.0.1' IDENTIFIED BY 'REPLACE_WITH_A_UNIQUE_STRONG_PASSWORD';
  GRANT SELECT, INSERT, UPDATE, DELETE ON rice_moto.* TO 'rice_moto_app'@'127.0.0.1';
  ```

  Change the account host to match the application server's connection source, then set `DB_USER=rice_moto_app` and the same secret in the ignored `.env` file. Do not commit credentials.
- The application sends an enforced nonce-based Content-Security-Policy. If you add a new third-party script, stylesheet, font, image, or API, explicitly review and allow its origin rather than disabling the policy.
- Configure TLS at the web server or trusted proxy before launch. Set `APP_HTTPS=true` only after HTTPS is active; the app then sends HSTS. For a TLS-terminating proxy, set this only when that proxy forces HTTPS and does not permit plaintext access to the site.

## Shared hosting (InfinityFree and similar)

- **Quick path:** run `powershell -ExecutionPolicy Bypass -File scripts\build-infinityfree.ps1`, then follow [deploy/infinityfree/DEPLOY.md](deploy/infinityfree/DEPLOY.md). It builds upload-ready zip parts and a one-time web installer that imports the database and writes `.env`.

- Prefer a host where the document root can point at `public/`. If the account root (e.g. `htdocs`) must be the web root, upload the whole project there: the root `.htaccess` blocks `.env`, `src/`, `database/`, `var/`, `vendor/`, `scripts/` and `tests/`, and routes all other requests into `public/`. After uploading, confirm that `/.env`, `/database/schema.sql` and `/var/log/php-errors.log` return 403/404.
- Without shell access, create the first administrator with `/setup-admin.php` (see *Create your first administrator*), or generate SQL locally and paste it into phpMyAdmin:

  ```powershell
  C:\xampp\php\php.exe database\create_admin.php --sql --name="Your Name" --email="you@gmail.com" --phone="09170000000"
  ```

  Omit `--password` to be prompted (the questions go to the terminal, not into the SQL). To avoid copying from a wrapped terminal, add `--out=admin.sql`: the SQL is saved to that file (UTF-8, never inside `public/`) to open and copy from. Don't use `> admin.sql` in Windows PowerShell, which saves UTF-16. In phpMyAdmin, click the app database (`if0_…_db`) on the left first, then paste everything into its **SQL** tab and click **Go**: the last result shows the account with role `admin`. Delete `admin.sql` afterwards (it contains a password hash). In PowerShell, put a password typed with `--password` in **single** quotes: in double quotes, a `$` starts a variable and the saved password would differ from the one you typed.
- Delete any one-time setup or diagnostic PHP files from the server once used.
- The PowerShell backup task does not run on shared hosting. Export the database from phpMyAdmin (Export → SQL, gzip) at least weekly and before every deployment, and keep copies off the host.
- Address lookup and routing need the PHP cURL extension or `allow_url_fopen`. Requests identify the site with `APP_URL`, as the OpenStreetMap usage policies require.
- Register a test account on the live site to confirm SMTP works: accounts cannot sign in until their email is verified.
- If the host sits behind a reverse proxy, set `TRUSTED_PROXIES` to its documented IPs so rate limits apply per customer instead of per proxy.
- Online orders left unpaid for 30 minutes are cancelled and their stock returned automatically while the site is in use (no cron needed). To make this happen overnight too, schedule it: on Windows run `powershell -ExecutionPolicy Bypass -File scripts\register-expiry-task.ps1` (task `RiceMotoExpireUnpaidOrders`, every 5 minutes; `-Remove` deletes it); on Linux use cron with `*/5 * * * * php /path/to/Rice_Moto/scripts/expire-unpaid-orders.php`; on hosts without cron, set `CRON_TOKEN` (32+ random characters) in `.env` and have an outside scheduler open `https://YOUR-SITE/api/cron/expire-unpaid.php?token=CRON_TOKEN` every 5 minutes.
- The kitchen board polls every 20 seconds (once a minute in a background tab, so new-order alerts still sound) and prevents overlapping refreshes. Browsers keep sound off until someone taps the page: the board's **🔔 Turn on sound** button shows until then.
- The board's **Sold out** button lets the kitchen mark a dish or add-on (an extra egg, iced tea …) it has run out of. A sold-out dish or add-on can't be ordered (menu, checkout, POS, reorder, chat assistant) until the store's next opening time, when it comes back by itself (`sold_out_until` on `menu_items` and `addons`, `MenuSoldOutService`). It is separate from the admin's *Available* switch in Menu, which hides a dish until an admin turns it back on.
- **Printing** (`staff/print-order.php`, `OrderPrintService`): each kitchen card has **Print ticket** (what to cook, no prices) and **Print slip** (prices, totals; *not an official receipt*), and the POS offers both after each sale, the slip with cash and change (or *GCash · Ref …* for a GCash sale). It prints through the browser to any 58 mm or 80 mm thermal printer installed on the device: set it as that device's printer once, with margins *None* and the roll's paper size. The **Paper** button on the kitchen board and POS switches the device between 58 mm and 80 mm (remembered in a cookie). Opened on its own, the print page is a preview with the same choices.
- **Auto-print** (kitchen board, per device): when on, each order confirmed from then on prints its kitchen ticket once. The server gives each ticket to one device only (`orders.kitchen_ticket_printed_at`, `api/kitchen/print-claim.php`), and a failed print is retried on the next refresh. Browsers show a print dialog every time unless Chrome is started with **kiosk printing**. On the kitchen PC:
  1. Make the thermal printer the Windows default printer.
  2. Create a desktop shortcut to `"C:\Program Files\Google\Chrome\Application\chrome.exe" --kiosk-printing --user-data-dir="C:\RiceMotoKitchen" https://YOUR-SITE/staff/kitchen-board.php` (its own Chrome profile, so the setting works even while other Chrome windows are open).
  3. Open the board from that shortcut, sign in with a **staff** account, print one ticket by hand and choose margins *None* and the roll's paper size (Chrome reuses them), then turn on **Auto-print**.
- **QR table ordering** (`TableService`, `table.php`, **off** until an admin turns it on in **Admin → Tables**). Each table has a QR code with its own secret code. Diners scan it, enter only a name and order; they pay at the counter when they leave.
  - A phone's first order waits in **New** until staff accept it. Its later orders in the same sitting go straight to the kitchen. A phone is recognised by a random cookie, `rm_table_guest`, and only its SHA-256 hash is saved, on the order. Another phone at the table goes through staff again.
  - A table's orders form one bill (`table_sessions`), shown on the kitchen card and ticket as *Table 4*. **Quick POS → Open tables** lists each bill: **Settle** takes the cash (or GCash), marks its orders paid and closes the bill, and **Print bill** prints it with the cash and change. Completing a table order does not mark it paid.
  - **Admin → Tables** adds, renames and stops tables, prints their QR codes (four to an A4 page), and replaces a table's code if a photo of it is misused: the old printed code stops working.
  - The Privacy Notice and Terms cover table orders from version 2026-12-15 (reviewed by counsel; the approved wording is in `docs/qr-ordering-privacy-draft.md`). Change them again, and have the change reviewed, if table ordering starts collecting anything more.
- **Quick POS** (`staff/pos.php`) sells a dish plain with one tap, or with add-ons, a spice level and a quantity through **+ Extras** (priced on the server like checkout). It is paid on the spot, by **Cash** (cash received must cover the total) or **GCash** (an optional reference number, letters and digits). Counter payments keep `payment_method` `cod` and record how they were paid in `orders.paid_via` (`cash`/`gcash`) and the GCash reference in `orders.counter_reference` (`CounterPayment`); **Open tables** can settle a bill the same way. Reports show *GCash at the counter* on its own line, and riders are never asked to remit cash for an order paid at the counter (remittance counts `cod` orders with no `paid_via`).
- **Reports charts** (`assets/js/reports.js`, Chart.js from `assets/vendor/chartjs`): sales trend (net sales bars + orders line) and average order value, best sellers (horizontal bars), categories / order type / payment (donuts, or bars past five parts), plus *When are you busy?* (`ReportService::peakHours`, weekday × hour heatmap in HTML) and *Estimated profit per dish* (`ReportService::dishProfit`: units sold × (current price − recipe cost from `ingredients.cost_per_unit`), add-ons not included). Each chart has a text summary for screen readers, and the tables stay underneath; the daily table is folded away and opened for printing.
- **AI suggestions for new dishes** (`AiClient`, `RecipeSuggester`, `api/admin/menu-suggest.php`): in **Admin → Menu → Add menu item**, **✨ Suggest with AI** fills in the description, category, price and recipe for one serving from the dish name. The AI sees only the ingredient list, the categories and the current recipes and prices (never customer details), may use only existing ingredients in their own units, and its reply is checked: unknown ingredients are listed as missing, impossible amounts are dropped, unusual ones are highlighted. Nothing is saved until the admin clicks *Add item*. Every request is logged in `ai_suggestions` (service, model, time, `ok`/`invalid`/`failed`, and `accepted`/`edited` once the dish is saved). Set it up in `.env`: `AI_BASE_URL` and `AI_MODEL` for any OpenAI-compatible service, plus `AI_API_KEY` where one is needed. That means Ollama on the same computer (`http://localhost:11434/v1`, free and offline, but it can't run on shared hosting), Groq, Google Gemini or OpenRouter (free tiers available; check their terms and limits). `AI_TIMEOUT_SECONDS` defaults to 25; local Ollama on a laptop needs about 120. Blank `AI_BASE_URL` turns it off; the button disappears and the form works as before. The add-dish form also takes the recipe directly, and **Admin → Inventory** adds and edits ingredients with a cost per unit (for the dish's food cost).
  - **How accurate is it?** `php scripts\ai-recipe-eval.php` asks the AI for each of your dishes while hiding that dish's real recipe (it gets the name and the menu description), then scores the answer (`RecipeEvaluation`). It reports precision (suggested ingredients that are right), recall (real ingredients it found), how far off the amounts are and how many are within 20 %, whether the category is right, the price difference and the seconds per dish. Options: `--limit=N`, `--dish=SLUG`, `--no-notes` (name only), `--pause=SECONDS` (for free-tier rate limits). To compare services, change `AI_BASE_URL` / `AI_MODEL` and run it again. Each run saves `var\ai-eval\<date>-<model>-dishes.csv` and `-summary.csv` (open in Excel; the summary rows of several runs make the comparison table). Test requests are logged in `ai_suggestions` as `recipe-eval`, apart from real use.
- **Cashiers and cooks** (`StaffAccess`, `users.staff_position`): on **Admin → Team**, a staff account is *Staff* (kitchen and counter, as before), *Cashier* or *Cook*. Cooks accept new orders, start preparing, mark ready, mark dishes sold out and print kitchen tickets. Cashiers run the POS, settle table bills, print slips and bills, complete, dispatch, reassign and cancel orders, and accept new orders. The kitchen board only shows each person the buttons they may use, and the server refuses the rest. All three are staff accounts, so the 12-hour sign-in and timesheets work the same. Changing someone's position signs them out.
- Kitchen (staff) and rider sign-ins stay active for 12 idle hours, one shift; set `STAFF_IDLE_TIMEOUT_MINUTES` (30–1440) to change it. Admins and customers are signed out after 30 idle minutes, so sign the kitchen tablet in with a **staff** account, not an admin. Sessions are stored in `var/sessions` (must be writable, outside the web root).
- Tests and checks are described under *Tests and checks* below.

## Tests and checks

Install the development tools once with `composer install` and `npm install` (neither is included in the InfinityFree upload). Then:

| Command | What it does |
|---|---|
| `composer test` | Runs every PHP test with PHPUnit: unit tests (`tests\*Test.php`), each older script test (`tests\*_test.php`) in its own PHP process, and the API tests (`tests\Api`). |
| `npm run test:e2e` | Browser tests with Playwright (`tests\e2e`): a customer orders from the menu and the kitchen confirms it, the kitchen marks a dish sold out and back on sale, the counter and kitchen print a slip and a ticket, auto-print prints a confirmed order once, a diner orders from a table QR page and the counter settles the bill, a cook cooks an order but leaves handing it over to the counter, and every main page loads without script errors or Content-Security-Policy blocks. First run once: `npx playwright install chromium`. |
| `composer analyse` | Static analysis with PHPStan (level 6, PHP 8.1–8.5). Issues that existed when it was added are listed in `phpstan-baseline.neon`; only new ones fail. Fixing a listed issue? Run `vendor\bin\phpstan analyse --generate-baseline=phpstan-baseline.neon` to shrink the list. |
| `composer lint` | Syntax-checks every PHP file. |
| `composer check` | Lint, analysis and PHP tests, as CI runs them. |

### The API and browser tests

They run the real site over HTTP, the way a phone or browser would, in an isolated test copy (`tests\Support\TestEnvironment.php`):

- **Database:** `rice_moto_test`, dropped and rebuilt from `schema.sql` + `seed.sql` on every run and emptied before each test. They never touch `rice_moto`. They connect with an account that may create databases and users: by default XAMPP's `root` with no password. Elsewhere set `TEST_DB_HOST`, `TEST_DB_PORT`, `TEST_DB_ADMIN_USER` and `TEST_DB_ADMIN_PASS` (and `TEST_DB_NAME`, which must end in `_test`). The site itself uses a separate MySQL account, `rice_moto_test`, created by the tests with rights on the test database only.
- **Site:** PHP's built-in server with its own settings (`APP_ENV=testing`) and runtime folder in the system temp folder. It never reads `.env`, never writes to `var\`, never sends email (emails are captured so tests can check them), and talks to a fake PayMongo (`tests\Support\fake-paymongo.php`) instead of the real one.
- Without a reachable database the API tests are **skipped** with the reason shown; CI sets `REQUIRE_DB_TESTS=1` so they fail instead. Set `KEEP_TEST_FILES=1` to keep the temp folder (site error log, captured emails, fake PayMongo state) after a run.

What they cover: server-side prices, stock reserved on ordering and returned exactly once on cancelling, out-of-stock and low-stock refusals rolling back the whole order, store hours, promo minimums and use limits, counter cash; the PayMongo checkout amount, webhook signature and replay checks, payments recorded once and only after PayMongo's API confirms them, wrong amounts refused, refunds (in full, once, retried by an admin, or after a late payment); and who may use each API and page, form tokens, deactivated accounts and temporary passwords; the admin store settings, promos, homepage favorites, menu, categories, add-ons and menu photos; and stock received and wastage. `AccessControlTest` fails when a protected endpoint or page is added without being listed there with its roles.

GitHub Actions (`.github\workflows\ci.yml`) runs `composer check` and `composer audit` on PHP 8.5 with a MariaDB 10.11 database, the browser tests, and the syntax check on PHP 8.1 (the oldest PHP the site supports), on every push and pull request. A script test passes when it exits normally and prints "… tests passed."; it can still be run alone, e.g. `C:\xampp\php\php.exe tests\money_test.php`.

## How the code is organised

- **`public\`** holds the pages and API endpoints. They check who is asking, read the input, call a service and show or return the result. They should not contain business rules.
- **`src\services\`** holds the rules. For example, `OrderService` places, cancels and moves orders; `InventoryService` handles stock; `SettingsService` and `MenuCatalogService` handle the admin settings and menu pages; `AuditLog` describes the activity log. Each change runs in one transaction (`Transaction::run`), and a refused change throws an exception whose message is safe to show (see `ServiceExceptions.php`).
- **API endpoints** start with `api_post_endpoint([...roles])`, which checks the role, POST and the form token, and finish with `api_respond(...)`, which turns those exceptions into the right status code (422, 404, 502, or a logged 500). Both are in `src\includes\api.php`.
- To add an endpoint, follow `public\api\orders\cancel.php`, and list the endpoint with its roles in `tests\Api\AccessControlTest.php`.

## Database migrations

Schema changes are SQL files in `database\migrations`, named `YYYYMMDD_description.sql` and applied in name order. Each applied file is recorded in the `schema_migrations` table, so it runs once.

- `composer migrate -- --status` (or `php scripts\migrate.php --status`) lists applied and pending files and changes nothing.
- `php scripts\migrate.php` applies pending files.
- `php scripts\migrate.php --baseline` records every file as applied **without running it**. Use it once on a database that already has every migration: one just created from `schema.sql`, or one kept up to date by hand before tracking existed.

The app account (`DB_USER`) has no `CREATE`/`ALTER` rights, so set an account that does in `MIGRATE_DB_USER` / `MIGRATE_DB_PASS` in `.env` (e.g. a local admin account; for XAMPP `root` works here, though the site itself still refuses it). Without them the script uses `DB_USER`.

To change the schema: add a new migration file **and** make the same change in `database\schema.sql` (fresh installs import `schema.sql` and then baseline, so it must match). Never edit a migration that has already been applied anywhere; add a new one. MySQL applies `ALTER`/`CREATE` immediately, so a file that fails halfway is not recorded: fix the database or the file, then run the migrations again.

On InfinityFree the installer does this for you: on its first run it baselines the database (after its import and upgrade steps), and after that it applies any new migration files in the uploaded package.

## Verification email

Install the Composer dependencies with `composer install`. Composer also autoloads every class in `src\services` and `src\models`: after adding a class file there, run `composer dump-autoload` (the InfinityFree build does this for you). Plain helper functions go in `src\includes` and are loaded by `bootstrap.php`. Configure SMTP in the ignored `.env` file or copy `src\config\mail.example.php` to the ignored `src\config\mail.php`. Never commit either local configuration file. `.env.example` contains placeholders only.

For Gmail SMTP, set `SMTP_HOST=smtp.gmail.com`, `SMTP_PORT=587`, `SMTP_ENCRYPTION=tls`, `SMTP_USER` to the authenticated Gmail account, and `SMTP_PASS` to its App Password (not the normal Google password). Set `MAIL_FROM_ADDRESS` to that same account or a Gmail “Send mail as” alias, and set `MAIL_FROM_NAME="Rice Mo'To"`. `MAIL_REPLY_TO_ADDRESS` defaults to the store contact address. Leave `MAIL_LOGO_URL` blank to use the text wordmark, or set it to the logo's absolute public `https://` URL.

If the store address differs from `SMTP_USER`, add and verify it under Gmail **Settings → Accounts and Import → Send mail as**; otherwise Gmail may rewrite the visible From address.

To create a Gmail App Password:

1. Sign in to the Google Account that will send the emails.
2. Enable 2-Step Verification under **Security** if it is not already enabled.
3. Open **App passwords** in the Google Account Security settings. If the option is unavailable, the account may not be eligible or may be managed by an organization.
4. Create an app password for Rice Mo'To, copy the generated password, and put it in `SMTP_PASS` without sharing or committing it.

Generate a separate verification-code HMAC key and store it in `.env` as `VERIFICATION_CODE_HMAC_KEY`:

```powershell
C:\xampp\php\php.exe -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Keep the same HMAC key across deployments that share the same database; changing it invalidates outstanding verification codes.

## Create your first administrator

Do not use shared/demo credentials. Create your own administrator account with a strong password and your email address.

### Shared hosting without shell access

1. Generate at least 32 random characters and set them as `ADMIN_BOOTSTRAP_TOKEN` in the ignored `.env` file.
2. Visit `/setup-admin.php` over HTTPS, enter the same secret, and submit the administrator details.
3. The page becomes unavailable as soon as an active administrator exists. Remove `ADMIN_BOOTSTRAP_TOKEN` from `.env` immediately after signing in.

The bootstrap route is closed (HTTP 403, with a page saying why) when the secret is missing or shorter than 32 characters, and after the first active admin exists. Setup requests use a CSRF token, limit incorrect-secret attempts for the browser session, and use a database lock to prevent concurrent creation.

### Command line

```powershell
C:\xampp\php\php.exe database\create_admin.php --name="Your Name" --email="you@gmail.com" --phone="09170000000" --password='UseAStrong!Passw0rd'
```

You can also run the script without arguments to be prompted interactively, or provide the password via the `RICE_MOTO_ADMIN_PASSWORD` environment variable. The script requires a valid email address (any provider) and a strong password (at least 12 characters with uppercase, lowercase, number, and symbol). If the email already exists, the account is updated to an active admin with the provided credentials.

Accounts can use any email address. Customer self-registration is available at `/register.php`; customers can also use **Continue with Google** when it is set up.

The fake sandbox payment is available only when both `APP_ENV=development` and `PAYMENT_SANDBOX_ENABLED=true` are set. Keep the flag unset or false outside local development; the server rejects sandbox payment requests when disabled. It does not process a real payment. The public OSRM demo service is not intended for high-volume production traffic; deploy a contracted or self-hosted router before launch.

Delivery fees and rider routing use the server-validated map pin. The typed address must geocode within 1 km of that pin or the order is rejected.

Login throttling blocks an email/IP pair after 5 failed attempts or an IP after 20 failed attempts within 15 minutes. Attempt identifiers are stored as hashes; old records are pruned during failed logins.

Signed-in sessions expire after 30 minutes without a request. Password changes and resets invalidate all other sessions for that account.
The public `.user.ini` sets `session.gc_maxlifetime=1800` so shared-host session cleanup does not remove idle sessions early. Confirm the host loads `.user.ini`; if it does not, configure the same PHP setting through the host control panel.

Verification codes use a keyed hash and expire after 15 minutes. Five incorrect submissions invalidate the code; sending is limited to one code every 60 seconds and five codes per email per Manila day, including the initial registration message.

Forgot-password requests send a separate hashed six-digit reset code when an active account matches the address, while displaying the same response for unknown addresses. Reset codes expire after 15 minutes, allow five attempts, and use the same resend limits. Signed-in users can view `/profile.php` to change their password after confirming the current password.

## Included workflows

- Customer menu, custom add-ons, cart, checkout, map pin, road-route fee estimate, order tracking, printable receipt, and chatbot.
- Staff kitchen board with polling/status progression, rider assignment, and a POS (add-ons, cash or GCash).
- Rider delivery list, route display, photo proof upload, and COD collection/remittance record.
- Admin KPIs, revenue chart, ingredient forecast, stock movement logging, menu/add-on editing, store settings, account roles, and audit-log viewing.

Order totals, promo rules, delivery distance, role permissions, and inventory availability are recalculated or validated server-side. PHP calculates money in integer centavos and stores/transmits exact decimal amounts for the existing DECIMAL columns and clients. Recipe stock is reserved atomically when an order is placed, restored if it is cancelled, and legacy orders are deducted when confirmed. Delivery proof photos are kept under private `src\storage\delivery-proofs`, not in the public asset tree.

Promos have a configurable total-use cap and per-customer cap. A use is counted when an order is placed and freed if that order is later cancelled.
