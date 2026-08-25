=== Tickets & Passes for WooCommerce ===
Contributors: macvej
Tags: event tickets, qr code, booking, season pass, ticketing
Requires at least: 6.8
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.0.7
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell event tickets, timeslot bookings and season passes in WooCommerce. Every order gets a QR code your staff scan at the door.

== Description ==

Tickets & Passes for WooCommerce adds three product types to your shop: Ticket, Timeslot Ticket and Pass. Customers buy them the same way they buy anything else in your store, and every purchase issues a QR code.

The door side is in the box. You get a phone scanner page at `/check-in/`, a Scanner user role for staff who should not see the rest of wp-admin, and admin dashboards where you can search a ticket, check someone in by hand, resend a QR code, reset it or cancel it. There is no external ticketing service to sign up for and no fee per ticket sold.

Built for venues, attractions, museums, escape rooms, festivals, clubs and anyone else who sells admission and then has to let people in.

= The three product types =

**Ticket** is plain admission with a validity window and a set number of uses. Day tickets, entry tickets, gift admission.

**Timeslot Ticket** is admission for a specific date and time. Slots can be generated on a repeating schedule, so you are not building next month by hand, and unpaid reservations are released again on their own. An abandoned checkout will not sit on a seat.

**Pass** is valid across a period instead of a single visit: season passes, memberships, annual cards. A pass can include guest passes that the holder gives away, and it can carry a cardholder photo that staff see when they scan it.

= Checking people in =

The scanner is a full screen page on its own URL. No admin bar, no theme menu, nothing for door staff to get lost in.

* Scan results are colour coded: valid, already used, expired, on cooldown, or not found. You pick the colours.
* It runs in any modern mobile browser. Where the phone has a native barcode detector it uses that, otherwise it decodes in the page. Staff install nothing.
* Pass scans show the cardholder photo, so staff can see whether the person at the door is the person on the pass.
* The Scanner role gives someone check-in access and nothing else.
* The scanner talks to a REST check-in API. If you would rather use a third party scanner app, it can call the same API.

Every check-in decision is made on your server, never on the phone.

= For whoever runs the shop =

Tickets, timeslot tickets and passes each get their own dashboard with search, manual check-in, resend, reset and cancel. An analytics screen charts check-in activity by day and by hour. Colours and hint text are set per product type, so a ticket looks like it belongs to your site rather than to a plugin. Everything is gated on the `manage_woocommerce` capability, which means a Shop Manager can run the whole thing without an Administrator account.

= For your customers =

Tickets and Passes tabs are added to the normal WooCommerce My Account page. From there a customer can view a QR code, download a printable PDF, upload a pass photo if you have asked for one, and hand out any guest passes their pass came with.

= Emails =

The WooCommerce order emails are extended with the ticket, timeslot ticket or pass details. Four more templates cover resending a ticket, resending a pass, and inviting a guest pass recipient, with separate wording depending on whether that person already has an account. Every subject and message body is edited in wp-admin and supports merge tags for order and ticket details.

= Nothing to maintain =

An hourly job generates the next batch of recurring timeslots. A per minute job releases timeslot reservations that were never paid for. Both run in the background.

= Requirements =

* WooCommerce, installed and active. WordPress will not let the plugin activate without it.
* PHP 8.1 or newer.
* HTTPS on the site, because phone browsers only give camera access to secure pages.

== Installation ==

**1. Install the plugin**

In wp-admin, go to **Plugins > Add New > Upload Plugin**, choose the zip file and click **Install Now**. Or unzip it and upload the folder to `/wp-content/plugins/` over FTP.

**2. Activate it**

Activate from the **Plugins** screen. WooCommerce has to be active first. Activation creates the plugin's database tables and refreshes your permalinks, so the new My Account tabs and the scanner URL work straight away.

**3. Turn on the product types you need**

Go to **Ticket & Passes > Settings**. Each product type has its own tab: **Ticket**, **Timeslot Ticket** and **Pass**. Tick **Enable** on the tabs you want. Anything you leave off stays out of your way.

**4. Turn on the scanner**

On the **Scanner / API** tab, enable the API and the built-in scanner. The tab then shows you the scanner URL, which is `/check-in/` on your own domain.

**5. Where to find the new product types**

Go to **Products > Add New** and pick **Ticket**, **Timeslot Ticket** or **Pass** from the **Product data** dropdown, the same dropdown that holds Simple and Variable. The fields for that type appear below it: validity, uses, capacity, recurring schedule and so on.

