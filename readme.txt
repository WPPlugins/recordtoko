=== RecordToko ===
Contributors: original69
Donate link: https://ko-fi.com/4eachother
Tags: discogs, woocommerce, vinyl, records, import
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.6.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Import and manage your Discogs record inventory in WooCommerce.

== Description ==

Built for record shops and collectors who sell on Discogs and want their own webshop next to it - without maintaining two inventories by hand.

RecordToko imports your Discogs marketplace inventory straight into WooCommerce, so you don't have to list every record twice.

**Features**

* Import from a Discogs inventory-export CSV, or fetch and download the export directly from Discogs from inside wp-admin.
* Enriches each listing with cover image, tracklist, and genres/styles from the Discogs release catalogue.
* Price rules: apply a percentage or fixed adjustment to Discogs prices, with an optional floor price and psychological (x.95) rounding, plus a per-item override at import time.
* A dry-run preview is mandatory before anything is written — see exactly what will be created, updated, or skipped, and review any errors, before a single product changes.
* A change log records every create/update action so you can see what happened and when.
* Your own product photos always take priority — the plugin never overwrites a photo you added yourself with a Discogs cover image.
* Two-way sync that understands copies: your shop stock follows the number of copies on each Discogs listing. A sale on Discogs lowers the shop stock by one within minutes; a paid shop order lowers the Discogs quantity (or takes a single-copy listing offline, reversibly). A daily reconciliation repairs any drift.
* Optional: records you put up for sale on Discogs after your import are added to the shop automatically during the daily reconciliation, with your price rules, cover and track list. Records you delete from the shop stay out.
* Sold is sold: the plugin never puts a record back on sale by itself. Stock only goes up when the number of copies on Discogs goes up — because you added or relisted them.
* Practice mode, on by default: the sync watches and logs everything but changes nothing until you switch it off — so you can see exactly what it would do first.
* Per-record channel switch: mark any record "do not offer on Discogs" and the sync will never touch a listing for it.
* VAT tools for second-hand sellers: margin-scheme support (correct no-VAT display with the mandatory legal mention per country), a margin report for your VAT return, purchase-price tracking, a small-business exemption mode and a turnover monitor.
* List on Discogs: create Discogs listings straight from your shop products — always as a Draft first, through a review queue with Discogs' own price suggestions per condition, published only when you say so. Need to list hundreds? One click queues Draft creation for your whole listable stock, processed in the background within Discogs' speed limits.
* An Orders dashboard: your latest Discogs and shop orders side by side (read-only), 30/90-day totals per channel, and your ten longest-standing records so slow movers get noticed.
* Shipping weight: the plugin reads the `weight` column from the Discogs inventory CSV (always in grams) and sets it on the WooCommerce product, converted to whatever weight unit your store is configured for (Settings → Products → General). If a listing's weight is blank, a weight you set by hand in WooCommerce is left untouched. The `format_quantity` ("counts as") column is stored as product meta for future shipping-class rules.

**What you can do with it**

*Getting your inventory in*

* Upload a Discogs inventory-export CSV by hand (up to 10 MB), or let the plugin request and download the export straight from your Discogs account — no file juggling.
* Works with or without a Discogs personal access token. Without one the plugin still runs, at Discogs' lower anonymous rate limit; the settings screen tells you so.
* Every import is resumable and batched in the background, so an inventory of hundreds or thousands of records does not time out.

*Deciding what your prices are*

* Choose a percentage adjustment (for example -20% because you save the marketplace fee) or a fixed amount up or down.
* Set an optional floor price so nothing is ever listed below what you are willing to accept.
* Switch on psychological rounding to land prices on x.95 — rounding only ever lowers a price, never raises it.
* Override the price of any individual record: edit it in WooCommerce and it locks automatically — every later re-import keeps your hand-set price. Unlock it on the product page to hand control back to the price rule.

*Seeing what will happen before it happens*

* A dry-run preview is mandatory: totals for what will be created and updated, plus a sample of enriched rows exactly as they will appear.
* Malformed data is refused loudly, with the offending row named — for example a price written as "9,99" instead of "9.99" — instead of being silently imported wrong.
* Nothing is written to your shop until you press the confirm button.

*Watching the import*

