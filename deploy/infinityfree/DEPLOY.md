# Deploy Rice Mo'To to InfinityFree

About 15 minutes. You need: an InfinityFree account with a domain, and a Gmail account with an App Password (for verification emails).

## 1. Build the package (on your PC)

```powershell
cd C:\xampp\htdocs\Rice_Moto
powershell -ExecutionPolicy Bypass -File scripts\build-infinityfree.ps1
```

This creates in `dist\`:

- `rice-moto-infinityfree-part1.zip` (about 2 MB): the whole site. If the site ever grows past InfinityFree's 10 MB upload limit, the build splits it into `-part2.zip` and so on; upload every part.
- `INSTALLER-URL.txt`: your **private** installer address (`/install-<random>.php`). A new random one is made on every build.

## 2. Create the database (InfinityFree control panel)

1. **MySQL Databases** → create a database (e.g. `ricemoto`). Its full name becomes `if0_XXXXXXXX_ricemoto`.
2. Note these values from that page:
   - **MySQL Hostname**, e.g. `sql123.infinityfree.com` (**not** `localhost`)
   - **MySQL Username**, e.g. `if0_XXXXXXXX`
   - **MySQL Password**: under **Account details** → *Show password*. This is the hosting account password, **not** your InfinityFree login.
3. You do **not** need to import anything in phpMyAdmin. The installer does it.

## 3. Upload the files

1. Open the **File Manager** and go into **`htdocs`**.
2. Delete InfinityFree's default `index2.html`. If you deployed before, also delete the old `public`, `src`, `vendor`, `database` folders. **Keep the old `.env`** if you want to keep your settings.
3. For **each** part zip: **Upload** → choose *Upload & Unzip* (or upload, then right-click → *Extract*) **into `htdocs` itself**.
4. Check the layout. It must be exactly:

   ```
   htdocs/.htaccess
   htdocs/public/index.php
   htdocs/src/…
   htdocs/vendor/…
   htdocs/database/infinityfree_import.sql
   ```

   Not `htdocs/rice-moto/public/…`. If you see an extra folder level, move its contents up.

## 4. Run the installer

1. Open `https://YOUR-DOMAIN/install-<random>.php` (the address from `INSTALLER-URL.txt`).
2. **Server check:** every row should show ✔.
3. Fill in the MySQL values from step 2, your website address and your Gmail SMTP details, then click **Test connection, import database & save**.
   - If MySQL is wrong, you'll see the exact MySQL error and how to fix it. Correct the field and submit again.
   - It's safe to submit more than once. Existing tables and data are never deleted.
4. Copy the **setup secret** it shows, open `/setup-admin.php`, paste it, and create your administrator account (your email address, strong password).
5. Sign in at `/login.php`.
6. Go back to the installer and click **Delete installer**. (Or delete `htdocs/public/install-*.php` in the File Manager.)

## 5. After it works

- **HTTPS:** in the control panel go to **SSL Certificates** and install the free certificate. Once `https://` loads, run the installer again with an `https://` website address (or edit `.env`: `APP_URL="https://…"`, `APP_HTTPS="true"`), and uncomment the two *force HTTPS* lines in `htdocs/.htaccess`.
- **Security check.** These must show an error page, not file contents: `/.env`, `/database/infinityfree_import.sql`, `/var/log/php-errors.log`, `/src/config/database.php`.
- **Page not found.** Open a made-up address such as `/no-such-page`. You should see Rice Mo'To's own "We couldn't find that page" with a *See the menu* button. If you see InfinityFree's error page instead, check that `htdocs/.htaccess` was uploaded, or set `/404.php` under *Custom Error Pages* in the control panel.
- **Link preview.** Once `https://` works, paste your site address into Facebook's Sharing Debugger (developers.facebook.com/tools/debug) and press *Scrape Again*. It should show the dining-room photo, the title and the description. If the photo is missing, check that `APP_URL` in `htdocs/.env` is your real `https://` address. Facebook caches previews, so scrape again after changing it.
- **Google search (optional).** Once `https://` works, open `/sitemap.xml`: it should list your home page, Privacy Notice and Terms with your real address (if not, check `APP_URL` in `htdocs/.env`). Then add your site in Google Search Console (search.google.com/search-console), and under *Sitemaps* submit `sitemap.xml`. If `/sitemap.xml` shows "Page not found", submit `sitemap.php` instead.
- **Email:** register a test customer. The verification code must arrive. If it doesn't, check the Gmail App Password (16 letters, no spaces needed).
- **Error alert email (recommended):** in the installer's *Error alert email* field, enter the address that should be told when the site has a server error. You get at most one email every 15 minutes. Blank uses the downtime alert email. SMTP must be set up.
- **Team accounts:** add staff and riders in Admin → Team → *Add team member*. Give them the temporary password privately; they choose their own when they first sign in.
- **Backups:** phpMyAdmin → Export → SQL, at least weekly and before every update.
- **Maps (recommended once you have regular orders).** Out of the box the site uses free OpenStreetMap demo services: OSRM for delivery distances and openstreetmap.org for map images. They are fine for testing, but they have no uptime promise and have fair-use limits. Both of these have free plans:
  - **Delivery distances:** create a free account at openrouteservice.org, copy your API key, and paste it into the installer's *OpenRouteService API key* field. If that service fails, the site falls back to OSRM, then to a straight-line estimate, so checkout never stops.
  - **Map images:** create a free account at maptiler.com, copy your API key, and in MapTiler's key settings allow only your website address. Paste it into the installer's *MapTiler API key* field.
  - Re-run the installer to save the keys (blank keeps a saved key, `none` removes it). Leaflet, the map library, is served from the site itself, so no outside library service is needed.