**6. Where to find the scanner and the Scanner role**

The scanner lives at `/check-in/`, and there is a **Scanner** link in the **Ticket & Passes** menu that opens it. Open it on a phone and log in.

To give a door person access without giving them the rest of your site, edit their user under **Users** and set their role to **Scanner**. Administrators and Shop Managers can already use the scanner.

== Configuration ==

Settings live under **Ticket & Passes > Settings**, in six tabs. Only the tabs for the product types you actually sell need configuring.

= General =

* **Display Date Format** sets how dates and times are printed across the dashboards and the customer facing pages.
* **Enable Analytics Dashboard** adds the check-in and sales statistics screen.

= Ticket =

* **Enable Ticket Product** adds Ticket to the WooCommerce product type dropdown.
* **Accent Color** is the card border and button colour used for tickets on My Account > Tickets.

= Timeslot Ticket =

* **Enable Timeslot Ticket Product** adds Timeslot Ticket to the product type dropdown.
* **Date Picker Hint Text** is the line above the date picker telling customers to pick a date and then a time.
* Seven colour settings (accent, text, border, background, hint, day name and month/year title) style the date and timeslot picker.

= Pass =

* **Enable Pass Product** adds Pass to the product type dropdown.
* **Persons Section Hint Text** is the line above the person fields, explaining what to fill in for each person the pass covers.
* Five colour settings (accent, text, border, background and hint) style the per person cards.
* **Profile Photo Upload Path** is where pass photos are stored, relative to `wp-content/uploads`. Keep that folder out of any publicly executable location and without execute permissions.

= Scanner / API =

* **Enable API** registers the check-in REST endpoints. Every scanner, built in or third party, goes through them. Switch this off only if you do not check anyone in at all.
* **Enable built-in scanner** switches the `/check-in/` page on. Leave it off if you use a third party scanner app instead, the API keeps working either way. The scanner URL is shown here once it is on.
* Three scanner colours: one for a successful check-in, one for a code that is outside its valid window or already used, expired or on cooldown, and one for a request that matches no ticket, timeslot ticket or pass at all.

= Email =

Five templates, each with an editable subject where one applies and a message body in the normal WordPress editor. Merge tags are available for order and ticket details.

* **WooCommerce Order Confirmation** and **WooCommerce Completed Order** add your own text to the WooCommerce order emails when the order contains a ticket, timeslot ticket or pass.
* **Resend Ticket** and **Resend Pass** go out when you or the customer resends a QR code from the order screen or the account page.
* **Guest Pass Invite - New User** and **Guest Pass Invite - Existing User** go to a guest pass recipient, worded for whether they already have an account.

== Frequently Asked Questions ==

= Does it need WooCommerce? =

Yes. The plugin adds WooCommerce product types and will not activate without WooCommerce active.

= Can I sell tickets and passes in the same shop? =

Yes. All three product types can be on at once, and they can sit in the same cart and the same order as your normal products.

= Who is allowed to check people in? =

Users with the Scanner role, and users with the `manage_woocommerce` capability, which covers Administrators and Shop Managers. The scanner page turns everyone else away.

= Do door staff have to install an app? =

No. The scanner is a web page that uses the phone camera. It needs a browser and HTTPS, which is what the camera API requires.

= Does the scanner work offline? =

No. Every scan is checked against your site as it happens, so the phone needs a connection at the door. That is also why nobody gets a cancelled ticket through by putting the phone in airplane mode.

= Can the same ticket be used twice? =

That is up to the product. Each ticket and pass has a maximum number of uses, and passes can have a cooldown so the same code cannot be scanned again immediately.

= Can I check people in without a phone? =

Yes. Each dashboard in wp-admin has a manual check-in action, so you can find the ticket and let someone in from a computer.

= What happens to my data if I delete the plugin? =

Settings, scheduled tasks and the Scanner role are removed. Your tickets, passes and check-in records are kept, so removing the plugin to test a conflict cannot wipe a season of admission history.

If you do want all of it gone, add this to `wp-config.php` before you delete the plugin:

`define( 'TPFW_REMOVE_ALL_DATA', true );`

That drops the plugin's database tables and deletes the generated QR codes, guest passes, PDFs and pass photos. It cannot be undone. Take a backup first.

= Does deactivating remove anything? =

No. Deactivating stops the plugin and clears its scheduled tasks. Settings and records are left alone, and reactivating picks up where you left off.

= Is the QR code on its own enough to let someone in? =

