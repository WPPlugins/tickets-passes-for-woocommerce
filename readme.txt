=== Tickets & Passes for WooCommerce ===
Contributors: macvej
Tags: woocommerce, tickets, season pass, timeslot, booking
Requires at least: 6.8
Tested up to: 7.0
Requires PHP: 8.1
Stable tag: 1.0.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell tickets, timeslot bookings and passes with WooCommerce, and check visitors in at the door with a built-in QR scanner.

== Description ==

**Tickets, Timeslot Tickets & Passes for WooCommerce turns any WooCommerce store into a full ticketing and membership system** for venues, attractions, events and clubs - no separate booking platform, no third-party ticketing subscription, no per-ticket fees.

Sell three kinds of admission product straight from your existing WooCommerce catalogue - **Tickets**, **Timeslot Tickets** and **Passes** - and every purchase automatically issues a scannable QR code. What makes it different from most WooCommerce ticketing add-ons is that the whole door operation ships in the box: a phone-friendly **check-in scanner** at a dedicated URL, a restricted **Scanner** role for door staff who shouldn't have full admin access, automatic release of unpaid timeslot reservations so seats are never held indefinitely, and an **analytics dashboard** of check-in activity - all built on top of the WooCommerce you already run, with no external service to configure or pay for.

= Key Features =

**Three admission product types**

* **Ticket** - a simple, non-timed admission product with a validity window and a configurable number of uses.
* **Timeslot Ticket** - admission tied to a specific date and time. Timeslots can be generated on a recurring schedule automatically, and unpaid reservations are released again on their own so seats are never held indefinitely by an abandoned checkout.
* **Pass** - a membership valid across a whole period rather than a single visit. Supports optional guest passes so a passholder can share admission with someone else, and an optional cardholder photo that door staff can check against the person presenting the pass.

**Built-in QR check-in scanner**

* A full-screen, phone-friendly scanner at its own `/check-in/` URL - no wp-admin, no theme chrome, no admin bar to distract door staff.
* Colour-coded scan results: valid, already used, expired, on cooldown or not found, with the colours themselves fully customizable.
* Works in any modern mobile browser. It uses the device's native barcode detector where available and falls back to in-page decoding elsewhere, so door staff never install an app.
* Pass scans show the cardholder's photo, so staff can confirm the person at the door matches the pass.
* A dedicated **Scanner** user role gives door staff check-in access only, without granting them any other access to your site or store.
* A check-in API sits behind the scanner, so a third-party scanner app can validate tickets too, if you prefer not to use the built-in one.

**Tools for shop managers**

* Dedicated dashboards for tickets, timeslot tickets and passes, each with search, manual check-in, resend, reset and cancel actions.
* An analytics dashboard showing check-in activity over time.
* An **Event Calendar** block for any page, showing visitors which dates have tickets or timeslots available before they even reach the product page.
* Full colour and copy customization per product type - accent, text, border, background and hint colours, plus the hint text shown to customers - so each ticket type can match your brand.
* Everything is gated on the `manage_woocommerce` capability, so Shop Managers can run the door without being handed full Administrator accounts.

**Tools for customers**

* **Tickets** and **Passes** tabs are added to the standard WooCommerce My Account page.
* Customers can view their QR codes, download a printable PDF, upload a pass photo where you have enabled it, and hand out any guest passes included with their pass.

**Automated emails**

Order confirmation emails are automatically extended with ticket, timeslot ticket and pass details, and four further email templates cover resending a ticket, resending a pass, and inviting a guest pass recipient by email (whether or not they already have an account) - every subject line and message body is editable from wp-admin, with merge tags for live order and ticket details.

**Runs on autopilot**

Two background jobs keep everything current without any manual maintenance: an hourly job generates the next batch of recurring timeslots, and a per-minute job releases timeslot reservations that were never paid for, so availability always reflects real demand.

= Requirements =

WooCommerce must be installed and active. WordPress will enforce this for you.

== Installation ==

This is a step-by-step guide to get tickets, timeslots or passes selling on your store.