* Live progress bar with a running count and a tail of the change log while the batches run.
* Every create, update, skip and error is written to a change log so you can see exactly what happened and when.
* A reset button clears a stuck import, and an import that stalls for over an hour is cleaned up automatically.

*What lands in your shop*

* A complete WooCommerce product per record: title as artist, title, format and year; cover image; tracklist table; media and sleeve condition; seller notes.
* Genres and styles from Discogs become product categories, so your shop is browsable from day one.
* Stock is set per record and items not marked "For Sale" arrive as drafts, ready for you to review.
* Every product page carries the "Data provided by Discogs" attribution required by the Discogs API terms.

*Staying in control*

* Your own product photos always win: a photo you added yourself is never replaced by a Discogs cover.
* Titles and descriptions you edited by hand survive every re-import — only price, stock, status and categories are refreshed.
* Products that were not created by RecordToko are never touched, even if their SKU happens to match.
* Re-importing the same export is safe: records are matched by SKU (which holds the Discogs listing ID), so you get updates, not duplicates.
* Uninstalling removes everything the plugin stored, including your access token, cached data and the change log table.

*Keeping both channels in sync*

* Sold on Discogs? The order poll (every 5 minutes by default) lowers the shop stock by one copy, so the record cannot be sold twice. When the last copy sells, the listing is done on Discogs and the plugin unlinks it — the record can be listed again the moment stock returns.
* Sold in your shop? For a single-copy listing the Discogs listing is set to Draft — off the marketplace, but reversible; a cancelled or refunded shop order brings it back. For a multi-copy listing the plugin tries to lower the Discogs quantity and checks the result; if Discogs does not accept that (its API does not officially support it), you get a clear reminder to lower it by hand — and the daily reconciliation notices when you have.
* Sold is sold: a record you sold or took off sale in the shop is never restocked by an import or a reconciliation. Only a higher number of copies on Discogs — added by you — raises the stock. Returns work the same way: put the copy back in stock yourself and the plugin follows.
* Sold it at home and deleted the listing on Discogs? The daily reconciliation notices the listing is gone, sets the shop stock to 0 and unlinks it — with a safety brake: if unusually many listings go missing at once (which smells like an API hiccup), nothing is changed and you are told.
* Optional: treat listings you set to Draft (or that expired) on Discogs as sold out in the shop too; off by default because a Draft can be temporary.
* A daily reconciliation compares your whole Discogs inventory with the shop and repairs any difference — it also catches sales that happened while the plugin was in practice mode.
* A daily restore point saves stock, price and status of every RecordToko record for 14 days; one click puts them back (it never touches Discogs).
* Double sale in the same window? Stock never goes negative; the first paid order wins, the conflict is logged prominently and you decide about the other order yourself. RecordToko never cancels a Discogs order on its own.
* Optionally push shop price changes to Discogs (off by default — the price rules stay in charge unless you say otherwise).
* Everything the sync does — or, in practice mode, would do — is written to the change log.

*Putting your records on Discogs*

* The "List on Discogs" tab shows every record in your shop that is not on Discogs yet: pick conditions, set your asking price and create the listings — always as Drafts first.
* Discogs' own price suggestions per condition sit right next to your asking price, so you know what the market pays before you publish.
* Records added by hand link to the Discogs catalogue with a built-in release search — no release number hunting.
* Publishing is a separate, deliberate step: review your Drafts (in the plugin or on Discogs) and put them up for sale per record or in bulk.
* Practice mode covers this too: while it is on, nothing is created on Discogs at all.

*Keeping an eye on the business*

* The Orders tab shows your newest Discogs and shop orders in one combined list — date, channel, buyer, items, total — without leaving WordPress. Managing them stays where it belongs: on Discogs and in WooCommerce.
* Simple 30- and 90-day totals per channel show where your records actually sell.
* The slow-movers list surfaces your ten longest-standing records, so you know what could use a price drop or a promotion.

*Getting the VAT right*