The QR code identifies the ticket. On passes that carry a photo, staff also see the cardholder photo at check-in and can compare it with the person in front of them.

== Screenshots ==

1. A Ticket product page on the frontend, as the customer sees it before adding it to the cart.
2. A Timeslot Ticket product page, where the customer picks a date and then an available time.
3. A Pass product page, showing the pass details and the cardholder fields collected at purchase.
4. The Tickets tab in My Account, where customers view and download their tickets.
5. The ticket dashboard in wp-admin, with search, manual check-in, resend, reset and cancel.
6. The analytics screen, charting check-in activity by day and by hour.
7. The settings screen.

== Source Code and Third-Party Libraries ==

This plugin ships no compiled or obfuscated code. Every PHP, JavaScript and CSS file
written for this plugin is included in readable, editable form, and no build step
(npm, webpack, Composer, etc.) is required to run or modify it.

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

= 1.0.7 =
* Reworked check-in. Ticket, timeslot ticket, pass and guest pass all ran their own copy of the same check-in, which is how they came to disagree with each other and with the documented API. They now share one implementation: a refused check-in answers 202 for every type, as the API reference on the Scanner / API settings screen has always said it does.
* Fixed the scanner drawing a green tick on a refused scan. A ticket that was already used, on cooldown, outside its dates or being scanned at another door answers 202, and the check-in page read anything in the 200s as a success - door staff were shown a tick and let the person through.
* Scanning a guest pass now applies the guest pass cooldown rather than the parent pass's.
* Faster check-ins and a faster history list. A scan counts a code's previous uses in the database instead of fetching every one of them, the history drawer fetches its holder names in one query rather than one per row, and the stats tables gained the index that list sorts on.
* Faster Analytics screen. The three charts and the CSV export each read the check-ins with their own near-identical query, one of which re-read the same table as a subquery just to apply the product filter. They now share one query, and the export looks up every buyer and product in one go instead of once per row.
* Faster ticket, timeslot ticket and pass dashboards. Each row on a page looked its product up on its own, and the pass dashboard looked its buyer up on its own as well; a page of rows now costs a couple of queries rather than a couple per row.
* Faster timeslot ticket product page. Every timeslot on the page ran two full table reads and two settings lookups to work out how many places were left. The page now counts all timeslots at once, which shows most on products with a long list of timeslots.
* Fixed a QR code changing appearance when a ticket, timeslot ticket or pass was reset. The four places that redrew a code each read its colour settings separately, and an unset colour came back random rather than the shipped default.
* Reviewed the whole plugin against the wordpress.org plugin guidelines: the profile photo upload now reads image dimensions through WordPress's own wp_getimagesize() instead of a silenced PHP call, a misspelled internal hook callback name was corrected, and the last undocumented functions in the PHP and JavaScript received their doc comments.
* Redesigned the product details list and the start date picker on the front end. Both now use one card design shared by tickets, timeslot tickets and passes, so a shop selling more than one product type shows one consistent block. The picker also states the validity window the chosen start date produces.
* Rebuilt the person fields on a pass product page as a roster: one row per person, the party size stepper in the block header, initials once a person is named, an email toggle per row, and a "named so far" counter.
* Tickets and passes can now let the customer choose when their validity starts, within a range you set on the product, or start from a fixed date you pick instead. The chosen date is checked against the range again when the item is added to the cart, so a date outside it cannot be posted through.
* "Valid from" and "Valid to" are now the wording everywhere - on the product page, in the cart, at checkout, in the emails, on the PDF and in My Account - and the date the customer picked is shown alongside the validity window it produces.
* Renamed "Max Users" to "Max Uses" on all three product types. It has always been the number of times a code may be scanned, not a number of people.
* Added date picker customization to the Ticket settings screen: hint text and colors for accent, text, border, background, hint, day names and the month/year title, matching what Timeslot Ticket already had.
* Rebuilt the timeslot picker on a timeslot ticket product page on the front end. Timeslots are grouped under the day they run on, each one states its time, how long it lasts and how many places are left, and a sold out timeslot says so instead of being silently unclickable.
* Rebuilt the Timeslots card on the timeslot ticket product settings tab as a schedule rather than a list of forms. Timeslots are grouped under the date they share, each row shows when it runs, a capacity meter with the places sold and whether it is upcoming, full or past, and a Past / Upcoming / All filter with a running total of places sold sits above and below the list.
* Recurring timeslots now read as the rule they are - "Every Monday, 10:00-11:00, weeks 30-52, 12 places each" - with the six fields that encode it folded away behind the row, and the timeslots the rule has generated listed underneath when it is opened.
* Added a reset button to every color row on the Ticket, Timeslot Ticket, Pass and Scanner / API settings screens, and to the QR code colors on the ticket, timeslot ticket and pass product settings tabs, which puts the shipped default color back.
* Reordered the cards on the pass product settings tab so the two short cards sit side by side, and the duration fields there now show their explanation under the field instead of in a help tip.
* Tidied up the product settings tabs in wp-admin: labels above their fields, one left edge for labels, fields and descriptions, and more room above each label. The timeslot ticket product tabs now use the same cards as the ticket and pass tabs, and their duration fields explain themselves under the field instead of in a help tip.
* Order lines on the thank-you page and in My Account now name their dates. The purchase stored them under its own internal keys, so a ticket listed a bare date with no label at all. The customer-picked start date is also printed in the shop's own date format now, so it no longer sits beside "Valid to" in a different format.
* Renamed the sales window label from "Available to buy" to "Purchasable between".
* Fixed recurring timeslots landing on the wrong dates. A rule was turned into dates from its week numbers without deciding which year those weeks belonged to, so a rule set up late in the year generated its timeslots twelve months out and the day it ran on was missing from the front-end picker. Changing a rule's weeks now also retires the timeslots it generated under the old ones.
* Fixed the "Create recurring timeslots" button appearing to do nothing. It looked the product up by a value of the wrong type, matched no rule and returned silently.
* Fixed the end of a sales window being accepted before its start on all three product types.
* Fixed the columns of a newly added timeslot row not lining up with the rows already there.
* Fixed the Ticket settings screen not saving. A missing semicolon meant the whole script threw before the save button was wired up.