1. **Install and activate WooCommerce**, if it isn't already. Tickets & Passes for WooCommerce adds product types to WooCommerce and will refuse to activate without it.
2. **Install this plugin.** Either upload the plugin's zip file under **Plugins > Add New > Upload Plugin**, or upload the extracted folder to `/wp-content/plugins/` over FTP/SFTP.
3. **Activate the plugin** from the **Plugins** screen. Activation creates the database tables the plugin needs and flushes your site's rewrite rules, so the new My Account tabs and the `/check-in/` scanner URL work immediately - no manual "Save Permalinks" step required.
4. **Open Ticket & Passes > Settings** in the wp-admin menu and work through the tabs described in *Configuration* below, starting with **General** and then **Ticket**, **Timeslot Ticket** and/or **Pass**, depending on which product types you plan to sell.
5. **Create a product** the normal WooCommerce way (**Products > Add New**), and choose **Ticket**, **Timeslot Ticket** or **Pass** from the **Product data** type dropdown. Fill in the type-specific fields that appear (validity, capacity, recurring schedule, etc.) and publish.
6. **Give door staff access.** Assign the built-in **Scanner** role to a user for check-in-only access, or use an existing role that already has the `manage_woocommerce` capability (Administrator, Shop Manager). Send that person to `/check-in/` on their phone.
7. **Place a test order** for one of your new products and scan its QR code at `/check-in/` to confirm the whole flow - purchase, email, My Account view and door scan - works end to end before going live.

== Configuration ==

Settings live under **Ticket & Passes > Settings** in wp-admin, split across six tabs. Each tab only needs to be configured for the product types you actually plan to sell.

= General =

* **Display Date Format** - controls how dates and times are shown across the plugin's dashboards and customer-facing pages.
* **Enable Analytics Dashboard** - adds a dashboard showing check-in and sales statistics for tickets, timeslot tickets and passes.

= Ticket =

* **Enable Ticket Product** - turns the simple, non-timed Ticket product type on, so it appears in the WooCommerce product type dropdown.
* **Accent Color** - the card border and button colour used for regular tickets on the customer's My Account > Tickets page.

= Timeslot Ticket =

* **Enable Timeslot Ticket Product** - turns the date-and-time-based Timeslot Ticket product type on.
* **Date Picker Hint Text** - the text shown above the date picker on the product page, guiding customers to pick a date and then a time.
* Seven colour settings (accent, text, border, background, hint, day name and month/year title) - control the look of the date and timeslot picker to match your site's design.

= Pass =

* **Enable Pass Product** - turns the long-validity Pass product type on.
* **Persons Section Hint Text** - the text shown above the person fields on the pass product page, explaining what a customer should fill in for each person the pass covers.
* Five colour settings (accent, text, border, background and hint) - style the per-person cards on the pass product page.
* **Profile Photo Upload Path** - where pass profile photos are stored on disk, relative to `wp-content/uploads`. For security, keep this folder outside any publicly executable location and without execution permissions.

= Scanner / API =

* **Enable API** - turns the check-in REST endpoints on or off. These are what any scanner app, including the built-in one, uses to validate a ticket. Turn this off only if you don't use any scanner at all; the endpoints won't be registered.
* **Enable built-in scanner** - turns the `/check-in/` phone scanner page on or off. Leave this off if you check people in with a third-party scanner app instead - the API above still works either way. The scanner URL is shown on this screen once enabled.
* **Successful Check-in / Not Valid or Already Used / Invalid Request colours** - the three colours the scanner shows for a successful scan, a scan outside its valid window (or already used, expired or on cooldown), and a request that doesn't match any known ticket, timeslot ticket or pass.

= Email =

Five templates, each with an editable subject (where applicable) and message body using WordPress's normal rich text editor, with merge tags available for order and ticket details:

* **WooCommerce Order Confirmation** - text appended to the normal WooCommerce order confirmation email whenever the order contains a ticket, timeslot ticket or pass.
* **Resend Ticket** and **Resend Pass** - sent when a customer or admin manually resends a QR code from the order screen or the customer's account dashboard.
* **Guest Pass Invite - New User** and **Guest Pass Invite - Existing User** - sent to a guest pass recipient, with separate wording depending on whether they already have an account on your site.

= Adding the Event Calendar =

To show visitors which dates have availability before they reach a product page, add the **Event Calendar** block to any page or post through the block editor and search for "Event Calendar". It displays the days that have a Ticket or Timeslot Ticket product available, and how many months ahead to show is configurable per block instance.

== Frequently Asked Questions ==

= Does this require WooCommerce? =

Yes. The plugin adds WooCommerce product types and will not activate without it.

= Who can check people in? =

Users with the **Scanner** role, and users with the `manage_woocommerce` capability (which includes Administrators and WooCommerce Shop Managers). The scanner page rejects everyone else.

= Do door staff need to install an app? =

No. The scanner is a web page that uses the phone's camera. It needs a browser and an HTTPS connection, which the camera API requires.

= Does the scanner work without an internet connection? =

No. Each scan is verified against the site in real time, so the device needs a connection at the door. Check-in decisions are made on the server, never on the phone.

= Can a ticket be checked in more than once? =

That depends on the product. Each ticket and pass has a maximum number of uses, and passes can have a cooldown so the same code cannot be reused immediately.

= What happens to my data if I delete the plugin? =

