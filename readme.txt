=== EasyTransac for WooCommerce ===
Contributors: EasyTransac
Tags: payment, checkout, credit card, apple pay, google pay, drop-in, sepa, pay by bank, one click, subscription
Requires at least: 5.8
Tested up to: 7.0
Requires PHP: 7.4
WC requires at least: 6.0
WC tested up to: 10.6.1
Stable tag: 3.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

EasyTransac payment gateway for WooCommerce with Credit Card, Drop-in checkout, Apple Pay, Google Pay, SEPA, Pay By Bank, One-Click, subscriptions and WooCommerce Blocks support.

== Description ==

EasyTransac for WooCommerce lets merchants accept payments through EasyTransac directly from WooCommerce.

Supported payment methods:

* Credit card through the EasyTransac hosted payment page
* Credit card through embedded Drop-in checkout
* Apple Pay and Google Pay in Drop-in checkout when enabled and supported
* SEPA Direct Debit
* Pay By Bank
* One-Click saved card payments in hosted page mode
* WooCommerce Subscriptions recurring payments
* Multiple payments
* WooCommerce refunds
* WooCommerce classic checkout and checkout Blocks

= Drop-in checkout =

This version adds an embedded EasyTransac Drop-in checkout for card payments.

When Drop-in checkout is enabled, the card form is displayed directly inside the WooCommerce checkout. Apple Pay and Google Pay can also be displayed when they are enabled in the plugin settings and supported by the customer device/browser.

The Drop-in integration supports:

* Simple card payments
* Rebill / recurring payments
* Multiple payments
* Apple Pay
* Google Pay
* Classic checkout
* Checkout Blocks
* Hosted EasyTransac fallback through the existing integration mode

Important: saved cards / One-Click payments are not available in Drop-in checkout because the current EasyTransac Drop-in SDK does not provide saved-card reuse. One-Click remains available with the EasyTransac hosted payment page integration.

= Admin settings =

The Credit card settings include:

* Card integration: choose between Drop-in checkout and EasyTransac hosted payment page
* Environment: visible only when Drop-in checkout is selected
* Apple Pay: visible only when Drop-in checkout is selected
* Google Pay: visible only when Drop-in checkout is selected
* One-Click payments: available for hosted payment page mode

The Environment field controls which Drop-in script is loaded:

* Sandbox: https://sandbox.easytransac.com/api/js/dropin.js
* Production: https://www.easytransac.com/api/js/dropin.js

If the selected environment does not match the API key, the checkout displays an explicit error asking the merchant to verify the Sandbox/Production configuration.

= Order lifecycle in Drop-in mode =

Drop-in checkout creates a WooCommerce order when the payment form is initialized. This is required so EasyTransac can receive a real WooCommerce order ID in the payment session.

The plugin handles this lifecycle as follows:

* The same pending order is reused while the cart hash and total are unchanged.
* A new order is created when the cart changes.
* The previous Drop-in pending order is cancelled when the cart changes before payment.
* The Drop-in pending order is cancelled when the cart is emptied before payment.
* Abandoned Drop-in pending orders are cancelled by the unpaid-order cleanup cron.
* Linked pending subscriptions are cancelled when the initial Drop-in order is cancelled before payment.
* If EasyTransac later confirms a successful payment for an already-cancelled Drop-in order, the order is reopened with payment_complete().

Order notes are added to make the flow understandable in the WooCommerce back office.

= WooCommerce Subscriptions =

The plugin supports WooCommerce Subscriptions.

Subscription rules:

* A subscription product must be purchased alone.
* Only one subscription line item is allowed per order.
* Subscription quantity must be 1.
* Free trials are not supported by the EasyTransac payment flow.

The same rules are applied to hosted payment page mode and Drop-in checkout mode.

= Saved cards / One-Click =

Saved cards remain available in hosted payment page mode.

Saved cards are displayed as a compact select field instead of a long radio list. This avoids very long checkout pages when customers have many saved cards.

In Drop-in checkout mode, saved cards are intentionally disabled and an admin warning is displayed when Drop-in and One-Click are both enabled.

== Installation ==

1. Install and activate WooCommerce.
2. Install and activate EasyTransac for WooCommerce.
3. Create or open your EasyTransac account.
4. Create an EasyTransac application and copy the API key.
5. Go to WooCommerce > Settings > Payments > EasyTransac.
6. Enable the payment methods you want to use.
7. Configure the webhook URL in your EasyTransac back office:
   * Credit card: /wc-api/easytransac
   * SEPA: /wc-api/easytransac-sdd
   * Pay By Bank: /wc-api/easytransac-paybybank
8. For card payments, choose the Card integration mode:
   * EasyTransac hosted payment page
   * Drop-in checkout
9. If Drop-in checkout is selected, choose the correct Environment and enable Apple Pay / Google Pay if needed.

== Testing checklist ==

= Hosted payment page regression =