= 1.0.6 =
* Added a per-product note for tickets, timeslot tickets and passes. The note is set on the product's settings tab and follows the purchase through to the order emails, the resend emails, the PDF, the order details on the frontend and the My Account tickets and passes tabs.
* Added an editor for the WooCommerce completed order email, so the text that goes out beside the QR codes can be written from the email settings screen like the order confirmation text. It supports the same tags: {{site_name}}, {{site_login}}, {{site_url}}, {{myaccount_url}}, {{customer_name}} and {{product_note}}.
* All email types now ship with default text and placeholders. Resend and gifted pass emails previously sent nothing at all until the templates were filled in by hand.
* The email settings screen now shows the default template when a field has not been customised, instead of an empty box.
* Reworded the default order confirmation text so it no longer says the QR codes are below it. The codes are not issued until the order is completed, so that email has nothing to show yet.
* Added cancel and refresh buttons to the QR check-in scanner.
* Added navigation icons to the My Account tickets and passes tabs.
* Renamed "Customer Note" to "Product Note" on the ticket, timeslot ticket and pass settings tabs, and moved the help tip in front of the field so the note card lines up with every other card.
* Fixed the order confirmation text never being sent: the whole block was skipped whenever the order had no QR codes yet, which is every order that has not been completed.
* Fixed "Valid From" and "Valid To" sharing a line in the mini cart.
* Fixed the ticket, timeslot ticket and pass dashboards printing an empty "0 items" line above the page title, by no longer registering pagination before the item count is known.
* Fixed the first dashboard column ("User ID") losing its centring. WordPress renders that column as a table header cell, which the centring rule did not cover.
* Fixed the date picker being cut off inside the product settings boxes in wp-admin, and made it scroll itself into view when opened.
* Rewrote readme.txt. The description now explains the three product types, the scanner and the Scanner role in plain language, the installation guide is cut down to installing the plugin, enabling the product types and the scanner, and finding both afterwards, and the email settings section now mentions the completed order template added in this release.
* Split "Enable API" and "Enable built-in scanner" into two independent switches. The check-in page at /check-in/ no longer needs the API turned on, and turning the API on is now only about letting an outside app authenticate against the endpoints. The scan result colors show while either one is on.
* Added an API endpoint reference to the Scanner / API settings screen, alongside a note on when a standalone native scanner app is a better fit than the built-in check-in page.

= 1.0.5 =
* Removed the Event Calendar block. It did not work reliably, and it will return once it can be rebuilt properly.
* Updated the readme.txt screenshot list to match the screenshots currently available.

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
* All backend pages added by this plugin are now prefixed with tpfw, so they cannot collide with pages added by other plugins.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.0.0 =
Initial release.
