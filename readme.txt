=== RecordToko ===
Contributors: original69
Donate link: https://ko-fi.com/4eachother
Tags: discogs, woocommerce, vinyl, records, qr code
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.8.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell your Discogs records in WooCommerce too, kept in step both ways. Optional: sell at fairs by scanning QR stickers.

== Description ==

Built for record shops and collectors who sell on Discogs and want their own webshop next to it - without keeping two inventories by hand.

RecordToko imports your Discogs marketplace inventory into WooCommerce and keeps the two in step. A record sold on Discogs goes out of stock in your shop; a record sold in your shop goes offline on Discogs. With the built-in Fair/Shop Scan module (off until you switch it on) you can also sell at a record fair or across the counter of a physical shop: scan the small QR sticker on the sleeve with your phone, tap Sold, and your webshop and Discogs follow.

Setup: see Installation. Every screen, setting and message: see the FAQ.

= Overview =

* **Import** your Discogs inventory from the inventory-export CSV, or fetch the export from Discogs inside wp-admin. Every record becomes a complete WooCommerce product: cover image, track list, label and catalogue number, media and sleeve condition, your notes, genres and styles as categories, stock and shipping weight.
* **A mandatory dry run** shows what will be created, updated or left alone before a single product changes.
* **Price rules**: a percentage or fixed adjustment of the Discogs price, an optional floor price, rounding, and hand-set prices that stay locked through every re-import.
* **Two-way sync that understands copies**: a Discogs sale lowers the shop stock by one within minutes; a paid shop order lowers the Discogs quantity, or sets a single-copy listing to Draft (reversible). A daily reconciliation repairs any drift.
* **Nothing is deleted on Discogs by default**, and RecordToko never raises a Discogs quantity. Sold is sold: the plugin never puts a record back on sale by itself.
* **New Discogs listings in your shop within minutes** (optional).
* **Practice mode**, on by default for both directions: everything the sync would do is logged and nothing changes until you switch it off.
* **List on Discogs**: create Discogs listings from shop products - always as Drafts first - with Discogs' own price suggestions per condition.
* **Orders dashboard**: your latest Discogs and shop orders side by side, 30- and 90-day totals per channel, and your slowest movers.
* **VAT tools for second-hand sellers**: margin scheme with the mandatory mention per country, a margin report, purchase prices, a small-business exemption mode and a turnover monitor.
* **Fair/Shop Scan** (optional module): sell at a fair or in your shop by scanning QR stickers with your phone. No app store; works without a connection.
* **Restore points**: a daily snapshot of stock, price and status of up to 5,000 linked records, kept 14 days, restorable in one click.
* Every action is written to a change log, and the plugin stays well within Discogs' rate limits.

= Requirements =

* WordPress 6.5 or newer and PHP 7.4 or newer.
* WooCommerce 8.0 or newer, installed and active. Imports and the sync run on WP-Cron, which fires only when someone visits your site: on a quiet site, set up a real cron job (ask your web host) or the sync lags behind.
* A Discogs seller account. A Discogs personal access token is needed for the sync, "List on Discogs" and the Orders tab's Discogs orders. A CSV import works without one, but slower and without cover images.
* Simple products only, one per Discogs listing. The daily reconciliation reads up to 10,000 Discogs listings (sold ones included); the Sync tab says when your shop has more.
* For Fair/Shop Scan: your shop on HTTPS, pretty permalinks (not "Plain" under Settings → Permalinks), a phone with a camera, and a label printer for the stickers (see "Why this printer"). Tested with an iPhone (Safari) and a Mac (Chrome).

= How syncing works =

The sync needs your Discogs access token; without one nothing is scheduled and the Sync tab says so.

* **The order check** (every 5 minutes by default): a Discogs sale lowers the shop stock by one copy, so a record cannot sell twice; a cancelled one brings it back.
* **The daily reconciliation** compares your whole Discogs inventory with the shop and repairs differences. It catches sales made during practice mode, raises the shop stock when you added copies on Discogs, and takes a record out of stock when you deleted its listing on Discogs - unless unusually many listings go missing at once: then a safety brake leaves them alone and tells you, until a sample checked with Discogs confirms the deletions (then processed a portion per night). A product whose listing sold out is unlinked here, so it can be listed again when stock returns; raise its stock only after that, or this run sets it back to 0. It adds new listings the order check missed (up to 25 a day) and fills in missing record details on older linked products (at most 300 a day). It also keeps each record's Discogs price, and lets the media and sleeve condition and the Notes line follow Discogs, in the product text too unless you edited that text in the shop.
* **A shop sale** (a paid order, a till sale, a Fair/Shop Scan sale, a stock edit by hand, Products → Bulk edit, or records added to or removed from an order in wp-admin) sets a single-copy listing to **Draft** (reversible) or lowers a multi-copy listing by one. A copy that is really back in the shop (a cancelled or refunded order) puts a single-copy listing back on sale.
* **Sold in both channels at once**: the first paid order wins and the Sync tab shows the conflict; RecordToko never cancels a Discogs order.

When the plugin changes a listing, your own details (notes, offers, location, weight, your own reference) go back to Discogs unchanged. More: see FAQ.

= Fair/Shop Scan: selling at a fair or in your shop =

Put a small QR sticker on each sleeve, next to your own price label. When a record sells at a fair or across your counter, scan the sticker with your phone and tap **Sold**: the shop stock goes down by one and RecordToko takes the Discogs listing offline. You never sell a record online that already left at a fair.

* **The app**, Scanner, is a web app served by your own shop (`/scanner/` by default): no app store. It goes on your phone's home screen, or in Chrome on a laptop.
* **Fair mode** (the default): a scan only lowers the stock - no order, revenue or invoice. **Shop mode**: every scan also becomes a completed WooCommerce order (see FAQ).
* **Who can scan**: administrators and shop managers automatically, on every product. Anyone else, such as a helper at a fair, needs the capability `recordtoko_scan` (via a role-editor plugin) and then sells published products only, without other admin access. The scan log records who scanned, kept 30 days: tell your staff.
* **Offline**: scans wait on the phone and are sent later; each counts once.
* **Your customer** scans the same sticker with an ordinary phone camera and sees your Discogs listing of the record, or its release page once sold. Only your logged-in app turns a scan into a sale.
* **Checked before it sells**: a scan makes your shop look the record up on Discogs (read only) and in your webshop orders. Just sold elsewhere? The app asks who gets it before anything is booked.
* **The app never** deletes anything on Discogs (unless you switched on deleting in RecordToko - the app then warns you).

= Printing stickers =

Each sticker is a PDF page for a 29 mm continuous roll, 26 mm long or more: a QR code, "Artist – Title" and the grading, for example "VG+ / VG". In the app or under WooCommerce → Fair/Shop Scan choose what else it carries: label, format, location, a shop or Discogs price; each line adds length. Print from the app's Stickers tab, in numbered print jobs that continue where the paper ran out, or one again from Search.

* **iPhone**: the ordinary print sheet; iOS takes the size from the PDF.
* **Laptop: Chrome only**, with its own print dialog, and a printer driver that offers the sticker's paper size: see Installation.

= Why this printer =

Fair/Shop Scan was built and tested with the **Brother QL-820NWB** (the QL-820NWBc variant):

* **No Brother software**: iPhone and Mac print from their ordinary print dialog.
* **Wi-Fi**, the roll inside and an **automatic cutter**; **thermal printing**, so no ink that smudges or flakes off a sleeve.
* **At a fair too**: on a battery (sold separately), with your phone's hotspot as its network.

The roll and other printers: see FAQ.

= Third-party libraries =

Fair/Shop Scan bundles these libraries:

