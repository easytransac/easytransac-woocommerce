=== EasyTransac for WooCommerce ===
Contributors: easytransac
Tags: payment, credit card, sepa, apple pay, google pay
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 7.6
WC tested up to: 11.3
Stable tag: 4.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept card, Apple Pay, Google Pay, SEPA Direct Debit and Pay by Bank payments with EasyTransac.

== Description ==

* Card payments on the EasyTransac payment page, or in the Drop-in embedded in your checkout with Apple Pay and Google Pay
* Saved cards for logged-in customers (the card security code is asked again)
* SEPA Direct Debit and Pay by Bank
* WooCommerce Subscriptions: EasyTransac collects the recurring payments and each one creates a renewal order
* Full and partial refunds from the order screen
* Classic checkout and checkout blocks, High-Performance Order Storage

Orders are confirmed by the EasyTransac notification, whose signature is checked, or by a server-to-server status request when the customer comes back. Data sent by the browser is never trusted to mark an order paid.

== External services ==

This plugin connects to the EasyTransac payment service, operated by EASYTRANSAC SAS, to take payments. Nothing is sent before the customer chooses an EasyTransac payment method at checkout.

* When an order is paid, the plugin sends the order reference, amount and currency, and the customer's name, email, phone, billing address, IP address and browser user agent to the EasyTransac API (https://www.easytransac.com/api) to create the payment, then reads the payment status back. Refunds and stops of recurring payments made from WooCommerce are sent to the same API.
* With the embedded card form (Drop-in), the checkout page loads the EasyTransac Drop-in script from easytransac.com; card data is entered in this form and sent to EasyTransac only.
* EasyTransac sends payment notifications to your shop.

Terms of use: https://www.easytransac.com/conformite/conditions-generales-dutilisation
Privacy policy: https://www.easytransac.com/conformite/politique-de-confidentialite

== Installation ==

1. Install and activate the plugin, then go to WooCommerce > Settings > Payments.
2. Open "EasyTransac card", paste the API key of your EasyTransac application and choose the environment.
3. In your EasyTransac dashboard (E-commerce > Applications), set the notification URL shown under the API key field.
4. Repeat for SEPA Direct Debit and Pay by Bank if you use them: each method has its own EasyTransac application and API key.

The payment methods are offered only when the shop currency is the currency of your EasyTransac account (EUR by default).

== Frequently Asked Questions ==

= Where are the logs? =

In WooCommerce > Status > Logs, source "easytransac". Enable "Debug log" to log the API exchanges; card data, IBANs and keys are masked.

= The server cannot verify the EasyTransac certificate =

Some hosts have an outdated certificate store. Download a CA bundle (for example cacert.pem from curl.se) and set its path in "CA certificates file".

== Changelog ==

= 4.0.0 =
* Rewritten payment processing: orders are confirmed only by the signed notification or a server-to-server status check, with amount, currency and duplicate checks.
* A paid order no longer goes back to pending or failed on a late notification; a second payment on the same order is put on hold for review.
* Saved cards: the card security code is asked, and saved cards are attached to an account only when the payment email is the account email. Cards saved with version 3 must be saved again.
* Sandbox mode applies to every payment method.
* Logs moved to WooCommerce logs, with sensitive data masked.
* WooCommerce Subscriptions: renewals created from the EasyTransac recurring payments; cancelling a subscription stops the recurring payments.
* Requires PHP 7.4 or later, tested up to PHP 8.5.

= 3.1.0 =
* Drop-in, Apple Pay and Google Pay, checkout blocks.

== Upgrade Notice ==

= 4.0.0 =
Security and reliability update. Your settings are kept. Customers have to save their card again.