* Simple card payment
* Rebill / subscription payment
* Multiple payment
* Payment refusal or cancellation
* Saved-card payment
* New-card payment when saved cards exist

= Drop-in classic checkout =

* Drop-in form is displayed when Credit card is selected.
* WooCommerce Place order button is hidden in Drop-in mode.
* WooCommerce Place order button is restored when SEPA or Pay By Bank is selected.
* Simple card payment completes the WooCommerce order.
* Cart is emptied after successful payment.
* Customer is redirected to the WooCommerce success page.
* Rebill creates the WooCommerce subscription and the EasyTransac rebill plan.
* Multiple payment is sent correctly to EasyTransac.
* Apple Pay is displayed only when enabled and supported.
* Google Pay is displayed only when enabled and supported.
* Wrong Sandbox/Production configuration displays a clear error message.
* Card refusal / 3DS cancellation displays an error and does not mark the order as paid.

= Drop-in cart lifecycle =

* Open checkout, then empty cart: the pending Drop-in order is cancelled.
* Open checkout, then change product/cart and return to checkout: the old Drop-in order is cancelled and a new one is created.
* Refresh checkout without changing cart: the same pending order is reused.
* Leave checkout without paying: the pending order is cancelled later by the cron.
* Successful EasyTransac notification after a cancelled Drop-in order reopens/completes the order.

= WooCommerce Blocks =

If the store uses checkout Blocks, repeat the Drop-in tests in the Blocks checkout:

* Display
* Session creation
* Place order button hiding/restoring
* Simple payment
* Rebill
* Multiple payment
* Error handling

== Frequently Asked Questions ==

= Can Drop-in checkout save cards for later use? =

No. The current EasyTransac Drop-in SDK does not provide saved-card reuse. Saved cards remain available with the EasyTransac hosted payment page integration.

= Why is a WooCommerce order created before payment in Drop-in mode? =

The Drop-in session must be created with a real WooCommerce order ID. The plugin creates a pending order when the Drop-in form is initialized and then updates or cancels it depending on the customer actions and EasyTransac notifications.

= What happens if the customer changes the cart after a Drop-in order was created? =

The previous pending Drop-in order is cancelled and a new order is created for the updated cart.

= What happens if the webhook arrives twice? =

Drop-in notifications are handled idempotently. Duplicate notifications are ignored after the first processing.

= What happens if payment is confirmed after the order was cancelled? =

If EasyTransac confirms an authorized or captured payment for a cancelled Drop-in order, the plugin reopens/completes the order so WooCommerce reflects the captured payment.

== Changelog ==

= 3.1.0 =
* Added Drop-in checkout integration for card payments.
* Added Drop-in environment setting for Sandbox and Production scripts.
* Added Apple Pay and Google Pay toggles for Drop-in checkout.
* Added embedded card form support in classic checkout.
* Added Drop-in support for checkout Blocks.
* Added clear Drop-in loading and error states.
* Added explicit error message for Sandbox/Production API key mismatches.
* Hid the WooCommerce Place order button while Drop-in card payment is active.
* Added real WooCommerce order creation for Drop-in payment sessions.
* Added Drop-in support for simple payments, rebill and multiple payments.
* Added safeguards for WooCommerce Subscriptions creation in Drop-in mode.
* Added Drop-in pending order reuse while cart hash and total are unchanged.
* Added automatic cancellation of stale Drop-in pending orders when the cart changes or is emptied.
* Added cleanup of abandoned Drop-in pending orders through the unpaid-order cron.
* Added idempotent Drop-in callback handling.
* Added handling for successful EasyTransac notifications received after a Drop-in order was cancelled.
* Added admin order notes for Drop-in session initialization and cancellation reasons.
* Replaced saved-card radio lists with a compact select field.
* Improved Drop-in checkout styling.
* Tested with WordPress 7.0.
* Verified compatibility with the new WordPress 7.0 admin interface.
* Verified compatibility with WooCommerce checkout Blocks.
* Minor maintenance updates.

= 3.0.3 =
* Added support for partial and full refunds from WooCommerce.

= 3.0.2 =
* Fixed fatal error when WooCommerce Subscriptions is not installed.
* Fixed subscription cancellation handling after payment cancellation.
* Fixed subscription callbacks when WooCommerce Subscriptions is not installed.
* Improved plugin stability.

= 3.0.1 =
* Fixed card payment logo.

= 3.0.0 =
* Major refactoring.
* Added Unified Checkout.
* Added Pay By Bank.
* Added SEPA Direct Debit.
* Added One-Click payment flow.
* Added WooCommerce Blocks compatibility.
* Improved webhook handling.
* Updated EasyTransac SDK.
* Improved logging and debugging tools.

== Upgrade Notice ==

= 3.1.0 =
This version adds Drop-in checkout support for card payments. Test hosted payment page mode and Drop-in mode before enabling it in production.

= 3.0.3 =
Adds support for partial and full refunds from WooCommerce.
