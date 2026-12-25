=== Sendnord – Email Marketing, Signup Forms and Automations ===
Contributors: sendnord
Tags: email marketing, newsletter, signup form, woocommerce, abandoned cart
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Signup forms, opt-in checkboxes and form plugin signups for Sendnord, plus WooCommerce orders, carts, products and coupons for automations.

== Description ==

Sendnord is an email marketing platform. This plugin connects your WordPress site and WooCommerce store to your Sendnord account.

**Signup forms**

* Add any Sendnord form with the "Sendnord form" block or the `[sendnord_form id="..."]` shortcode.
* Fields, consent text and double opt-in come from the form you designed in Sendnord.
* Submitted server-side: no API key is ever in your pages. Spam trap and rate limiting included.

**Email opt-in checkboxes**

* An unticked "email me news" checkbox on registration, comments and WooCommerce checkout (classic and block checkout).
* Only people who tick it are subscribed, with their IP address, browser, page and time recorded as proof of consent.

**Your form plugins**

* Send signups from Contact Form 7, WPForms, Elementor Pro forms, Gravity Forms and Ninja Forms to Sendnord.
* Per form: which Sendnord form (list, double opt-in) to sign up through, which fields hold the email, name, phone, company and so on, and where consent comes from: a single-choice checkbox you choose, or a form you confirm is a signup form.
* Submissions without consent are never sent.

**WooCommerce**

* Placed Order, Ordered Product, Fulfilled Order, Cancelled Order and Refunded Order, with products, categories, discount codes and totals, for post-purchase and win-back automations, segments and revenue reports.
* Abandoned checkouts: Started Checkout when a shopper enters their email, with a link that puts their cart back.
* Optional Viewed Product and Added to Cart for shoppers who are logged in or have entered their email.
* Product catalogue: published products with prices, images and stock, for product blocks in emails (best sellers, newest, products you pick, products related to an order or cart). Changes are sent within a minute.
* Unique coupon codes: one-time codes copied from a WooCommerce coupon you choose, made in your store before an email needs them.
* Import up to 24 months of past orders. Past orders never trigger automations.
* Buying never subscribes anyone to marketing email; only the opt-in checkbox does.
* Compatible with High-Performance Order Storage (HPOS) and the block checkout.

**Users**

* Optionally add users with the roles you choose as Sendnord contacts, with a Created Account event. This never subscribes them.

**Reliable**

* Everything is sent in the background with automatic retries, so checkout is never slowed down and nothing is counted twice.
* Credentials are stored encrypted.

== External services ==

This plugin connects to Sendnord (https://sendnord.com), the email marketing service you sign up for separately. It is required for the plugin to do anything. Nothing is sent before you connect.

* **When connecting:** your browser goes to app.sendnord.com to sign in and approve access; the site then exchanges a one-time code at api.sendnord.com. Alternatively you paste an API key.
* **Signup forms, opt-in checkboxes and form plugins:** when a visitor submits a form with consent, their email address, the form fields you chose to send, IP address, browser (user agent) and the page URL are sent to api.sendnord.com. Form designs are fetched from api.sendnord.com to display Sendnord forms.
* **WooCommerce orders (if enabled):** for each order, the customer's email, name, phone, company, city, country and the order details (products, categories, prices, discounts, totals) are sent to api.sendnord.com. With abandoned checkouts enabled, the email entered at checkout and the cart contents are sent. With product views enabled, viewed and added products of identified shoppers are sent.
* **Product catalogue (if enabled):** product names, links, images, prices, categories, stock and sales counts are sent to api.sendnord.com, plus the store's name, address and currency.
* **Coupon codes (if enabled):** every few minutes the site asks api.sendnord.com which codes to make and reports the codes it made. No customer data is sent.
* **Users (if enabled):** the email address, name, roles and sign-up date of users with the roles you choose are sent to api.sendnord.com.

Sendnord terms of service: https://sendnord.com/terms
Sendnord privacy policy: https://sendnord.com/privacy

== Installation ==

1. Install and activate the plugin.
2. Open **Sendnord** in the WordPress menu and click **Connect to Sendnord**. Sign in and click **Allow**. This works for sites in a subfolder too.
   (Site without https, or sign-in blocked? Use an API key with the permissions Contacts read/write, Forms read, Events write and, for WooCommerce products and coupons, Store write.)
3. Add the Sendnord form block to a page, choose your opt-in checkboxes, connect your form plugins and, with WooCommerce, choose what to sync.

== Frequently Asked Questions ==

= Does buying something subscribe the customer? =

No. Customers are added to Sendnord so you can send order emails and see purchase history, but they only receive marketing email if they tick the opt-in checkbox or sign up through a form.

= Which submissions from my form plugins are sent? =

Only those with consent: the checkbox you chose is ticked, or the form is one you confirmed is a signup form (recorded with your name and the date). Other submissions stay in WordPress.

Choose a checkbox whose text says people will get email from you and that starts unticked. Lists with several choices can't be used, and if the checkbox is later removed from the form, nothing is sent until you choose another.

= How do unique coupon codes work? =

Create a normal coupon in WooCommerce with the discount and rules you want. In Sendnord, create a coupon of the kind WooCommerce and enter that coupon's code. The plugin makes copies that work once, for one customer, until the end date you set in Sendnord. Unused copies are deleted 30 days after they end.

= What happens if Sendnord is unavailable? =

Orders, products and signups are queued and retried automatically for several hours. Problems are listed on the Sendnord settings page.

= How do I disconnect? =

Click **Disconnect** on the Sendnord settings page. Access is revoked in Sendnord too. Uninstalling the plugin deletes all its settings; coupon codes already made stay in WooCommerce because customers may hold them.

== Screenshots ==

1. Connection: the Sendnord account this site sends to.
2. Signup forms: your Sendnord forms with their shortcodes, and opt-in checkboxes.
3. Form plugins: which forms sign people up, and where their consent comes from.
4. WooCommerce: orders, abandoned checkouts, products and unique coupon codes.
5. Users: add users by role as contacts, without subscribing them.

== Changelog ==

= 1.1.0 =
* Product catalogue sync for product blocks in Sendnord emails.
* Unique one-time WooCommerce coupon codes for Sendnord coupons.
* Connect Contact Form 7, WPForms, Elementor Pro, Gravity Forms and Ninja Forms forms to Sendnord, with field mapping and consent.
* Optionally add users by role.
* Sign-in works for WordPress installed in a subfolder; sites without https connect with an API key.
* Settings in tabs.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.1.0 =
Product sync and unique coupon codes. Sites connected by signing in: disconnect and connect again to allow them.
