=== LookupTax VAT Check ===
Contributors: lookuptax
Tags: vat, woocommerce, reverse charge, tax id, b2b
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Verify B2B VAT numbers and tax IDs at checkout and apply the EU reverse charge to valid ones.

== Description ==

Adds an optional "VAT number" (or "Tax ID") field to the WooCommerce checkout (classic and Checkout block). Each number is checked with the issuing tax authority through LookupTax.

* Valid EU VAT number from another member state than your shop: reverse charge (0% VAT).
* Optional: check tax IDs from every country. Domestic and non-EU numbers are then checked and recorded on the order; tax is not changed. Off by default.
* After a valid check, the buyer sees "Registered to: <business name>" (under the field, or in the order summary of the Checkout block).
* Invalid number: the buyer is asked to correct or remove it (configurable).
* Tax authority unavailable: checkout is never blocked by default. VAT is charged and the order is flagged for review.
* The verdict, registered business name and check time are stored on the order and shown on the order screen.
* Customers can save the number in My Account (billing address) and, optionally, on the registration form. It is checked on save and prefills checkout.
* Admins see the saved number, result and registered name on the user profile and in the Users list (also in the New User Approve dashboard) when reviewing accounts. Nothing is approved automatically.
* WooCommerce Subscriptions: each renewal re-checks the saved number. If it is no longer valid, VAT is charged on that renewal and the order is flagged. Renewals are never blocked.
* PDF Invoices & Packing Slips: the number and result are printed on invoices.
* Results are cached for 24 hours per number.

Requires a LookupTax account and API key. Each uncached check uses one LookupTax credit.

== External services ==

This plugin connects to the LookupTax API (https://api.lookuptax.com) to verify VAT numbers entered at checkout, in My Account, at registration and on subscription renewals.

* What is sent: the VAT number or tax ID and its country, plus your LookupTax API key in a request header. No customer name, address, email or order data is sent.
* When (unless the result is cached): when a buyer enters or changes a number at checkout, when a customer saves it in My Account or registers with it, and when a subscription renews.
* Terms of service: https://lookuptax.com/terms
* Privacy policy: https://lookuptax.com/privacy

== Installation ==

1. Upload the plugin and activate it.
2. Go to WooCommerce → LookupTax VAT and paste your LookupTax API key.
3. Make sure WooCommerce taxes are enabled and your EU tax rates are set up.

== Frequently Asked Questions ==

= What happens if LookupTax or the tax authority is down? =

By default the order goes through, VAT is charged, and the order is flagged for review. You can choose to apply the reverse charge provisionally, or to ask the buyer to try again later.

= Does "check tax IDs from every country" change the tax? =

No. Only valid EU VAT numbers from another member state than your shop get the reverse charge. Other numbers are checked and recorded on the order for your records. Each uncached check uses one credit.

= What happens on a subscription renewal if the number is no longer valid? =

VAT is charged on that renewal, the order is flagged and a note is added. If the tax authority is down, the renewal keeps its previous tax treatment and is flagged; if the check was not made (for example the hourly limit was reached), VAT is charged and the order is flagged. Renewals are never blocked.

= Is the API key exposed to buyers? =

No. It is stored in the WordPress database, never sent to the browser, and only used for server-to-server requests over HTTPS.

== Screenshots ==

1. Checkout block: a valid VAT number from another member state removes VAT and shows the registered business name.
2. Settings under WooCommerce > LookupTax VAT.
3. Order screen: number, result, registered name and reverse charge.

== Changelog ==

= 1.1.0 =
* Optional "check tax IDs from every country" mode (records the result, never changes the tax).
* "Tax ID" field label option.
* "Registered to: <name>" shown under the field after a valid check (classic checkout and Checkout block).
* Number on My Account billing address and, optionally, the registration form; checked on save; prefills checkout.
* Verdict shown to admins on the user profile, the Users list and the New User Approve dashboard.
* WooCommerce Subscriptions: renewal re-check.
* PDF Invoices & Packing Slips: number and result on invoices.
* Checkout block: the order summary updates as soon as the VAT number is entered (WooCommerce 10.8+).
* Checkout block: an order placed before the summary updated is now fully zero-rated.

= 1.0.0 =
* First release.