* [chillerlan/php-qrcode](https://github.com/chillerlan/php-qrcode) 4.4 - MIT licence. Creates the QR codes.
* [chillerlan/php-settings-container](https://github.com/chillerlan/php-settings-container) 2.1 - MIT licence. Used by php-qrcode.
* [FPDF](http://www.fpdf.org) 1.9 - FPDF licence (free use, modification and distribution). Creates the sticker PDF.
* [jsQR](https://github.com/cozmo/jsQR) 1.4 - Apache License 2.0. Reads QR codes from the camera where the browser cannot (such as Safari on the iPhone).

The bundled PHP copies carry RecordToko's own namespace, so they cannot clash with other plugins; licence files are included.

= Privacy =

* **Stored on your site**: your Discogs access token, settings, a change log (most lines kept 180 days), and per product the Discogs link and record details. Fair/Shop Scan adds a scan log (which scan, which product, which user, when), kept 30 days, the date (and price) a sticker was printed per product, and each user's app language. The Orders tab keeps your latest Discogs orders for 5 minutes: number, date, total, status, item titles and the buyer's Discogs username, no addresses.
* **On the phone**: the app's scan queue, sticker queue and print job, the Today list (one week) and short product details for offline use, in the browser's own storage. The camera image is decoded in the browser; it is never stored or sent anywhere.
* **Sent where**: your server talks only to Discogs (api.discogs.com, and i.discogs.com for cover images). A customer who scans a sticker is redirected to discogs.com or your shop, without a cookie or a record of the scan. The "Listen" tab makes visitors' browsers load YouTube preview images: see External services.
* **Privacy policy**: RecordToko suggests text for your privacy policy (Settings → Privacy, policy guide) about the YouTube previews, the QR redirect, the staff scan log and that no customer data goes to Discogs.
* **No telemetry**: no usage data is collected or sent.
* **Uninstalling** removes the plugin's settings, your access token, its caches, the change log and the Fair/Shop Scan data (kept while the old plugin "RecordToko Fair Scan", which shares it, is still installed). Your WooCommerce products stay with what RecordToko stored on them (Discogs details, link and sync counters), so a reinstall carries on.

= Discogs API usage and disclaimer =

This application uses Discogs' API but is not affiliated with, sponsored or endorsed by Discogs. 'Discogs' is a trademark of Zink Media, LLC.

Responses from the Discogs API are cached for at most 6 hours. The details an import writes into products (cover image, track list, label, catalogue number, genres/styles) stay in your shop, each product page with the "Data provided by Discogs" notice and a link to the release, as the Discogs API terms of service require.

You use the API with your own token, so the Discogs API Terms of Use apply to your shop too: see the FAQ "What do the Discogs API terms mean for my shop?".

== External services ==

**Discogs API (api.discogs.com) and Discogs images (i.discogs.com)**, a service operated by Zink Media, LLC ("Discogs"). Required for the plugin's core functionality: importing your inventory and keeping it in step with your shop.

What is sent and when:

* **Import and preview**: the release IDs from your inventory, to fetch catalogue data (title, artist, label, catalogue number, track list, genres, styles, videos); records that left the shop before are checked on Discogs first. The cover image of each new product is downloaded from i.discogs.com.
* **"Fetch from Discogs"**: a request for your own inventory export, and its download.
* **Sync** (from the moment you save an access token, also in practice mode): every few minutes your Discogs orders since the last check (the first check goes back two hours) are read - and your newest For Sale listings when the automatic import is on and "Practice mode — shop stock" is off - and once a day your whole inventory. Changes are only sent from the address your token was saved on, after you switch off "Practice mode — Discogs": when a record sells in your shop its listing is set to Draft or its quantity is lowered; prices are sent when you choose to push them; "List on Discogs" creates Draft listings and reads Discogs' price suggestions. A new token is checked with Discogs, which returns your username.
* **Likewise only after that**: a cancelled or refunded order puts a listing back on sale; with "Delete the Discogs listing instead of setting it to Draft" on, a sale deletes the listing; "Publish selected drafts (For Sale)" publishes your Drafts.
* **When you use these screens**: the release search on the List on Discogs tab sends the words you type to Discogs' database search; the Orders tab reads your latest Discogs orders.
* **Fair/Shop Scan** (if on): a scanned or undone record's listing and your newest orders are read, and the listings of a few records before their stickers print, at most 20 requests a minute; "Fetch now" runs one order check, with new listings.
* **Authentication**: your Discogs personal access token is sent with every API request.
* Nothing else is sent: no customer data, no telemetry.

Service information: [Discogs Terms of Service](https://support.discogs.com/hc/en-us/articles/360009334333-Terms-of-Service), [Discogs Privacy Policy](https://support.discogs.com/hc/en-us/articles/360009334513-Privacy-Policy), [Discogs API Terms of Use](https://support.discogs.com/hc/en-us/articles/360009334593-API-Terms-of-Use).

**YouTube (img.youtube.com, www.youtube-nocookie.com)**, operated by Google LLC, for the "Listen" tab on product pages. On by default; switch it off on the Settings tab ("Listen tab"). For a product with videos, the visitor's browser loads preview images from img.youtube.com (lazy-loaded) when the tab's content is shown: in most themes when the tab is opened, in themes that show all tabs at once with the page. A video loads from youtube-nocookie.com only after the visitor clicks it. Your server sends nothing to YouTube. [YouTube Terms of Service](https://www.youtube.com/t/terms), [Google Privacy Policy](https://policies.google.com/privacy).

**discogs.com, for customers who scan a QR sticker** (Fair/Shop Scan only). The sticker leads to an address on your own shop, which redirects the customer's browser to the record's page on www.discogs.com (or to your shop). Your server sends nothing to Discogs for this, and the redirect sets no cookie.

Fair/Shop Scan makes its QR codes and PDFs on your own server and decodes the camera image in the browser: no external service or CDN is used for that.

== Installation ==

= Getting started =

1. Install and activate the plugin on the "Plugins" screen (or upload it to `/wp-content/plugins/recordtoko`). WooCommerce must be installed and active.
2. **Get your Discogs token.** Log in to Discogs, go to discogs.com/settings/developers and click "Generate new token".
3. **Settings.** Go to **WooCommerce → Discogs Sync → Settings**, paste the token, set your price rule and click "Save settings" (see below). Check first that your shop currency (WooCommerce → Settings → General) is the one you sell in on Discogs: RecordToko copies amounts as they are, without converting. If your Discogs prices include VAT and WooCommerce taxes are on, set WooCommerce to prices entered inclusive of tax. Keep the token safe (see "Keeping your token safe" below).
4. **First import** on the Import tab, with the mandatory dry run (see below). Check a few products in your shop.
5. **Practice mode.** Watch the sync in practice mode for a while, then switch it off (see below).
6. **Optional.** Tick "Add new Discogs listings to the shop automatically" on the Sync tab, and switch on Fair/Shop Scan if you sell at fairs or in a shop.

RecordToko's screen, WooCommerce → Discogs Sync, has six tabs: Settings, Import, List on Discogs, Orders, Sync and VAT. Only users who can manage WooCommerce (administrators and shop managers) see it. The last four are explained in the FAQ.

**The Settings tab**

* "Access token": your Discogs personal access token. The saved token is never shown again: leave the field empty to keep it, or tick "Remove the saved token". A token Discogs refuses is not saved; the tab shows the Discogs account of the saved token.
* "Listen tab": a "Listen" tab with YouTube previews from the Discogs release on product pages. On by default; see Privacy.
* "Selling at a fair or in a shop": switches Fair/Shop Scan on (see below). Off by default.
* "Price rule": "Adjustment type" ("Percent" or "Fixed amount") and "Amount" (may be negative); an optional "Floor price" (minimum price); an optional "Exempt below" (records whose Discogs price is lower get no discount and no rounding); and "Rounding": "None", "Psychological (x.95, always rounds down)", "Round up to x.99" or "Round down to x.99". A fixed reduction larger than a record's price never makes it free: that record keeps its Discogs price (set a floor price to control this).

**The first import (Import tab)**

1. "Step 1: choose a source": "Upload a Discogs inventory-export CSV" (.csv up to 10 MB; button "Upload and preview"), or "Fetch from Discogs": click "Request export from Discogs", wait a few minutes while Discogs prepares it, then click "Download prepared export" (it takes the newest). The CSV upload is recommended; fetching needs your access token.
2. "Step 2: preview (dry run)": totals for what will be created, updated and left alone, plus a sample of rows (action, SKU and product name). Prices, stock and status show after the import: check a few products then. Records that left the shop before are checked on Discogs first.
3. "Step 3: confirm": click "Run import for real". The import runs in batches in the background, with a live progress bar and the tail of the change log; when it created records, a full reconciliation follows to catch records sold since the export. "Reset stuck import" clears a stuck import; an import that stalls for over an hour is cleaned up automatically.

Use the unmodified export from Discogs (Marketplace → Export inventory), made right before you import. Do not open and re-save it in a spreadsheet first: that can change the price format, and the plugin refuses a malformed row (naming it) rather than import it wrongly. Both Discogs export formats work.

Per record an import creates a WooCommerce product with the SKU `RTK-<Discogs listing ID>`; the name "Artist – Title (Format, Year)"; a description with label and catalogue number, media and sleeve condition, your notes and a track list table; the cover image; genres and styles as categories; stock from the number of copies; the record details (condition, catalogue number, release ID); and the shipping weight from the CSV's `weight` column (grams, converted to your store's weight unit; a hand-set weight is kept when the listing has none). Listings that are not "For Sale" arrive as drafts, published once their listing is For Sale.

Re-importing is safe: matched by SKU, records are updated, not duplicated. Price, status, categories, catalogue number and release ID are refreshed; stock is never raised by an import (an export can be older than the last reconciliation). The product name, descriptions, any photo you added yourself and a price you set by hand are left untouched (the daily reconciliation follows the Notes line and grades, see How syncing works). Products that RecordToko did not create are never touched, even if their SKU matches.

**Record format**

If your shop has a product attribute "Format" (or "Formaat") with the terms `lp`, `12-inch`, `10-inch` and `7-inch`, an import sets it (an LP is `lp` whatever its size), never overwriting yours or creating a term. For records imported before 0.7.7, "Fill the format" on the Import tab reads it from the title RecordToko gave them: a count first, then 50 at a time, with Stop. It sends nothing to Discogs and changes no price, stock or status.

**Practice mode**

The sync starts in practice mode, on by default and separate per direction:

* "Practice mode — Discogs": RecordToko never writes to Discogs (no listing changes, no quantity changes, no drafts).
* "Practice mode — shop stock": Discogs sales and the daily reconciliation do not change your stock.

Every action it would have taken is written to the log with a "(practice mode)" marker. Watch "Recent sync activity" on the Sync tab for a while. Then untick "Practice mode — shop stock" first: it only touches your own shop, and while it is on, records sold on Discogs stay for sale in your shop (wp-admin warns you). Untick "Practice mode — Discogs" once the log looks right.

What happens to sales made in practice mode: Discogs sales are applied by the next daily reconciliation once "Practice mode — shop stock" is off; click "Run full reconcile now" on the Sync tab to apply them at once. Shop sales made while "Practice mode — Discogs" was on are not sent afterwards: the Sync tab lists them under "Unreflected shop sales" - take those listings offline on Discogs by hand.

**Keeping your token safe**

* The token opens your Discogs account to the plugin: it can change your listings. Treat it like a password and never share it, e-mail it or paste it into a support question.
* Paste it only into "Access token" on the Settings tab, logged in to your own site over https.
* It is stored in your WordPress database, so database backups contain it: keep them private. Staging, test and migrated copies carry it too. On any address but the one the token was saved on, RecordToko sends nothing to Discogs (after a move, confirm "This is my live shop now" in the notice there). Never save a token on a copy: the copy then counts as your live shop. A copy restored from a backup made before your live shop ran 0.7.6 is not recognised: switch on "Practice mode — Discogs" on it yourself. Safer: leave the field empty and add this line to your wp-config.php file (ask your web host where): `define( 'RECORDTOKO_DISCOGS_TOKEN', 'your token' );` The Settings tab then shows "Set in wp-config.php".
* Think it leaked? Generate a new token on discogs.com/settings/developers and save that one.
* "Remove the saved token", or uninstalling the plugin, deletes the stored token.

= Switching on Fair/Shop Scan =

You need HTTPS, pretty permalinks and a phone with a camera (see Requirements).

1. WooCommerce → Discogs Sync → Settings → "Selling at a fair or in a shop": tick "Sell records by scanning a QR sticker with your phone" and save. A new page appears: **WooCommerce → Fair/Shop Scan**. If the old plugin "RecordToko Fair Scan" is still active, the module stays off until you deactivate it (see below).
2. On the Fair/Shop Scan page, choose the mode and check that no warning is shown (see below).
3. Install the app on your phone (see below), and optionally in Chrome on a laptop.
4. Print a sticker and make a first test sale (see below).

Switching the module off removes the app from your site. Stickers already on sleeves keep leading customers to the record; settings and data stay until you uninstall RecordToko.

**The Fair/Shop Scan page**

Only users who can manage WooCommerce see this page. It holds:

* the link to the app;
* the **mode**: Fair or Shop (see FAQ);
* the **app address**: `/scanner/` by default; 3 to 40 lowercase letters, digits or dashes, not one already in use. Every earlier address (also `/beursscan/`) redirects to the new one; add the home-screen app again from the new address when convenient, so it also starts offline;
* **who can scan** (see Description);
* **price on sticker**: no price (the default), the shop price as your shop shows it, or the Discogs price, which a customer sees after scanning. A record without a known Discogs price gets the shop price, and the app says so;
* an error when permalinks are set to "Plain": the app and the sticker addresses need pretty permalinks;
* warnings when a scan would not reach Discogs, also shown at the top of the app:
    * "RecordToko is in practice mode: Discogs is not updated." - untick "Practice mode — Discogs" on the Sync tab (also shown on a copy of your site: see "Keeping your token safe");
    * "RecordToko has no Discogs token: Discogs is not updated." - save your access token on the Settings tab;
    * "RecordToko does not send shop sales to Discogs (setting off): Discogs is not updated." - tick "Follow shop sales on Discogs" on the Sync tab;
    * "Careful: RecordToko deletes the Discogs listing on a sale instead of setting it to Draft (setting)." - untick "Delete the Discogs listing instead of setting it to Draft".

**Installing the app on your phone**

The app is called **Scanner** and lives at `https://your-shop/scanner/`. No app store, no developer mode.

1. Open the app address in Safari on your iPhone (the link is on the Fair/Shop Scan page).
2. Log in with your shop account and tick "Remember Me": WordPress then keeps you logged in for two weeks.
3. Tap Share → Add to Home Screen. You get an app icon (your site icon, if you set one).
4. Open the app from the home screen. Asked to log in again? That is normal: a home-screen app keeps its own login. Tick "Remember Me" again.
5. Allow the camera when asked.

The app has four tabs at the bottom: **Scan**, **Today**, **Search** and **Stickers**. The first time you need a connection.

**Setting up Chrome on a laptop (once)**

On a laptop, print from **Google Chrome**, with its own print dialog (see FAQ).

1. **Paper size.** Chrome lists the paper sizes your printer driver offers; one must be 29 mm by the length the app shows (26 mm by default). The tested Mac's driver lacked it; custom sizes were added to its description file (PPD) by hand. Otherwise print from your phone, or save the PDF and run `lp -o media=Custom.29x26mm -o CutMedia=EndOfPage qr-stickers.pdf` (your length), which passes the size itself and cuts after every sticker.
2. **Install the app in Chrome** (optional): open your app address in Chrome and click the install icon in the address bar (or use the Chrome menu). Log in with "Remember Me".
3. **First print.** In Chrome's print dialog choose your Brother printer as "Destination". Under "More settings", check that "Paper size" is the sticker's size. Do not change "Layout" or "Scale". Chrome remembers the printer: next time just Ctrl+P / Cmd+P → Print. Never click "Print using system dialog".

Scanning with the laptop's built-in camera works too: click "Start camera" and hold the sticker 20–30 cm away.

**Printing your first stickers (Stickers tab)**

1. Open the Stickers tab. It lists published records with stock (and stock management), with LP selected and "Only without a sticker" on. "Listed on Discogs" lists instead what you put on Discogs since a moment (last hour, today, or one you choose). Both show the newest on top and print in that order. "Fetch now" (shop managers) gets new Discogs listings right away.
2. Choose "LP", "Singles", "Other" or "All", or search by artist, title or number. Switch off "Only without a sticker" to also see records that already have one, with the date it was printed and, with a price on stickers, whether the price changed since; "Only with a changed price" lists just those. The format filter reads the format attribute (see "Record format" above); without it every filter shows all records. Developers: filters `rtfs_format_taxonomy` and `rtfs_format_groups`.
3. Tick records, or tap "Select all" ("Load more" shows the next 100). Ticked records go into the sticker queue, which stays through searches, filters and restarts and prints the newest first.
4. Tap "Print" (or "Print all …" under "Listed on Discogs"): the app makes a numbered print job and prints it in portions of 200 (see FAQ: printing from a phone or a laptop).
5. The app asks "Did stickers 1–45 come out right? Then they are marked as printed." Tap OK when they did: they leave the "Only without a sticker" list. Paper or ink ran out? Tap Cancel, tap the last good sticker, then "Continue printing from no. …" or "Everything up to no. … printed fine".

**A first test sale**

Put a sticker on one cheap record, scan it and tap Sold. Check that the shop stock went down and the Discogs listing went to Draft (in tests this took 18 to 30 seconds). Then undo it on the Today tab and check that the listing is back For Sale.

= Coming from the separate "RecordToko Fair Scan" plugin =

Until RecordToko 0.7.0 the scan app was a separate plugin. The module uses its addresses, settings and data, so printed stickers, sticker marks and scan history carry over:

1. Update RecordToko and let any waiting scans finish (Today shows nothing orange or red).
2. Deactivate "RecordToko Fair Scan" under Plugins, switch on Fair/Shop Scan in RecordToko's Settings, and click Save once under Settings → Permalinks.
3. Check that WooCommerce → Fair/Shop Scan shows no warning, that a sticker scanned with an ordinary camera opens Discogs and that `/beursscan/` redirects to `/scanner/`. Do one real scan and undo it.
4. Only then delete the old plugin. That removes only its files: the scan log, sticker marks and settings stay.

An old home-screen icon that starts on `/beursscan/` is redirected but does not work offline: let its waiting scans finish, then add the app again from `/scanner/`.

== Frequently Asked Questions ==

= Where do I get a token? =

On discogs.com/settings/developers: click "Generate new token" and paste the token into "Access token" on RecordToko's Settings tab (see Installation).

= Is this affiliated with Discogs? =

No. This application uses Discogs' API but is not affiliated with, sponsored or endorsed by Discogs. 'Discogs' is a trademark of Zink Media, LLC.

= What do the Discogs API terms mean for my shop? =

You use the Discogs API with your own token, so its [API Terms of Use](https://support.discogs.com/hc/en-us/articles/360009334593-API-Terms-of-Use) apply to you. In short, as we read them (not legal advice):

* Keep the "Data provided by Discogs" link RecordToko puts on every product page and under the Listen tab.
* Put the notice from "Is this affiliated with Discogs?" in your shop's terms or policy pages; RecordToko adds it to its suggested privacy-policy text.
* Marketplace data (listings, prices, orders) and Discogs images are "restricted data": not allowed in third-party advertising platforms such as ad product feeds. Use your own photos there.
* The terms also limit commercial use of restricted data and ask that content is not shown more than 6 hours out of date. Stock follows within minutes while WP-Cron runs (see Requirements); an imported draft is published at the daily reconciliation, and release details refresh on a re-import. A sticker's Discogs price is your own price on the day you print it. When in doubt, ask Discogs.

= Does it sell my data? =

No. Your server only talks to Discogs (api.discogs.com, and i.discogs.com for cover images), for your own inventory and release data: no telemetry, no other third party. See "Privacy" for what a visitor's browser loads.

= Does the plugin write anything back to Discogs? =

Only when you let it. The sync starts in practice mode and logs what it would do without touching anything. Once you switch practice mode for Discogs off, a paid shop order (or a Fair/Shop Scan or till sale) sets a single-copy listing to Draft or lowers the quantity of a multi-copy listing, a cancelled order brings it back, and - only if you enable it - shop price changes are pushed to your listings. An order on hold (bank transfer, cheque) takes the copy out of the shop, but its listing stays for sale until the order is paid. Records marked "Do not offer this record on Discogs" are never touched, and RecordToko never cancels a Discogs order. New listings are only created from the "List on Discogs" tab, by you, and always as Drafts first.

= Does RecordToko ever delete listings on Discogs? =

Not by default. A sale sets a single-copy listing to Draft (reversible) or lowers the quantity. Deleting instead is a separate setting on the Sync tab ("Delete the Discogs listing instead of setting it to Draft"), off by default, because a deleted listing cannot be restored. Fair/Shop Scan warns you while it is on. Deleting or trashing a product in the shop changes nothing on Discogs: sold it elsewhere? Set its stock to 0 first, which takes the listing offline.

= What is practice mode? =

A safety net, on by default and separate per direction: "Practice mode — Discogs" never writes to Discogs; with "Practice mode — shop stock" Discogs sales and the daily reconciliation do not change your stock. Every action it would have taken is logged with a "(practice mode)" marker. When and how to switch it off: see Installation.

= Will the sync change my own listing details on Discogs? =

No. Whenever the plugin changes a listing, it sends back the listing's own fields exactly as Discogs holds them: notes, offers, location, weight, format quantity and your own reference (external ID). It then reads the listing back; if Discogs changed any of them anyway, the log gets a "sync-attention" line with the old values, so you can put them back by hand.

= Can I keep a record off Discogs? =

Yes. Tick "Do not offer this record on Discogs" in the product editor and the sync will never create, update or pause a Discogs listing for that record.

= Does it work with a till (POS plugin)? =

Yes. Sales through till plugins such as PayPal Zettle, Square, FooSales, Jovvie, WCPOS and Woo POS are booked as shop sales and reach Discogs like a webshop order, also when the till writes the stock without an order. Stock another plugin writes past WooCommerce is booked at the next daily reconciliation, without reaching Discogs: see "Unreflected shop sales" on the Sync tab. Fair/Shop Scan's Shop mode is not a (fiscal) cash register: where the law asks for one, use your own till.

= Where does the shop price come from? =

Normally Discogs is the source: your price rule sets the shop price at import. A later Discogs price change reaches the shop with a re-import, or daily with "Let the shop price follow a changed Discogs price" on the Sync tab (off by default; nothing is sent to Discogs), then also when the scan app reads the record. A price you edit by hand in WooCommerce is locked automatically and kept through both. If you deliberately edit prices in the shop and want Discogs to follow, switch on "Also push shop price changes to Discogs" (off by default).

= I sell several copies of the same record. Does that work? =

Yes. RecordToko reads the number of copies on each Discogs listing and keeps the shop stock in step: one Discogs sale is one copy less in the shop, one shop sale is one copy less on Discogs. When Discogs does not accept a lower quantity, you get a reminder to lower it by hand; the daily reconciliation notices when you have. Returned records or extra copies: raise the quantity on Discogs and the shop follows at the next daily reconciliation. Raising only the shop stock does not last for a record linked to Discogs: the reconciliation sets it back. RecordToko never raises a Discogs quantity itself. A multi-copy listing that went offline because every copy sold stays offline after a cancelled order, with a note to relist it by hand at the right quantity. When a sale makes Discogs move the copies left to a new listing, RecordToko follows the record there.

= Do new Discogs listings appear in my shop automatically? =

Only when you tick "Add new Discogs listings to the shop automatically" on the Sync tab (it needs one import on the Import tab first). Every order check (every 5 minutes by default) then also looks at your newest For Sale listings on Discogs and adds new ones, up to 10 per check, oldest first, each checked on Discogs first and added as an import adds it: a hundred are in within the hour. A record that fails three checks is left to the daily reconciliation, which adds what the quick check missed (up to 25 a day). The quick check needs "Follow Discogs sales in the shop" on, and pauses while a manual import runs, after a reconciliation that hit its safety brake, and in practice mode for the shop stock. Records you deleted from the shop, or listed from the shop, are never brought in. Without the setting, new listings come in with your next import. "Fetch now" in the scan app's Stickers tab runs one such check at once.

= What happens to existing products when I re-import? =

They are updated, not duplicated: products are matched by SKU (the Discogs listing ID). What is refreshed and kept: see Installation, "The first import".

= Why is a dry run mandatory? =

An import can change hundreds of products at once: you see first what will be created, updated and left alone, and any errors, and confirm before anything is written.

= Will I run into Discogs rate limits? =

The plugin stays well below the official limits and pauses when Discogs asks it to. Large imports just take longer; a personal access token more than doubles the speed (60 instead of 25 requests per minute).

= What is on the List on Discogs tab? =

Tools to list records from your shop that are not on Discogs yet (simple products only). Needs your access token.

* "Records not yet on Discogs": pick media and sleeve condition and your asking price, compared with Discogs' price suggestions per condition ("Get price suggestions"); an empty Discogs price lists at the shop price. "Save details" keeps your choices; "Create Discogs drafts for selected" creates the listings, always as Drafts holding one copy. With more copies in the shop, raise the quantity on Discogs after publishing; until then RecordToko keeps your shop stock and reminds you in the Sync log.
* Records added by hand need a Discogs release: use the release search ("Search Discogs", then "Use this release").
* "Queue drafts for ALL listable records" creates Drafts for every record with a linked release, in the background. Records without one, or marked "do not offer on Discogs", are skipped and logged. Nothing is published automatically.
* "Drafts ready to publish": review your Drafts (here or on Discogs), then "Publish selected drafts (For Sale)", which runs in the background. A record sold since its draft was made is skipped.

In practice mode for Discogs nothing is created or published; it is only logged.

= What does the Orders tab show? =

A read-only overview; managing orders stays on Discogs and in WooCommerce. "Recent orders": your newest Discogs and shop orders in one list - date, channel, buyer, items, total, status ("Refresh Discogs orders" fetches the latest; without a token only shop orders). "Insights": orders and revenue per channel over the last 30 and 90 days, refunds included. "Slow movers": the ten records in stock the longest, with their age.

= What is on the Sync tab? =

* A banner with the practice-mode state: "Live in both directions." when both are off.
* "Status": your Discogs user, the next and last order check and reconcile, the last processed order, listings deleted on Discogs and the last automatic import.
* "Sync settings": "Practice mode — Discogs", "Practice mode — shop stock", "Follow Discogs sales in the shop", "Follow shop sales on Discogs", "Also push shop price changes to Discogs" and "Let the shop price follow a changed Discogs price" (both off by default), "Delete the Discogs listing instead of setting it to Draft" (off by default and permanent), "Treat Draft/Expired listings as sold out" (off by default; deleted listings always count as sold out), "Add new Discogs listings to the shop automatically" (off by default) and "Check interval" (5, 10, 15, 30 or 60 minutes).
* "Run manually": "Run order check now" and "Run full reconcile now".
* "Unreflected shop sales": shop sales that Discogs does not show yet, with advice per record.
* "Conflicts": double sales and other problems that need you.
* "Sold records back for sale on Discogs": sold listings Discogs put up for sale again (a cancelled order?) that RecordToko could not link back itself. Check the record, then "Link back"; the shop stock is kept.
* "Recent sync activity": the last 25 sync lines of the log, which keeps most lines 180 days.
* "Restore points": a daily snapshot of stock, price and status of up to 5,000 linked records, kept 14 days. "Restore" puts them back (it never touches Discogs, and never raises the stock of a record linked to Discogs, because copies may have sold since); "Download CSV" exports one; "Take snapshot now" makes one by hand.

= Does RecordToko handle VAT for second-hand records? =

Yes, on the VAT tab. It is a bookkeeping aid, not tax advice.

* "VAT settings": "VAT mode" ("Normal VAT", "Margin scheme" for second-hand records bought without deductible VAT, or "Exempt" for small-business schemes such as the Dutch KOR or the German Kleinunternehmerregelung), "Country", "Calculation method" ("Globalisation (period totals)", mandatory for records in the Netherlands, or "Per item", the UK method), "Standard VAT rate", "Margin items" (whether every product without its own setting is a margin item; untick "Margin-scheme item" on stock bought with deductible VAT), "Invoice mention" and "Small-business turnover threshold".
* In margin mode customers never see a VAT amount or rate, and every product page and order confirmation carries the mandatory mention for your country (editable).
* "Margin report": the VAT due for your return over a period, with negative-margin carry-over ("Save carryover for next period") or per item, and a CSV export. Refunds lower the margin sale; an order counts in the month it was paid.
* "Turnover monitor": warns you when you approach your small-business threshold, counting the full sales price as the EU Court requires, not just the margin.
* "Country reference": rates, legal bases and the exact mandatory invoice mentions for the Netherlands, Belgium, Germany, France and the UK.

= What does RecordToko add to the product editor? =

In the General panel, under "RecordToko": for records linked to Discogs "Do not offer this record on Discogs", a link to the listing, and "Price locked" (set automatically when you edit the price by hand; untick to let the price rule take over again); for every product "Media condition", "Sleeve condition", "Discogs release ID" (links the record to a Discogs release for listing and enrichment), "Purchase price" (for the margin report) and "Margin-scheme item (second-hand, bought without deductible VAT)". On a linked record, conditions and release ID copy the Discogs listing and a shop change is not sent: the conditions are put back daily (change them on Discogs), the release ID by a re-import.

= Which warnings does RecordToko show in wp-admin? =

When shop-stock practice mode is on, shop sales are not reflected on Discogs yet or the daily reconciliation hit its safety brake; when Discogs refuses your token or it belongs to another account; on a copy of your site (see Installation); and when a listing is linked to more than one product or a deleted product may still be for sale on Discogs. Each says where to act.

= What do I need for Fair/Shop Scan? =

Your shop on HTTPS with pretty permalinks, a phone with a camera and a label printer for 29 mm stickers: see Requirements and "Why this printer". Setup: see Installation.

= Can a customer sell a record by scanning my sticker? =

No. A customer's camera only follows the address to Discogs or your shop. Only a logged-in user with the `recordtoko_scan` permission, in the app, can register a sale.

= What is the difference between Fair and Shop mode? =

In **Fair** mode (the default) a scan only lowers the stock. No order, revenue or invoice is created: fair sales do not appear in WooCommerce orders, on RecordToko's Orders tab or in the VAT margin report.

In **Shop** mode every scan becomes a completed WooCommerce order for one copy at the record's shop price, with the order note "Fair sale". WooCommerce lowers the stock itself, and the sale counts in your orders and reports. Taxes are calculated as for a normal order at the shop's base address, so the total is the shop price also when you charge normal VAT; products under the margin scheme or exemption carry no VAT. The order has no customer and no payment method, and you cannot enter the price actually agreed in the app. Undoing the scan cancels the order. No "New order" e-mail is sent, and the app says at the top that each scan is recorded as an order.

Either way the Discogs listing follows.

= I sell as a business. What must I keep? =

As a business you normally keep your own record of every sale (date, price, how it was paid; under the margin scheme also the purchase price); ask your accountant what your country requires. Fair mode keeps none of this, in WooCommerce or on the phone beyond a week. Shop mode records an order per scan, but at the shop price, not necessarily the price you agreed. General information, not tax advice.

= Can a helper scan without being an administrator? =

Yes. Give their WordPress user (or role) the capability `recordtoko_scan` with a role-editor plugin. Such a helper sees and sells published products only and gets no other admin access; administrators and shop managers scan every product, and only they see the Fair/Shop Scan page. Every scanner logs in with their own account, and the scan log keeps for 30 days who scanned what: tell your staff. The server accepts at most 120 sales and undos per minute per user; the app's queue sends the rest later, so no scan is lost.

= How do I sell a record, step by step? =

1. The customer pays (the price is on your own label, or on the sticker if you chose so).
2. Open the app: the Scan tab starts the camera (or tap "Start camera").
3. Hold the QR sticker in the frame ("Point the camera at a QR sticker").
4. A confirm card opens with the photo, artist, title, "Cat. no.", the "Media" and "Sleeve" condition, your Discogs location, the stock and both prices. Check that it is the right record and copy.
5. Tap the big **Sold** button: "Taken offline" (with several copies for example "Taken offline — 1 left"). RecordToko then takes the Discogs side in the background (in tests 18 to 30 seconds).
6. Same customer buying more? Keep scanning ("Customer 4 · 2 records").
7. Next customer: tap "Next customer" ("Customer 5 — new sale"; grey until you scanned something). This keeps each customer's records together, so you can undo a whole sale at once. Numbers start again every day.

Messages appear at the top; tap one to close it. A double tap on Sold, or a sticker left in front of the camera, counts as one sale.

No sticker on the sleeve? Tab Search: type at least two characters of the artist, title, catalogue number or SKU (every word must match), or a whole Discogs listing or release number. Tap the record for the same confirm card, then "Sold". Search shows up to 20 published products.

Records only in your webshop carry the label "Shop only (not on Discogs)"; selling them changes only the shop stock. Products without stock management (for example made to order) have no Sold button.

= What if the record was just sold on Discogs or in the webshop? =

When you scan a record, your shop reads its Discogs listing and newest orders and checks your webshop orders; the card says what it found ("Sold on Discogs — do not hand it over yet"). Last copy just sold elsewhere? Nothing is booked until you choose: "Sell online" leaves it to that buyer (put it aside); "Sell to this customer" books the sale and lists the Discogs order (reason Item Unavailable) or webshop order to cancel by hand. Offline nothing is checked: a clash shows under Today ("sold twice") once sent. Discogs not answering? You can still sell.

= What do the app's messages mean? =

* "Taken offline": done. The shop stock went down; Discogs follows by itself.
* "Already offline / sold — nothing changed": the record was already at 0, perhaps just sold online. Check your shop orders and Discogs before you hand it over.
* "Already processed": this scan was already counted (for example a double tap).
* "Sent, but not sold (…)", and a red "… not sold — see Today": a scan sent later that the shop did not book, as the record was already offline or sold. You handed it over, so it may be sold twice: check your orders and Discogs, then tap "Checked" on Today.
* "Made to order — nothing to take offline": the product has no stock management.
* "Saved — sent as soon as there is a connection": no connection; the scan waits on the phone.
* "Failed" (and a red "… failed — see Today"): the shop could not process the scan; tap "Try again" on Today.
* "Not one of our QR codes": a QR code from somewhere else; use Search.
* "Not found in the shop": the record is not (or no longer) in the shop.
* "You are logged out …": tap "Log in"; your scans are kept.
* A RecordToko warning at the top (see Installation, "The Fair/Shop Scan page"): a sale will not reach Discogs, or will delete there. Fix the setting or stop scanning.
* "This browser does not keep your scans …": it cannot store anything (for example private browsing); keep the app open until everything is sent.
* "Could not save on this phone …": its storage connection dropped; close the app completely, open it again and repeat.
* "Camera not allowed …" or "The shop blocks the camera …": see "The camera is blocked. What now?".

= How do I undo a sale? =

Open the Today tab: your sales are grouped per customer ("Customer 4 · 14:32"). One record back: tap "Undo" next to it and confirm. The whole sale back: "Undo whole sale". Undo works without a connection too; it then waits in the queue like a sale.

* **Single copy**: shop stock +1, and RecordToko puts the Discogs listing back For Sale (not when it sold on Discogs too: it stays off sale for that buyer).
* **Several copies**: shop stock +1, but raise the quantity on Discogs yourself (RecordToko never raises it; the app says so).
* **Shop mode**: the order the scan created is cancelled, and WooCommerce puts the stock back.

A sale from an earlier day cannot be undone in the app: raise the stock by hand in WooCommerce (and on Discogs if needed).

Today shows today's scans, plus older ones still waiting or failed (kept a week), each with its state, such as "processed", "not sold" or "failed". After a fair, check that nothing is orange or red any more (a "not sold" scan stays red until you tap "Checked").

= Does the app work without internet? =

Yes. Every scan goes into a queue on the phone first:

* An orange button at the top shows how many scans wait, for example "3 waiting for a connection": tap it to send now, otherwise they go by themselves, retried every 30 seconds.
* "Offline" at the top means the phone has no network.
* Every scan counts once, even if it is sent twice: the server remembers each scan for 30 days.
* Without a connection the app may show only the record's code ("No connection: details unknown …"): check the label yourself.
* If one scan keeps failing on the server, the others still go through; after three rounds that one is marked failed with "Try again". When the whole site is unreachable or busy, nothing is marked failed: the queue waits.

The first time you open the app you need a connection, and searching and printing always need one. At the end of the day, leave the app open until everything is sent.

= What does a customer see when scanning a sticker? =

The sticker holds a short address on your own shop, `https://YOUR-SHOP/Q/<product number>`. A customer who scans it with an ordinary phone camera lands on:

* your Discogs listing of that record, while it is in stock and listed;
* the record's release page on Discogs once it has sold (or has no listing);
* the product page in your shop, when the record has no Discogs release;
* your shop's home page, when the product is not public (draft, private, hidden from the catalogue or password-protected) or no longer exists.

The address is a plain redirect: it sets no cookie, adds no tracking and is never indexed by search engines.

= Do printed stickers keep working? =

Yes. The address does not change when you change the app address or update RecordToko. Once Fair/Shop Scan has been on, it also keeps working after you switch it off, as long as RecordToko is active, the product exists and permalinks are not "Plain". Moved your shop to another address? Keep the old one redirecting, for customers' cameras.

= Which languages does the app speak? =

English, plus every language RecordToko has a translation for on your site, chosen with a button at the top right (for example "EN | NL"). The choice is saved for your user account only. Translations are read from `wp-content/languages/recordtoko/` first (your own files, never touched by updates), then from `wp-content/languages/plugins/`.

= The camera is blocked. What now? =

The shop must run on HTTPS: browsers only give a page the camera over HTTPS. Some servers and security plugins also send the header `Permissions-Policy: camera=()`, which forbids your whole site the camera: Chrome, Edge and other Chromium browsers then block it without asking (Safari on the iPhone ignores it), and the app says "The shop blocks the camera …". Change `camera=()` into `camera=(self)` where the header is set (often `.htaccess`, the server configuration or a security plugin) and keep the rest of the header.

"Camera not allowed …": the browser itself refused. Allow the camera for your shop (usually via the icon left of the address bar), reload, and tap "Start camera".

= What exactly is on a sticker? =

The QR code (15.5 mm, readable from a little distance); under it, in small bold type, "Artist – Title" on one or two lines (shortened with "…"), to match stickers to sleeves; and the grading as "media / sleeve", for example "VG+ / VG". More under the gear at the top of the app or WooCommerce → Fair/Shop Scan: label · cat. no., format · year, the location white on black, a price (large; the QR code is then 13.5 mm). Each line makes the sticker longer.

= How do I print one sticker again, or several copies? =

Damaged or lost: tab Search → tap the record → "Print sticker", or "Add to sticker queue" to print it later with others. "Has a sticker" and "No sticker after all" set its sticker state by hand. Several copies of the same record share one QR code: print one per copy ("Listed on Discogs" can, with "All copies"). Every scan counts as one copy.

= How do I print from my iPhone? =

After "Print" the iOS share sheet opens: choose Print, then the printer. If fetching the stickers took a moment, a "Print sticker" button appears first - tap it. iOS takes the sticker size from the PDF, also for a stack of stickers. Keep the app open and the phone unlocked while printing. Printing from Android phones is untested.

= Why only Chrome for printing on a laptop? =

The stickers open as a PDF in a new tab (allow pop-ups for your shop). Chrome's own print dialog prints them exactly, provided the driver offers the sticker's paper size (see Installation). Browsers that always use the Mac's system print dialog (tested: Vivaldi) turn the sticker a quarter turn, also a square one; Safari shrinks it. Other browsers and Windows are untested.

= Do I have to buy the Brother QL-820NWB? =

No, but it is the only printer tested. Its roll, the **DK-22210**, is 29 mm continuous paper, so the PDF sets the sticker length (26 mm or more), with the QR code and text clear of the cut edges. Other AirPrint label printers with a 29 mm continuous roll may work: print one sticker first and check that it scans.

= Troubleshooting: the app shows a 404 or a WordPress page =

Check that Fair/Shop Scan is switched on, that the old separate plugin is not active and that permalinks are not "Plain". Then go to Settings → Permalinks and click Save once.

= Troubleshooting: a notice says the module needs its QR and PDF libraries =

Files are missing: reinstall RecordToko from wordpress.org.

= Troubleshooting: scans do not reach Discogs =

Look at the warnings at the top of the app or on the Fair/Shop Scan page. Discogs is only updated when RecordToko has an access token, "Practice mode — Discogs" is off, "Follow shop sales on Discogs" is on and the site is the one the token was saved on. The Sync tab's activity log shows what RecordToko did with each sale.

= Troubleshooting: scans stay orange =

The orange "… waiting for a connection" button: check the phone's connection and tap it. If the app says you are logged out, tap "Log in": your scans are kept.

= Troubleshooting: nothing comes out of the printer =

A half-sent print job may be stuck, and the printer then refuses everything. Switch the printer off and on, cancel the job (on the iPhone: app switcher → Print Center), and print again. Keep the app open and the phone unlocked while printing.

= Troubleshooting: the sticker is tiny, turned or shrunk =

Tiny from a laptop: the driver's default label size was used; set up the sticker's size (see Installation, "Setting up Chrome") or print from your phone. Turned or shrunk: printed from another browser, or through the system dialog. Use Chrome's own print dialog.

= Troubleshooting: a question mark in the sticker text =

The sticker font knows Western European characters only; other scripts (such as Japanese or Cyrillic) print as "?". The QR code is unaffected.

= Troubleshooting: no catalogue number or condition on the card =

Older products may miss these details; the daily reconciliation fills them in for records still linked to a Discogs listing (not in practice mode for shop stock). Unlinked records: set the conditions in the product editor.

= Will RecordToko support other marketplaces, like eBay? =

Maybe: eBay is feasible (with your own free eBay developer keys), Vinted has no open API. Ask for it in the support forum; the next channel follows demand.

== Screenshots ==

1. Settings: your Discogs token and the price rule that maps Discogs prices to shop prices.
2. Import: upload a CSV or fetch your inventory straight from Discogs.
3. The mandatory dry-run preview - see exactly what will happen before anything is written.
4. Live progress with a running change log while the import processes in the background.
5. The result: a complete WooCommerce product with cover, condition, tracklist and Discogs attribution.
6. The Sync tab: practice mode, both sync directions, conflicts and the live activity log.
7. The VAT tab: margin-scheme settings, the margin report and the five-country reference.
8. Margin-scheme products show the mandatory mention instead of a VAT amount — on the product page and the order confirmation.
9. The List on Discogs tab: pick conditions, compare with Discogs price suggestions and create Draft listings — publishing stays a deliberate step.
10. The Orders dashboard: your latest Discogs and shop orders side by side, per-channel totals and your slowest movers.

== Upgrade Notice ==

= 0.8.2 =
Scan app: choose what is on the sticker (title on two lines, label, format, grading, storage location, price), in the app with a live preview or in wp-admin. Leave it alone and the sticker stays as it was.

= 0.8.1 =
Scan app: the card and a sticker about to be printed now show the media and sleeve condition of now, when you regraded a record on Discogs since the last daily reconciliation. Search now leaves out sold records; the new gear brings them back.

= 0.8.0 =
The daily reconciliation now lets the media and sleeve condition follow Discogs: in the record details, and in the description and short description where RecordToko wrote them. A grade typed in the shop for a linked record is put back to what Discogs says.

= 0.7.9 =
Scan app: new sticker print jobs put the record listed last first, from the Stickers list and from the sticker queue, so the pile of stickers lies the same way as your stack of records.

= 0.7.8 =
Fix for following a split listing (0.7.7): a copy of the same record that you list on Discogs minutes after a sale is no longer taken for the copies Discogs moved to a new listing.

= 0.7.7 =
A record whose Discogs listing is split after a sale follows the new listing instead of coming back as a second product. The scan app checks Discogs and the webshop before booking a sale. New: the format attribute at import, "Fill the format" and "Fetch now".

= 0.7.6 =
Scan app: a sticker queue, printing what you listed on Discogs since a moment, and numbered print jobs that resume where the paper ran out. A staging copy of your site writes nothing to Discogs. The daily reconciliation runs in portions. Till (POS) sales are booked as shop sales.

= 0.7.5 =
A record whose Discogs order was cancelled comes back in the shop within minutes, also after the daily reconciliation unlinked it as sold. Such records unlinked by an earlier version are listed in the Sync log for you to check.

= 0.7.4 =
Fair/Shop Scan: the Stickers list shows the shop and the Discogs price, a price on a sticker gets a space after the currency symbol so it stays readable, and the search fields have a clear (×) button.

= 0.7.3 =
A record listed from the shop with more copies than its Discogs listing keeps its extra copies when the listed copy sells on Discogs, and when "Discogs → shop" is off. Stickers can show only those whose price changed since printing.

= 0.7.2 =
Fair/Shop Scan: a search field and sleeve photos in the Stickers list, and a redesigned app that follows your phone's or computer's light or dark mode.

= 0.7.1 =
Fair/Shop Scan can print a price on stickers (shop or Discogs price, off by default) and finds records by Discogs number. The Notes line follows Discogs, and a record listed from the shop with more copies than its listing keeps them after a shop sale.

= 0.7.0 =
New, off until you switch it on: Fair/Shop Scan, sell records at a fair or in a shop by scanning the QR sticker on the sleeve with your phone. Imports now also store the catalogue number; the daily reconciliation fills in missing details on older linked products.

= 0.6.2 =
With "Add new Discogs listings to the shop automatically" on, new Discogs listings now reach the shop within minutes instead of once a day.

= 0.6.1 =
Recommended before you switch off practice mode for Discogs: every change the plugin makes to a listing now keeps your own notes, offers setting, location, weight and own reference exactly as they are, and is checked afterwards.

= 0.6.0 =
Fixes records with several copies that stayed at 1 in the shop after updating from 0.4 or earlier (repaired automatically where safe), and records sold at home or in wp-admin that could come back in stock. New: optional automatic import of new Discogs listings.

= 0.5.1 =
Listings deleted on Discogs now take the record out of stock in the shop (with a safety brake), a deleted listing is no longer logged as an error, and Draft/Expired can optionally count as sold out.

= 0.5.0 =
Sync now follows the number of copies per Discogs listing and never restocks a sold record by itself. Practice mode is split per direction; both stay on after the update — review the Sync tab. Daily restore points added.

= 0.4.1 =
Small polish: the Listen tab with YouTube previews is now optional (Settings).

= 0.4.0 =
Bulk Draft creation for your whole stock, a combined Discogs+shop Orders dashboard with per-channel totals, and a slow-movers list. Practice mode still guards everything.

= 0.3.0 =
List your shop records on Discogs (Draft-first, with price suggestions) and lock hand-set prices against re-imports. Practice mode still protects everything.

= 0.2.0 =
Two-way sync and VAT tools. The sync starts in PRACTICE MODE: it changes nothing until you switch that off on the new Sync tab — safe to update.

= 0.1.1 =
Recommended for everyone: prices written with a comma are now refused instead of imported incorrectly, uninstalling removes all stored data including your access token, and products that RecordToko did not create are never touched.

== Changelog ==

= 0.8.2 - 2026-12-17 =
* New: Fair/Shop Scan: choose what is on the sticker, for the whole shop: in the app (gear → "What is on the sticker", with a live preview of your own records) or under WooCommerce → Fair/Shop Scan. "Artist – Title" on one or two lines, label · cat. no., format · year, the grading, the storage location in a black bar, and the price. Each line makes the sticker a little longer (26 mm by default, up to 35.3 mm); one print job keeps one length, and the app warns when it changed.
* Changed: the "(format, year)" the import adds to a product name is no longer on the sticker.
* Changed: right before printing, the app reads Discogs only when the sticker carries something from there (grading, location or a price); that read now also brings the storage location up to date.
* Nothing changes if you leave the setting alone: 26 mm, the same lines.

= 0.8.1 - 2026-12-17 =
* New: the scan app's read of a record's Discogs listing (the card after a scan or search, after a sale, and right before up to 10 stickers are printed) lets the media and sleeve condition follow Discogs as the daily reconciliation does: the record details, and the description and short description where RecordToko wrote them. The card shows a grade or price that just changed in bold (a new grade does not hold up a tap on Sold), and the sticker carries the grade of now. Not in practice mode for shop stock and not while the daily reconciliation runs; the grade comes from the same read as the price, and nothing is sent to Discogs.
* Changed: stickers are read on Discogs before printing with every "Price on sticker" setting, as the grade is on every sticker (before: only when the price on it depended on Discogs). The limits stay: up to 10 stickers and at most 3 seconds in all; when Discogs is slow or busy, the sticker shows what the shop has.
* New: Fair/Shop Scan: swipe a card or other sheet down to close it, as a tap beside it does (not while a tap on Sold waits for its check). Opening a card no longer leaves the Search field focused, so the keyboard cannot come back over its buttons.
* New: Fair/Shop Scan: Search leaves out sold records, with a button for the ones it found; a switch under the new gear (Settings) shows them again on that phone. A scanned sticker still opens the record.

= 0.8.0 - 2026-12-16 =
* New: the daily reconciliation lets the media and sleeve condition of a linked record follow its Discogs listing: in the record details (scan app, stickers), in the "Media condition" and "Sleeve condition" lines of the description and in the short description. Text changes only where it still reads as RecordToko wrote it, each line on its own (also the empty Sleeve condition line of a record imported without a sleeve grade); text you edited stays yours and the Sync log says so once. An empty grade on Discogs never clears one. Not for sold listings; a record listed from the shop keeps its own text (only the record details follow). With "Practice mode — shop stock" on it only logs what would change; at most 300 products a day, shared with record details and notes; nothing is sent to Discogs.
* Changed: a grade typed in the shop for a linked record is put back to what the listing says (the product editor says so); change it on Discogs. A re-import no longer overwrites a grade a product already has: the daily reconciliation follows a change from live data, as an export can be older.
* Fix: the short description of a record without a sleeve grade no longer ends in a slash.

= 0.7.9 - 2026-12-16 =
* Changed: every sticker print job in the scan app puts the record listed last first: "Print all" under "Listed on Discogs" as the list shows it, and the sticker queue however its records were ticked (the queue shows that order too). The printer lays each sticker under the one before, so with the oldest printed first (0.7.6 to 0.7.8; the queue in the order ticked) the pile of stickers lay the other way round from the stack of records. Every record the app gets (scan, Search, Stickers list) now says when it was listed on Discogs, or else added to the shop. A record queued before the update gets that moment when the Stickers list or Search shows it again; until then it prints after the others. A print job started before the update keeps its order and numbers; start a new one to print newest first.

= 0.7.8 - 2026-12-15 =
* Fix: following a split listing (0.7.7) no longer takes a copy you list yourself for the copies Discogs moved. The record follows a new listing only when it was posted from a minute before to two minutes after the order (Discogs posts it in the same second; half a minute either side when the listing's quantity was never read), and not when the record's own count says its listing sold out. A remainder that sold in its turn is followed on only to a listing posted no later than two minutes after it was seen sold. Before, when the last copy of a listing sold while the shop still had a copy (listed from the shop with more copies) or a shop sale open on Discogs, a copy of the same release, condition, sleeve and location you listed later could be linked to the record instead, and with a shop sale open its quantity was lowered on Discogs.

= 0.7.7 - 2026-12-15 =
* Fix: when one copy of a Discogs listing with more copies sells, Discogs marks that listing Sold and moves the copies left to a new listing. RecordToko now moves the record's link to that new listing, keeping its SKU, stock and counters, so those copies no longer come back as a second product through the automatic import or the daily reconciliation. New listings of that release wait until the record has followed; "Recent sync activity" shows each move.
* New: an import gives each record your shop's format attribute ("Format" or "Formaat", terms LP, 12", 10" and 7") when the shop has it and the record has no format yet; nothing is overwritten and no term is created. For records imported earlier, "Fill the format" on the Import tab counts what it would do, then reads the format from the title RecordToko gave them, 50 at a time, with progress and Stop. Nothing is sent to Discogs; price, stock and status stay as they are.
* New: Fair/Shop Scan checks a record before it is sold. When you scan it, the shop reads its Discogs listing and newest orders (read only, at most 20 requests a minute) and looks for webshop orders that hold it, and the card says what it found. When the last copy was just sold on Discogs or in the webshop, nothing is booked until you choose "Sell online" (kept for that buyer) or "Sell to this customer" (booked; the app and the Sync log say which Discogs or webshop order to cancel by hand). A scan sent later that clashes shows under Today as "sold twice". When Discogs cannot be checked, you can still sell.
* New: a Discogs sale the scan app sees before the shop has taken it off starts an order check in the background (at most once a minute).
* New: the scan app's read of Discogs brings the record's Discogs price up to date as the daily reconciliation does (the shop price too with "Let the shop price follow a changed Discogs price" on), also right before up to 10 stickers with a price are printed, so the card and the sticker show the price of now.
* New: "Fetch now" in the app's Stickers tab (shop managers and administrators) gets the listings you just put on Discogs into the shop at once: one order check with new listings, at most once every 15 seconds, also with the automatic import off. It says what came of it, or what is in the way.
* New: Search and the Stickers list show the label with your Discogs location ("Joe Gibbs / Box 12") in place of the catalogue number. Imports keep the label; older records read it from their description.
* Changed: the Stickers list shows the record added last on top, under every filter, in a search and under "Listed on Discogs"; "Load more" goes on below the last record shown. Stickers still print oldest first ("Print all", "Select all"); the sticker queue keeps its own order.
* Fix: Fair/Shop Scan: undoing a sale no longer puts a copy that went to a Discogs buyer back on sale; when that order was cancelled since, the app says to put the record back on sale yourself. A cancelled Discogs order no longer brings back a record sold here after its link was archived.
* Fix: Fair/Shop Scan: a tap on Sold while the card is still checking is not booked at a price the card did not show; a sale and an undo read the stock of that moment; a sticker is never printed from a PDF fetched long before; a helper no longer sees the order numbers of a shop manager's sales on the same phone.
* Fix: a record sold twice in the shop (by scan while a webshop customer paid) is no longer raised to 0 by the daily reconciliation, so cancelling one of the two sales cannot put a record that is gone back in stock.
* Fix: a new listing posted after the orders were last read waits for the next order check: it may hold the copies left of a sale not seen yet. A product with a "Formaat" text attribute of its own gets no second format.
* Developers: new routes GET rtfs/v1/check/{code} and rtfs/v1/fetch-now (POST, GET); rtfs/v1/sell accepts ask and force; filters rtfs_discogs_checks_per_minute (0 turns the scan app's look at Discogs off), rtfs_discogs_sale_cache and rtfs_orders_soon. The import fills the attribute rtfs_format_taxonomy names.

= 0.7.6 - 2026-12-09 =
* New: Fair/Shop Scan has a sticker queue: records you tick, or add from their card in Search, stay queued through searches, filters and restarts. Print it from the Stickers tab or from the queue bar in Search.
* New: "Listed on Discogs" in the Stickers list shows what you put on Discogs in the last hour, today or since a chosen moment, oldest first, with one sticker per record or one per copy.
* New: every print is a numbered print job, in portions of 200. Paper or ink ran out? Tap the last good sticker to continue from the next one, or mark everything up to there as printed.
* New: Search, the record card, the sticker list, the queue and the print job show the shop price, the Discogs price, the grading, your Discogs location and the sticker state, so two copies can be told apart; "Has a sticker" and "No sticker after all" on the card set that state by hand. Imports and the reconciliation now store each listing's location and listing time.
* Fix: Fair/Shop Scan: the app's file addresses carry a fingerprint of the files, so a phone that keeps them always gets the current app.
* Fix: Fair/Shop Scan: a scan that waited for a connection is booked in the mode of the moment it was scanned (a helper's scan up to 3 days back); a sale or undo cut off halfway is not counted twice or skipped; undoing a sale whose order was already cancelled changes nothing; a late sale the shop did not book stays red on Today until you tap "Checked".
* Fix: Fair/Shop Scan: helpers no longer see variations of draft or private products; stickers keep working after a deactivation while the module is off and after a change of shop address; the changed-price count no longer slows down the Stickers list.
* New: staging sites and copies. RecordToko remembers the address your token was saved on; on any other address nothing is sent to Discogs, only logged, and wp-admin says so ("This is my live shop now" after a move); the app shows its practice-mode warning. Saving a token on a copy makes that copy the live shop. A copy restored from a backup made before your live shop ran 0.7.6 is not recognised: switch on "Practice mode — Discogs" on it yourself.
* New: a token Discogs refuses is not saved, and the Settings tab shows the Discogs account a token belongs to. When Discogs refuses the token later, a notice on every admin page says nothing is synced until you replace it. A token of another Discogs account waits until you confirm the change.
* New: tills (POS plugins) that set the stock without an order, such as PayPal Zettle and Square, are booked as shop sales and reach Discogs. Stock changes RecordToko could not see (while deactivated, or written by another plugin past WooCommerce) are booked as open shop sales at the next daily reconciliation; nothing is sent to Discogs for them.
* New: Sync setting "Let the shop price follow a changed Discogs price" (off by default): the daily reconciliation applies your price rule to a changed Discogs price, except hand-set prices and records listed from the shop. Nothing is sent to Discogs.
* New: a sold listing back for sale on Discogs that was not linked back is listed on the Sync tab under "Sold records back for sale on Discogs", with "Link back".
* Changed: the daily reconciliation reads the Discogs inventory page by page, in portions of about 30 seconds that carry on in background jobs, so a large shop no longer runs out of memory; only one runs at a time. The Sync tab says when a shop passes 10,000 listings or 5,000 linked records (restore points).
* Changed: an order on hold (bank transfer, cheque) takes the copy out of the shop, but its Discogs listing stays for sale until the order is paid; the Sync log now says so per record.
* Changed: only simple products can be listed from the shop; a linked record changed to a variable product, or a sold variation of it, is flagged in the Sync log.
* Changed: moving a linked product to the bin or deleting it does not change Discogs; if Discogs may still offer the record, the Sync log and a notice say so. A record restored from the trash is checked against Discogs at once.
* Changed: the change log keeps 180 days (import and listing lines for good); lines that ask you to act are shown in your language.
* Fix: a copy that comes back without a full cancel (a partial refund with restock, a removed line, an order back to pending) puts a single-copy listing back on sale. A cancelled order or a stock raise no longer publishes a Draft you have not published.
* Fix: a shop sale Discogs did not answer is sent again after 15 minutes, 1 hour and 4 hours, then you are asked to settle it by hand. A second sale during a quantity push is no longer lost, and after you lowered a quantity by hand as asked, the next sale no longer lowers it again.
* Fix: turning off "Manage stock" on a linked record is not booked as every copy sold, and Quick Edit from a Products list loaded before a sale no longer puts the sold copy back. A queued push sends nothing once its setting is off.
* Fix: the first order check no longer books your whole Discogs order history: it starts two hours back. A Discogs order counts as seen only once its sales are applied, and a Discogs sale never overwrites a shop sale saved at the same moment.
* Fix: a record just sold on Discogs no longer comes back as a phantom copy: the reconciliation reads new orders first and reads a listing again before it raises the shop stock. A long reconciliation no longer rolls back the order check, so a Discogs order cannot be applied twice.
* Fix: the safety brake checks a sample with Discogs; confirmed deletions are then processed a portion per night instead of staying blocked, and every linked record is checked, not the first 5,000.
* Fix: a quantity lowered on Discogs while the listing is Draft or Expired settles the open shop sale; "Unreflected shop sales" no longer asks to take an offline listing offline; a listing linked to more than one product is named in the log and a notice.
* Fix: switching "Discogs → shop" back on runs a full reconciliation at once; a new check interval takes effect after a running check; shops without a token no longer query the scheduler on every page view.
* Fix: a re-import no longer lowers the extra copies of a record listed from the shop or hides a sold record whose listing was paused. A record imported as a draft is published again once its listing is For Sale; a Draft published on Discogs itself leaves "Drafts ready to publish".
* Fix: an import that creates records is followed by a full reconciliation, so a record sold since the export leaves the shop at once. "Download prepared export" takes the newest export. A CSV with a UTF-8 BOM (Excel "CSV UTF-8") or a field ending in a backslash is read correctly.
* Fix: resetting a stuck first import no longer stops the automatic import; after a database restore a listing made from a shop product is not imported twice; split releases name every credited artist; "Round down to x.99" keeps the Discogs price when a reduction exceeds the price.
* Fix: "Publish selected drafts" runs in the background, so a large selection is no longer cut off; a Discogs listing is never created twice after a time-out; batch actions stop at once when Discogs keeps answering "too many requests".
* Fix: Orders tab: cancelled and merged Discogs orders no longer count in Insights, and a slow Discogs no longer holds the page.
* Fix: VAT: the margin-scheme or exemption mention is on every new order line, also for orders made in wp-admin, by a till or by a Shop-mode scan, and each line keeps its purchase price and margin status, so a past month's report stays the same.
* Fix: VAT: the margin report and turnover monitor count an order in the month it was paid; the report names orders refunded later, other currencies (left out) and deleted products. A saved carryover counts only for the next month; one saved with 0.7.5 or older is not applied: type it in once under Carryover.
* Changed: VAT: the globalisation report calls its deduction "Purchase price of the records sold"; the optional "Purchases this period" takes your total purchases instead. The Settings and List tabs warn when WooCommerce adds tax on top of prices copied from Discogs.
* Fix: restoring a restore point leaves records you trashed since in the trash; a restore point the database refuses is reported.
* Security: titles and record details from Discogs are saved as plain text. Privacy: the scan log is cleaned up daily, also when nobody scans; the Orders tab caches only what it shows (no addresses).
* Changed: uninstalling keeps your products with their Discogs details, link and sync counters, so a reinstall carries on; it removes the remembered shop address and the reconciliation's progress.
* Developers: rtfs/v1/products accepts since (ISO 8601), rtfs/v1/stickers.pdf accepts repeats=1, new POST rtfs/v1/stickers/unprinted; filters recordtoko_log_keep_days, rtfs_home_addresses and rtfs_helper_scan_age_max.

= 0.7.5 - 2026-12-08 =
* Fix: when a Discogs order was cancelled after the daily reconciliation had unlinked its sold record, Discogs put the listing back on sale but the record stayed sold out in the shop. The reconciliation now links the listing to its record again and restores the stock - only when it is clear which record and which copies it is, and nothing changed the record's stock in the shop since; otherwise the Sync log asks you to check the record and the listing. A record unlinked by an earlier version is always left to you: those versions did not record the shop sales still open on Discogs.
* New: the order check also looks at your latest cancelled Discogs orders (one extra request), so a record whose order was cancelled is back in the shop within minutes instead of the next day.
* Changed: when a link is archived, RecordToko also records the shop sales still open on Discogs, whether you listed the record from the shop, and any later stock change in the shop, so a cancelled order brings back only the copies that are really there.
* Changed: "Recent sync activity" on the Sync tab also shows a restored link.

= 0.7.4 - 2026-12-06 =
* Changed: a price on a Fair/Shop Scan sticker gets a space between the currency symbol and the amount when the shop's price format has none ("€ 17,99" instead of "€17,99"): in bold thermal print the two ran together. Only on the sticker; the app and the "price changed since printing" check keep the price as the shop shows it.
* New: the Stickers list of the app shows both prices of each record, the shop price and the Discogs price, so you can compare them before printing; the one that goes on the sticker is in bold.
* New: the search fields on the Search and Stickers tabs of the app have a clear (×) button, so you can start a new search straight away.

= 0.7.3 - 2026-12-06 =
* Fix: when the one copy of a record listed from the shop sold on Discogs, the daily reconciliation set the shop stock to 0, also the copies that were never on Discogs. The shop now keeps those copies and only the link is archived (list the record again to sell them on Discogs too). If the Discogs order has not reached the shop yet, the reconciliation waits a day, so the order still lowers the stock when it arrives.
* Fix: with "Discogs → shop" off and "Shop → Discogs" on, a shop sale from the extra copies of a record listed from the shop took its listing to Draft. RecordToko now reads the listing first (without touching the shop) and only lowers it for the copies it really holds.
* New: Fair/Shop Scan Stickers can list only the stickers whose price changed since printing ("Only with a changed price"), with their count, so you know which to print again.

= 0.7.2 - 2026-12-06 =
* New: Fair/Shop Scan Stickers has a search field. It finds records the way Search does (artist, title, catalogue number, SKU, Discogs number); the format filter and "Only without a sticker" still apply.
* New: sleeve photos in the Stickers, Search and Today lists of the app.
* Changed: the Scanner app has a new look: light or dark following the device, large titles, grouped lists, a floating tab bar over the camera, and the record card as a sheet. On a wide screen (a laptop) the tabs become a sidebar and the record card opens in the middle.

= 0.7.1 - 2026-12-05 =
* New: "Price on sticker" (WooCommerce → Fair/Shop Scan): no price (default), the shop price as your shop shows it (sale price and tax display included), or the Discogs price, which a customer sees after scanning. With a price the QR code is 13.5 mm and the price is printed large underneath. The Stickers list shows the price each sticker gets, says when a record without a known Discogs price gets the shop price, and marks stickers whose price changed since printing.
* New: RecordToko keeps the Discogs price of every linked record (imports, the daily reconciliation, price pushes, listing from the shop).
* New: the Notes line of an imported product's description follows your listing notes on Discogs at the daily reconciliation. Only that line changes; a line you edited in the shop is left alone and logged once. After the update the current notes are only recorded, so nothing changes at once.
* New: Fair/Shop Scan Search also finds a record by its whole Discogs listing or release number, and puts it first.
* Changed: the daily reconciliation fills in record details and Notes lines for at most 300 products a run; the summary line says how many are still to do.
* Fix: a record listed from the shop with more copies than its listing holds kept losing its extra copies at the first shop sale (stock to the listing's quantity, listing to Draft). The shop now keeps its stock and the listing stays For Sale until you raise its quantity on Discogs; sales meanwhile are remembered, also when the quantity is raised later.
* Fix: ticking Fair/Shop Scan while the separate plugin "RecordToko Fair Scan" is still active no longer promises a menu page; the notice says to deactivate that plugin.

= 0.7.0 - 2026-11-21 =
* New: Fair/Shop Scan, a module inside RecordToko (formerly the separate plugin "RecordToko Fair Scan"). Off by default; switch it on under WooCommerce → Discogs Sync → Settings → "Selling at a fair or in a shop". A phone app (Scanner, at /scanner/ on your shop, installable on the home screen, works offline) sells a record by scanning the QR sticker on its sleeve: the shop stock goes down and RecordToko takes the Discogs side, as with a webshop sale. Customers who scan the same sticker land on the record's Discogs listing. Print stickers (29 × 26 mm) from the app.
* Fair/Shop Scan settings (WooCommerce → Fair/Shop Scan): mode Fair (a scan only lowers the stock) or Shop (each scan is also a completed order), the app address, and who can scan (shop managers and administrators, on every product; others with the capability recordtoko_scan, on published products only). A brake of 120 sales or undos per user per minute; the app's queue waits and sends the rest later.
* If the separate plugin "RecordToko Fair Scan" is still active, the module stays off and says so; deactivate the plugin and switch on the module. Stickers, settings and scan history carry over, the app keeps its address.
* New: imports also store the catalogue number on every product (media and sleeve condition and release id were already stored). The daily reconciliation fills in missing condition, catalogue number and release id on older products that are still linked to a Discogs listing, from the inventory it already reads: only missing values, never overwriting, not while "Practice mode — shop stock" is on, and not on a day the safety brake stopped the run.
* The QR and PDF libraries are bundled under RecordToko's own prefix, so they cannot clash with other plugins.

Versions 0.1.0 to 0.6.2: see changelog.txt in the plugin folder.