Deleting the plugin removes its settings, its scheduled tasks and the Scanner role. Your tickets, passes and check-in records are **kept**, so deleting the plugin to troubleshoot a conflict cannot destroy a season's admission history.

If you genuinely want everything gone, add this to `wp-config.php` before deleting the plugin:

`define( 'TPFW_REMOVE_ALL_DATA', true );`

That drops the plugin's database tables and deletes the generated QR codes, guest passes, PDFs and pass photos. It cannot be undone, so take a backup first.

= Does deactivating the plugin remove anything? =

No. Deactivating only stops the plugin running and clears its scheduled tasks. All settings and records are left untouched, and reactivating picks up where you left off.

= Is the QR code enough to get someone in? =

The QR code identifies the ticket. For passes with a photo, staff also see the cardholder's photo at check-in so they can confirm the person presenting the pass.

== Screenshots ==

1. The check-in scanner on a phone, showing a successful pass check-in with the cardholder photo.
2. The scanner menu with recent check-in history.
3. The ticket dashboard, with search and per-ticket actions.
4. The Pass product settings in the WooCommerce product editor.
5. The analytics screen showing check-in activity.
6. The Tickets tab in WooCommerce My Account.

== Source Code and Third-Party Libraries ==

This plugin ships no compiled or obfuscated code. Every PHP, JavaScript and CSS file
written for this plugin is included in readable, editable form, and no build step
(npm, webpack, Composer, etc.) is required to run or modify it. The block in
inc/blocks/event-calendar/ is plain JavaScript using the global `wp.*` APIs, not a
bundled build artifact.

The following third-party libraries are bundled unmodified. Each is the upstream
distribution file, at the version listed:

* dompdf 3.1.6 - PDF rendering - https://github.com/dompdf/dompdf - LGPL-2.1
  (bundled in inc/functions/lib/dompdf/, installed with Composer, together with its
  dependencies dompdf/php-font-lib 1.0.2, dompdf/php-svg-lib 1.0.2, masterminds/html5
  2.10.1, sabberworm/php-css-parser 9.4.0 and thecodingmachine/safe 3.4.0)
* endroid/qr-code 5.1.0 - QR code generation - https://github.com/endroid/qr-code - MIT
  (bundled in inc/functions/lib/qrcodegen/, installed with Composer, together with its
  dependencies bacon/bacon-qr-code 3.0.1 and dasprid/enum 1.0.6)
* jsQR 1.4.0 - QR decoding in the check-in scanner - https://github.com/cozmo/jsQR - Apache-2.0
  (inc/scanner/js/jsqr.js)
* ApexCharts 6.9.0 - charts on the analytics screen - https://github.com/apexcharts/apexcharts.js - MIT
  (inc/analytics-dashboard/lib/apexcharts.min.js)
* Air Datepicker 3.6.0 - date picker for timeslots - https://github.com/t1m0n/air-datepicker - MIT
  (lib/air-datepicker/)

The two Composer-installed libraries can be regenerated from their composer.json with
`composer install`; the three JavaScript libraries are the unmodified `dist` files
published by their projects on npm, and their readable sources live in the linked
repositories.

== Changelog ==

= 1.0.4 =
* The ticket and pass PDF stylesheets are handed to the PDF renderer through its own stylesheet API, so the plugin no longer writes a <style> block into any markup it produces.

= 1.0.3 =
* Settings are now sanitized per field rather than by a single catch-all callback: textareas keep their line breaks, colour fields are validated as HEX, and the email templates keep the markup they are meant to carry.
* Fixed the Scanner / API settings screen registering the wrong option groups, which left it printing a nonce for a group that was never registered.
* Every value the ticket, timeslot ticket and pass dashboards output is now escaped as it is echoed.
* The ticket and pass PDF styles moved out of inline <style> blocks into their own stylesheets.
* The JavaScript variables this plugin puts on the page now carry the tpfw prefix, and every option name is written out in full so it can be found by a search.
* Corrected the misspelled "generel" in the shared settings option name and everything built from it.

= 1.0.2 =
* Every name this plugin registers or stores now carries the four character `tpfw` prefix: PHP classes, functions and constants, options, database tables, product and order line meta keys, the three product types, the Scanner role and the My Account endpoints.
* Scripts are now loaded in the footer.
* Fixed the timeslot date picker not appearing on the product page with block themes.
* Updated bundled ApexCharts to 6.9.0 and Air Datepicker to 3.6.0.
* Documented bundled third-party libraries and their sources in the readme.

= 1.0.1 =
* All backend pages added by this plugin is now prefixed with tpfw, to make sure no naming collision will happen with other plugins.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.0.0 =
Initial release.