- **Online payments (optional): GCash, Maya and cards through PayMongo.** Without a key, customers pay cash only.
  1. Create an account at paymongo.com. You can test right away; live payments need PayMongo to approve your business (they ask for ID and business documents).
  2. In the PayMongo dashboard open *Developers → API keys* and copy the **secret** key (`sk_test_…` while testing). Paste it into the installer's *PayMongo secret key* field and re-run it. Checkout now shows **Pay online**.
  3. Place a test order with *Pay online*. On PayMongo's test page choose GCash and press *Authorize*. You return to Track Order, which shows "Payment received", and the kitchen board shows **ONLINE · PAID**. The kitchen can't confirm an online order until it is paid.
  4. Optional webhook (faster updates): *Developers → Webhooks → Create*, URL `https://YOUR-SITE/api/payments/webhook.php`, event `checkout_session.payment.paid`. Paste its secret (`whsk_…`) into *PayMongo webhook secret*. InfinityFree may block PayMongo's webhook calls; that's fine, because payments are also confirmed when the customer returns and when the kitchen opens the order.
  5. When PayMongo approves your account, replace the test key with the live key (`sk_live_…`) and, if you use one, the live webhook's secret.
  - Online orders left unpaid for 30 minutes are cancelled and their stock returned. This happens while people use the site; to make it happen overnight and on quiet days too, create a free job at cron-job.org that opens the address the installer shows (`https://YOUR-SITE/api/cron/expire-unpaid.php?token=…`, the token is `CRON_TOKEN` in `htdocs/.env`) every 5 minutes. Keep that address private. If the job's history shows an HTML page instead of `{"ok":true,…}`, InfinityFree's bot check is blocking it; the site still clears these orders whenever someone uses it. Cancelling a paid online order refunds it automatically. If a refund fails, Admin → Dashboard lists it under *Online refunds to finish* (with an alert in the bell).
- **Continue with Google (optional).** Adds a Google button to *Sign in* and *Create account*. Free.
  1. Go to console.cloud.google.com and create a project (any name, e.g. "Rice MoTo").
  2. *APIs & Services → OAuth consent screen* (also called *Google Auth Platform → Branding*): app name "Rice Mo'To", your support email, and your website under *Authorized domains* (e.g. `yoursite.free.nf`). Audience: **External**. Then **Publish app**. While it's in *Testing*, only test users you list can sign in.
  3. *APIs & Services → Credentials → Create credentials → OAuth client ID*, type **Web application**. Under *Authorized redirect URIs* add exactly `https://YOUR-SITE/auth/google-callback.php` (the same address as the installer's website address, plus `/auth/google-callback.php`; the installer shows it). Create.
  4. Copy the **Client ID** (`…apps.googleusercontent.com`) and **Client secret** (`GOCSPX-…`) into the installer's *Continue with Google* section and re-run it.
  5. Test: sign out, click **Continue with Google**. New people choose a Google account, then enter their mobile number and accept the Terms once. People who already have an account with the same email are signed straight in, and Google is linked to that account. Google sign-ups have no password; they can add one with *Forgot password*.
  - If Google shows "redirect_uri_mismatch", the address in step 3 doesn't match the website address in the installer exactly (`https` vs `http`, `www`, a trailing slash).
- **Order emails:** with email (SMTP) set up, customers get an email when their order is confirmed, ready for pickup, on the way, delivered (with a link to rate it) or cancelled by the store. They can turn these off on their Profile page.
- **Install as an app:** customers can install the site on their phone (Chrome: menu → *Install app*, or the *Install the app* link in the footer; iPhone Safari: Share → *Add to Home Screen*). Riders get their own **MoTo Rider** app from the rider portal. Installing needs https.

## Updating the site later

Rebuild, then upload and unzip the parts over the existing files. Don't delete `htdocs/.env` or `htdocs/src/storage/delivery-proofs`. Re-run the (new) installer when an update adds database changes (for example the staff time-in/time-out table added on 2026-12-06, the temporary-password and order-ratings changes added on 2026-12-09, or online payments, order email settings and Google sign-in added on 2026-12-10; until then the Staff page shows a message asking you to run it, and ratings don't show), or to change settings. Your data is kept. Delete the installer afterwards.

## Troubleshooting

| What you see | Cause / fix |
|---|---|
| "Temporarily unavailable" (503) | Database settings are wrong or tables are missing. Open the installer: the *Current configuration* box shows the exact MySQL error. |
| InfinityFree "403 Forbidden" on the home page | The files are in a subfolder, or `htdocs/.htaccess` wasn't extracted. Re-check step 3.4. |
| InfinityFree "500 Internal Server Error" | A `php_flag`/`php_value` line was added to an `.htaccess`. Remove it. |
| Installer page is 404 | Wrong URL (check `INSTALLER-URL.txt` from the *same* build), or it was already deleted. Rebuild and upload only `public/install-*.php`. |
| Images or styles missing | Not every zip part was extracted (check `dist\` for `-part2.zip` and later parts). |
| Can't sign in after registering | The email isn't verified yet. Fix SMTP settings in the installer. |
| Map / delivery fee doesn't load | InfinityFree free plans can block some outbound requests. Try again later, or upgrade the plan. |