* Three modes: normal VAT, the EU/UK margin scheme for second-hand goods, or exempt (small-business schemes such as the Dutch KOR or the German Kleinunternehmerregelung).
* In margin mode, customers never see a VAT amount or rate — as the law requires — and every product page and order confirmation carries the mandatory mention for your country (editable).
* Record your purchase price per record; the margin report then computes the VAT due for your return, with both calculation methods: period totals with negative-margin carry-over (mandatory for records in the Netherlands) and per-item (the UK method, 16.67% of the margin).
* A turnover monitor warns you when you approach your small-business threshold — counting the full sales price, as the EU Court requires, not just the margin.
* A built-in five-country reference (NL, BE, DE, FR, UK) with rates, legal bases and the exact mandatory invoice mentions. General information, not tax advice.

*Good to know*

* This version is one-way: RecordToko reads from Discogs and writes to WooCommerce. It never creates, changes or ends listings on Discogs.
* The plugin keeps itself well within Discogs' rate limits and pauses automatically when asked to, so your account stays in good standing.
* Available in English; the interface is fully translatable.

**Discogs API usage and disclaimer**

This application uses Discogs' API but is not affiliated with, sponsored or endorsed by Discogs. 'Discogs' is a trademark of Zink Media, LLC.

As required by the Discogs API terms of service, every product page created or updated by this plugin displays a "Data provided by Discogs" notice linking back to the source release on Discogs. Enrichment data (cover image, tracklist, genres/styles) fetched from Discogs is cached for a maximum of 6 hours before being refreshed. The plugin only ever talks to api.discogs.com — no other third-party or external service is contacted, and the plugin collects and sends no telemetry of any kind.

== External services ==

This plugin connects to the Discogs API (api.discogs.com), a service operated by Zink Media, LLC ("Discogs"). It is required for the plugin's core functionality: importing and enriching your record inventory.

What is sent and when:

* During an import or preview, the plugin sends the release IDs from your inventory to the Discogs API to fetch catalogue data (titles, track lists, genres, cover images).
* If you configure a Discogs personal access token, that token is sent with each API request as authentication.
* If you use the "Fetch from Discogs" option, the plugin requests and downloads your own inventory export from your Discogs account.
* No other data is transmitted. The plugin sends nothing to any other external service and collects no telemetry.

