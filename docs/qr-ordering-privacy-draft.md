# QR table ordering: draft changes to the Privacy Notice and Terms

**Status: DRAFT for review by counsel. Not yet on the site.** This is suggested wording, not legal
advice. Keep QR table ordering **off** (Admin → Tables) until the reviewed text is published in
`public/privacy.php` and `public/terms.php` and `PRIVACY_NOTICE_VERSION` / `TERMS_VERSION` in
`src/includes/legal_policies.php` are raised.

## What the feature does with personal information (facts for the reviewer)

- A diner scans the QR code on their table and orders **without an account**. They enter a **name**
  (up to 60 characters), choose meals and may add kitchen notes. No phone number, email, address or
  payment details are asked for.
- The order is saved like any other order: the name, items, options, notes, prices, total, status
  history, and **which table and sitting** it belongs to (when the table's bill was opened and when
  it was paid, and by which staff member).
- The phone gets a **cookie** (`rm_table_guest`): a random value, HttpOnly, lasting **12 hours** from
  the last visit to the table page. Only a **SHA-256 hash** of it is stored, on each order from that
  phone. It is used to:
  1. show that phone its own orders and their progress, and
  2. let that phone's later orders skip the staff check once staff have accepted one of its orders
     in the same sitting.
  It is not used for tracking, advertising or analytics, and is not shared.
- The site's existing sign-in/session cookie is also set (it protects the order form).
- The name and cart are kept in the browser tab (sessionStorage) until the tab is closed.
- Each table order records that the diner accepted the Privacy Notice and Terms (versions and time),
  with no user account attached.
- Kitchen staff and the counter see the name, table and order. Table orders are kept for 5 years like
  all orders (tax records). Table orders are paid in cash at the counter; nothing is sent to PayMongo.

## Suggested Privacy Notice additions

**Information we collect** — add after *Your orders*:

> **Table orders:** if you order by scanning the QR code on your table, the name you enter, your
> table, and when the table's bill was opened and paid. You don't need an account, and we don't ask
> for your phone number or email address.

**Information kept on your device** — add:

> If you order from a table, a cookie that recognises your phone for 12 hours, so the page can show
> your orders and, once our staff have accepted one of your orders, send your next orders at that
> table straight to the kitchen. We save only a scrambled (hashed) version of it with your orders.
> Your name and the meals you choose are kept in your browser until you close the page.

**Your settings and agreements** — change *"(the versions, the time, and whether it was at sign-up
or checkout)"* to *"(the versions, the time, and whether it was at sign-up, at checkout or for a
table order)"*.

**Who we share information with → Our team** — add:

> For table orders, kitchen and counter staff see your name, your table and your order.

**Your rights and choices** — add:

> If you ordered from a table without an account, give us your order number (shown on the page after
> you order) and the name you used, so we can find your information.

## Suggested Terms additions

> **Ordering from your table.** You can order by scanning the QR code on your table while you are
> dining with us. Your first order from a phone is checked by our staff before it goes to the
> kitchen. Table orders are added to your table's bill, which is paid at the counter before you
> leave. Please use a table's QR code only while you are seated at that table; we may cancel orders
> that look mistaken or misused.

## After review

1. Publish the reviewed text in `public/privacy.php` and `public/terms.php` and update their
   *Updated* dates.
2. Raise `PRIVACY_NOTICE_VERSION` and `TERMS_VERSION` in `src/includes/legal_policies.php`.
3. Turn QR table ordering on in Admin → Tables.