Service information: [Discogs Terms of Service](https://support.discogs.com/hc/en-us/articles/360009334333-Terms-of-Service), [Discogs Privacy Policy](https://support.discogs.com/hc/en-us/articles/360009334513-Privacy-Policy), [Discogs API Terms of Use](https://support.discogs.com/hc/en-us/articles/360009334593-API-Terms-of-Use).

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/recordtoko`, or install the plugin through the WordPress plugins screen directly, then activate it through the "Plugins" screen.
2. Make sure WooCommerce is installed and active — RecordToko adds its screen under the WooCommerce menu.
3. Go to `discogs.com/settings/developers` while logged in to your Discogs account and click "Generate new token" to create a personal access token.
4. In wp-admin, go to WooCommerce → Discogs Sync → Settings, paste the token into the "Access token" field, set your price rule, and save.
5. Go to the Import tab, upload a CSV export (or fetch/download one from Discogs), review the mandatory dry-run preview, and confirm the import when it looks right.

== Frequently Asked Questions ==

= Where do I get a token? =

Go to discogs.com/settings/developers while logged in to your Discogs account and click "Generate new token". Paste the generated token into the Access token field under WooCommerce → Discogs Sync → Settings.

= Is this affiliated with Discogs? =

No. This application uses Discogs' API but is not affiliated with, sponsored or endorsed by Discogs. 'Discogs' is a trademark of Zink Media, LLC.

= Does it sell my data? =

No. The plugin only communicates with api.discogs.com to fetch your own inventory and release data. It sends no telemetry and does not share data with any other third party.

= Does the plugin write anything back to Discogs? =

Only when you ask it to, and never by surprise. The sync starts in practice mode: it logs what it would do without touching anything. Once you switch practice mode off, a paid shop order sets the matching Discogs listing to Draft (reversible), a cancelled shop order brings it back, and — only if you enable it — shop price changes are pushed to your listings. Records marked "do not offer on Discogs" are never touched, and RecordToko never cancels a Discogs order on its own. New listings are only ever created from the "List on Discogs" tab, by you, and always as Drafts first.

= What is practice mode? =

A safety net, on by default and separate per direction. "Practice mode — Discogs" means RecordToko never writes to Discogs; "practice mode — shop stock" means Discogs sales and the daily reconciliation do not change your stock. In both cases every action it would have taken is written to the change log with a "(practice mode)" marker. Start by switching off the shop-stock one: it only touches your own shop, and while it is on, records sold on Discogs stay for sale in your shop — wp-admin warns you about that.

= I sell several copies of the same record. Does that work? =

Yes. RecordToko reads the number of copies on each Discogs listing and keeps the shop stock in step with it: one Discogs sale = one copy less in the shop, one shop sale = one copy less on Discogs (lowered automatically where Discogs allows it, otherwise with a reminder). Returned records or extra copies: raise the stock yourself, or raise the quantity on Discogs, and the other side follows.

= Do new Discogs listings appear in my shop automatically? =

Only when you want them to: tick "Add new Discogs listings to the shop automatically" on the Sync tab. Every record you put up for sale on Discogs after your last import is then added to the shop exactly as an import would add it, at the next order check (every 5 minutes by default): each check looks at your newest Discogs listings and adds up to 10, so even a big batch is in within the hour. The daily reconciliation catches anything the quick check missed (up to 25 a day). Records you deleted from the shop are never brought back. Without the setting, new listings come in with the next import on the Import tab.

= Does RecordToko handle VAT for second-hand records? =

Yes. Pick your situation on the VAT tab: normal VAT, the second-hand margin scheme (no VAT shown to customers, the mandatory legal mention added automatically, and a margin report that computes the VAT due for your return) or exempt for small-business schemes. It covers the Dutch, Belgian, German, French and UK rules out of the box. It is a bookkeeping aid, not tax advice.

= What happens to existing products when I re-import? =

Products are matched by SKU, which holds the Discogs listing ID. Price, stock, status and categories are refreshed; the product name, descriptions and any photo you added yourself are left untouched, so your own edits survive every re-import.

= Which file does the CSV upload expect? =

The unmodified inventory export from Discogs (Marketplace - Export inventory). Do not open and re-save it in a spreadsheet first: that can change the price format, which the plugin will refuse loudly rather than import incorrectly.

= Will I run into Discogs rate limits? =

The plugin throttles itself well below the official limits and pauses automatically when Discogs asks it to. Large imports simply take a little longer; adding a personal access token doubles your speed.

= Will RecordToko support other marketplaces, like eBay? =

Maybe — that depends on you. eBay is technically feasible (each seller would use their own free eBay developer keys, just like the Discogs token — no middleman, no costs). Vinted sadly has no open API, so that one is out of our hands for now. If you want eBay support, say so in the support forum: the next channel gets built when enough sellers ask for it.

= Why is a dry run mandatory? =

Because importing hundreds of records can create or overwrite a lot of products at once, the plugin always shows you a full preview — what will be created, what will be updated, what will be skipped, and any errors — before anything is written to your store. You confirm explicitly before the real import runs.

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

= 0.6.2 - 2026-11-20 =
* New: with "Add new Discogs listings to the shop automatically" on, every order check (every 5 minutes by default) also looks at your newest For Sale listings on Discogs and adds the new ones to the shop: up to 10 per check, oldest first, each checked on Discogs right before it is added, exactly as before. A record you put up for sale is in the shop within minutes, a batch of a hundred within the hour. Before, new listings waited for the daily reconciliation and came in at most 25 a day.
* The quick check costs one Discogs request when nothing is new and writes to the activity log only when it adds something or fails. A record that fails three checks is left to the daily reconciliation, so it cannot flood the log. The quick check pauses while a manual import runs, after a reconciliation that hit its safety brake and in practice mode for the shop (the daily run still reports what would be added).
* The daily reconciliation keeps adding what the quick check cannot see (up to 25 a day), and the two never run at the same time, so a record is never created twice.
* The Sync tab shows when the last run that found new listings took place.

= 0.6.1 - 2026-10-30 =
* Fix: when the plugin changes a Discogs listing (taking it offline after a shop sale, lowering the number of copies, pushing a new price, putting it back on sale), it now sends back all of the listing's own fields exactly as Discogs holds them: notes, whether offers are allowed, location, weight and format quantity. Before, these were left out of the change, and Discogs may clear fields that are left out. Only matters with practice mode for Discogs switched off.
* Fix: a listing's own reference (external ID) is no longer replaced by the shop product ID; only a listing without one gets the product ID.
* Fix: listing notes go back to Discogs as you typed them. The Discogs API returns notes HTML-escaped (for example "->" as "-&gt;"); sending that text back could store the escaping twice, a little worse with every change.
* New: after every change to a listing the plugin reads it back. If Discogs changed any of your own fields anyway, the log gets a "sync-attention" line with the old values, so you can put them back by hand.
* Fix: records added by the automatic import of new Discogs listings no longer show escaped characters such as "-&gt;" in the notes of their product description.

= 0.6.0 - 2026-09-24 =
* Fix: records imported by 0.4 or earlier (always 1 copy in the shop) no longer stay at 1 when Discogs holds more copies. The first reconciliation counts only real evidence as shop sales: shop orders of that record that were never booked, and an empty shop stock that no order or Discogs sale explains. The shop then follows the Discogs quantity. A shop sale of a listing that was never read does that first read on the spot.
* Fix: sites that ran 0.5.0 or 0.5.1 are repaired once on update. Records untouched since then get their phantom "shop sales not yet reflected on Discogs" removed. Records that changed since keep every open sale and are listed in an admin notice for a count by hand. Every step is written to the log, and an interrupted repair continues on the next admin page.
* Fix: every way a record leaves the shop by hand is booked now: the first hand edit (also after a relist), Products → Bulk edit, records added to or removed from an existing order in wp-admin, and orders that were still unpaid when you updated. Before, a record sold at home could be put back in stock by the next reconciliation.
* Fix: a cancelled or refunded order only puts a Discogs listing back on sale when the copy is really back in the shop; a multi-copy listing that went offline because every copy sold stays offline, with a note to relist it by hand at the right quantity.
* Fix: a record relisted from the shop after it sold out on Discogs is no longer set to 0 and unlinked by its old, sold listing, and a late Discogs order for the old listing no longer lands on it.
* Fix: an import never raises the stock of an existing record any more (an export can be older than the last reconciliation, and would put copies sold on Discogs back); the daily reconciliation raises it when Discogs really holds more. An import no longer creates products for sold listings, and a record that was in the shop before and left it is only created again after Discogs confirms, live, that it is for sale — with any shop sales that were still open kept out.
* Fix: WooCommerce's "Duplicate" no longer copies a record's Discogs link (the record data stays). Records listed from the shop get stock management turned on, so the shop can follow Discogs.
* Fix: restoring a restore point never raises the stock of a record linked to Discogs (copies may have sold since); prices, statuses and unlinked products are restored as before. Raise a linked record by hand if copies came back.
* Fix: "Publish selected drafts" skips a record that sold since its draft was made, and records linked from the shop without stock management (before 0.6.0) get stock management once, so a sale on Discogs takes them out of stock.
* Fix: the VAT margin report no longer crashes in a month with a refund, and refunds (per line or for the whole order) now lower the margin sale; the turnover monitor and the Orders tab count refunds too.
* Security: the Discogs token is no longer sent back to the browser on the Settings page (leave the field empty to keep it), a value that is not a Discogs token is refused, and a new token makes the plugin look up the Discogs account again.
* New setting "Add new Discogs listings to the shop automatically" (off by default). Records put up for sale on Discogs after your last import are added during the daily reconciliation, at most 25 a day, each one checked on Discogs right before it is added. Records you delete from the shop and records you listed from the shop are skipped. Listings a manual import failed on are retried. Two failures in a row, a Discogs rate limit or a reconciliation that hit its safety brake stop it for the day. The Sync tab shows how the last run went. Practice mode only logs what would be added.

= 0.5.1 - 2026-09-24 =
* Reconciliation now finds linked records whose listing has disappeared from your Discogs inventory, checks each one, and sets stock to 0 + unlinks it when Discogs confirms the listing is gone. A safety brake leaves everything untouched when unusually many listings are missing at once.
* A listing that no longer exists on Discogs is logged as "listing gone" instead of an error when a shop sale tries to reach it; the link is archived so the record can be listed again.
* New setting "Treat Draft/Expired listings as sold out" (off by default).
* New admin warning when the reconciliation hit the safety brake.

= 0.5.0 - 2026-09-24 =
* Copies: the sync reads the quantity of every Discogs listing; a Discogs sale lowers the shop stock by one instead of to zero; a shop sale lowers the Discogs quantity where Discogs accepts it and otherwise asks you to (single-copy listings are still set to Draft).
* Sold is sold: imports and the daily reconciliation never raise the stock of a record you sold or took off sale in the shop; stock only rises when the number of copies on Discogs rises. Existing shop stock is taken as the truth on the first run after this update.
* Listings that sold out on Discogs are unlinked from the product, so a returned or restocked record can be listed again.
* Practice mode split per direction (Discogs writes / shop stock), with an admin-wide warning while Discogs sales are not applied and a list of shop sales not yet reflected on Discogs.
* Daily restore points (stock, price, status; 14 days) with one-click restore and CSV download.
* Imports understand both Discogs inventory export formats, including the newer one with condition codes.
* Fix: products listed from the shop without an RTK SKU are now found by the sync.

= 0.4.1 - 2026-08-26 =
* The "Listen" tab (YouTube previews from the Discogs release) can now be switched off under Settings; it stays on by default.
* Neutral wording in two code comments.

= 0.4.0 - 2026-08-26 =
* Bulk listing: queue Draft creation for every listable record in one click — processed in the background, one record at a time, within Discogs' rate limits; records without a linked release are skipped and logged.
* New Orders tab: your latest Discogs and shop orders combined in one read-only overview, with 30/90-day order counts and revenue per channel.
* Slow movers: the ten records that have been in stock the longest, with their age.
* New FAQ: which marketplace next? Voting happens in the support forum (eBay is the frontrunner; Vinted has no open API).

= 0.3.0 - 2026-08-26 =
* New "List on Discogs" tab: create Discogs listings from shop products — always as Draft first, with a review queue, per-condition price suggestions from Discogs, a built-in release search for hand-added records, and separate deliberate publishing (per record or in bulk).
* Price lock: a price you edit by hand is kept through every re-import; unlock it on the product page to hand control back to the price rule.
* Product editor: media/sleeve condition fields and a Discogs release link on every product.
* Imports now store the release id and conditions, so listing your stock needs no re-import.

= 0.2.0 - 2026-08-26 =
* Two-way sync: Discogs orders set shop stock to 0 within minutes (configurable poll); paid shop orders set the Discogs listing to Draft (reversible), with automatic relisting on cancellation/refund and an optional delete mode.
* Daily reconciliation between your full Discogs inventory and shop stock, repairing any drift.
* Practice mode (default ON): the sync logs everything it would do without writing anything, until you switch it off.
* Conflict handling: stock never goes negative; double sales are logged prominently with clear advice — RecordToko never cancels a Discogs order itself.
* Per-record "do not offer on Discogs" switch in the product editor.
* Optional price push from shop to Discogs (off by default).
* VAT tools: margin-scheme mode with the mandatory per-country mention (product page + order confirmation), purchase-price field, margin report (period totals with carry-over, and per-item), exempt mode for small-business schemes, turnover monitor and a five-country reference guide.
* Listen tab with YouTube previews from the Discogs release, shipping-weight import (grams, converted to your store unit) and three new price-rule modes.

= 0.1.1 - 2026-08-25 =
* Strict price validation: comma-decimal prices in a hand-edited CSV are now rejected with a clear error instead of being silently misread.
* Full uninstall cleanup: options (including your Discogs token), cached data and the log table are removed when the plugin is deleted.
* Progress bar shows correct totals immediately after confirming an import.
* Products not created by RecordToko are never overwritten on a SKU collision - they are skipped and logged.
* Clear admin notice when WooCommerce is missing; requires WordPress 6.5+ for the plugin-dependency system.
* Many smaller hardening and polish fixes from a full end-to-end test round.


= 0.1.0 - 2026-08-23 =
* Initial release: CSV and API import, Discogs enrichment, price rules, mandatory dry-run preview, change log.
* Import product weight (grams, converted to the store's configured weight unit) and the "counts as" format quantity from the inventory CSV; an existing hand-set weight is preserved when a listing has no weight value.
