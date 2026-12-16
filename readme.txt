=== BTCPay Server - Accept Bitcoin payments in WooCommerce ===
Contributors: ndeet, kukks, nicolasdorier
Donate link: https://btcpayserver.org/donate/
Tags: Bitcoin, Lightning Network, BTCPay Server, WooCommerce, payment gateway
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 2.8.10
License: MIT
License URI: https://github.com/btcpayserver/woocommerce-greenfield-plugin/blob/master/license.txt

BTCPay Server is a free and open-source bitcoin payment processor which allows you to receive payments in Bitcoin and altcoins directly, with no fees, transaction cost or a middleman.

== Description ==

= Accept Bitcoin payments in your WooCommerce powered WordPress site with BTCPay Server =

BTCPay Server for WooCommerce is a revolutionary, self-hosted, open-source payment gateway to accept Bitcoin payments. Our **seamless integration** with WooCommerce allows you to connect your self-hosted [BTCPay Server](https://btcpayserver.org) and start accepting Bitcoin payments in **[just a few simple steps](https://docs.btcpayserver.org/WooCommerce)**.

= Features: =

* **Zero fees**: Enjoy a payment gateway with no fees. Yes, really!
* **Fully automated system**: BTCPay takes care of payments, invoice management and refunds automatically.
* **Display Bitcoin QR code at checkout**: Enhance customer experience with an easy and secure payment option.
* **No middlemen or KYC**:
    * Direct, P2P payments (going directly to your wallet)
    * Say goodbye to intermediaries and tedious paperwork
    * Transaction information is only shared between you and your customer
* **Self-hosted infrastructure**: Maintain full control over your payment gateway.
* **Direct wallet payments**: Be your own bank with a self-custodial service.
* **Lightning Network** integrated out of the box - instant, fast and low cost payments and payouts
* **Reporting and accounting** - CSV exports
* **Advanced invoice management** and refunding integrated in the WooCommerce UI
* **Real-time exchange price tracking** for correct payment amounts
* **Versatile plugin system**:
    * Extend functionality according to your needs
    * Accept payments in altcoins through various plugins
* **Elegant checkout design**: Compatible with all Bitcoin wallets and enhanced with your store's logo and branding for a unique UX.
* **Point-of-sale** integration - Accept payments in your physical shops
* **Multilingual ready**: Serve a global audience right out of the box.
* **Top-notch privacy and security**: Protect your and your customers' data.
* **Community-driven support**: Get responsive assistance from our dedicated community ([Mattermost](http://chat.btcpayserver.org) or [Telegram](https://t.me/btcpayserver)).
* Extensive [documentation](https://docs.btcpayserver.org/WooCommerce) and [video](https://www.youtube.com/c/btcpayserver) tutorials

The non-profit [BTCPay Server Foundation ](https://foundation.btcpayserver.org)is committed to keeping this powerful payment gateway free forever. Our mission is to enable anyone to accept bitcoin regardless of financial, technical, social or political barriers.


== Installation ==

This plugin requires WooCommerce. Please make sure you have WooCommerce installed.

To integrate BTCPay Server into an existing WooCommerce store, follow the steps below or check our official [installation instructions](https://docs.btcpayserver.org/WooCommerce/).

### 1. Deploy BTCPay Server (optional) ###

This step is optional, if you already have a BTCPay Server instance setup you can skip to section 2. below. To launch your BTCPay server, you can self-host it, or use a third party host.

#### 1.1 Self-hosted BTCPay ####

There are various ways to [launch a self-hosted BTCPay](https://github.com/btcpayserver/btcpayserver-doc#deployment). If you do not have technical knowledge, use the [web-wizard method](https://launchbtcpay.lunanode.com) and follow the video below.

https://www.youtube.com/watch?v=NjslXYvp8bk

For the self-hosted solutions, you will have to wait for your node to sync fully before proceeding to step 3.

#### 1.2 Third-party host ####

Those who want to test BTCPay out, or are okay with the limitations of a third-party hosting (dependency and privacy, as well as lack of some features) can use a one of many [third-party hosts](ThirdPartyHosting.md).

The video below shows you how to connect your store to such a host.

https://www.youtube.com/watch?v=IT2K8It3S3o

### 2. Install BTCPay WooCommerce Plugin ###

BTCPay WooCommerce plugin is a bridge between your BTCPay Server (payment processor) and your e-commerce store. No matter if you are using a self-hosted or third-party solution from step 1., the connection process is identical.

You can find detailed installation instructions on our [WooCommerce documentation](https://docs.btcpayserver.org/WooCommerce/).

Here is a quick walk through if you prefer a video:

https://www.youtube.com/watch?v=ULcocDKZ1Mw

###  3. Connecting your wallet ###

No matter if you're using self-hosted or server hosted by a third-party, the process of configuring your wallet is the same.

https://www.youtube.com/watch?v=xX6LyQej0NQ

### 4. Testing the checkout ###

Making a small test-purchase from your own store, will give you a piece of mind. Always make sure that everything is set up correctly before going live. The final video, guides you through the steps of setting a gap limit in your Electrum wallet and testing the checkout process.

https://www.youtube.com/watch?v=Fi3pYpzGmmo

Depending on your business model and store settings, you may want to fine tune [your order statuses](https://docs.btcpayserver.org/WooCommerce/#41-global-settings).

== Frequently Asked Questions ==

Q: Why are there no fees?
A: We don't process your payments so we can't charge any fees. You need to run your own BTCPay Server (or use a 3rd party host). BTCPay Server enables you to process the payments yourself without any middlemen. For more information look at our website [btcpayserver.org](https://btcpayserver.org).

You'll find extensive documentation and answers to many of your questions on [BTCPay for WooCommerce V2 docs](https://docs.btcpayserver.org/WooCommerce) and on [BTCPay for WooCommerce integrations FAQ](https://docs.btcpayserver.org/FAQ/Integrations/#woocommerce-faq).

== Screenshots ==

1. Provides a Bitcoin / Lightning Network (and other) payment gateway on checkout.
2. Your customers can pay by scanning the QR-Code with their wallet or copy and paste the receiving address.
3. After successful payment the customers will get redirected to the order page. The order will be marked as paid automatically.
4. On the settings form you can connect to your BTCPay Server instance by just entering the URL and clicking on "Generate API Key" button.
5. You will get redirected to your BTCPay Server instance and just need to confirm the permissions of the API key. You will get redirected back to the settings form and the webhook will get set up automatically. You are ready to go.
6. On BTCPay Server you have extensive reporting and accounting features.

== Upgrade Notice ==

= 2.8.10 =

Security hardening release. The BTCPay connection settings (URL, API key, store ID, webhook secret) are now only visible and editable to administrators (`manage_options`) — shop managers keep the general settings but lose access to the connection fields. Settled invoices are verified against the order total and currency before an order is marked as paid, and unexpected webhook processing errors return HTTP 503 so BTCPay Server retries them. Changing the BTCPay connection while a manual webhook secret is stored now requires entering the new secret or using the rotation checkbox. "Protect order status" is enabled by default and works as documented again; if you rely on expired/invalid invoices cancelling unconfirmed orders (e.g. Processing mapped to processing), disable it.

= 2.8.9 =

Fix invoice creation for additional payment methods: payment method IDs derived from hyphenated methods (e.g. USDC-FLINT) were sent with an underscore, which the invoice API rejects for anything but the default methods ("Invalid PaymentMethodId").

= 2.8.8 =

Webhook hardening: invalid webhook requests now receive proper client error responses. Note that BTCPay Server does not automatically retry on 4xx responses, so redeliver affected events manually after fixing a webhook secret mismatch.

= 2.8.7 =

Bug fix for order return links on stores served over multiple domains, including Tor/onion addresses.

= 2.8.6 =

Security hardening and webhook reliability fixes, including retries when settled invoice verification fails.

= 2.8.5 =

* Improvement: Allow order return link to be valid 24h, handle expired links gracefully.

== Changelog ==

= 2.8.10 :: 2026-12-15 =

* Security: Restrict the BTCPay connection settings (URL, API key, store ID, webhook secret, setup wizard) to administrators (`manage_options`). Shop managers can no longer view or edit the connection settings; previously the pre-filled API key and webhook secret were readable from the settings HTML. (#102)
* Security: Verify settled invoices against the order total and currency (per-invoice creation snapshot) before marking an order as paid. Payments for a stale invoice that no longer matches the edited order no longer complete the order.
* Security: Require a new webhook secret or the explicit rotation checkbox when the BTCPay connection changes while a manual webhook secret is stored; resubmitting the old secret no longer carries it over to the new server/store.
* Security: Validate the submitted server URL and API key against BTCPay `server/info`; a blank API key field keeps the stored key.
* Security: Reject webhook requests larger than 256 KiB with HTTP 413 before reading or authenticating them.
* Security: Handle late and superseded invoices safely: lifecycle events of replaced invoices are ignored, money arriving on a replaced invoice is verified and adopted, and the replacement invoice is invalidated (checkout aborts if invalidation fails). Settlements of a different invoice on an already-paid order are documented as double payments and never overwrite the payment reference.
* Fix: Repeat settlements of the recorded invoice no longer downgrade completed or refunded orders back to processing; unpaid orders still complete when the payment settles (e.g. paid-late).
* Fix: Return HTTP 503 for unexpected webhook processing errors so BTCPay Server redelivers the event instead of silently succeeding.
* Fix: "Protect order status" works as documented again (default enabled) and protects processing, completed, refunded and configured settled statuses, including overlapping order-state mappings; when disabled, expired/invalid invoices can cancel unconfirmed orders again.
* Fix: Saved order-state mappings are merged with the defaults per key; invalid mapping values request redelivery instead of being silently dropped.
* Fix: An API error during checkout no longer creates a second payable invoice; `markInvoiceInvalid()` failures abort checkout and are reported.
* Fix: Accept manually marked (`Marked`) settlements and legacy invoices without an additional status; `PaidLate` stays rejected.
* Fix: Defer admin notifications to `admin_init` to fix the WordPress 6.7 `_load_textdomain_just_in_time` notice.
* Maintenance: Update npm dependencies and bump `@wordpress/scripts` to v37 (build toolchain only; compiled assets unchanged). (#101)

= 2.8.9 :: 2026-11-15 =

* Fix: Fix invoice creation for additional payment methods other than the defaults: hyphenated payment method IDs (e.g. USDC-FLINT) were converted to underscores and rejected by the invoice API with "Invalid PaymentMethodId". (#100)

= 2.8.8 :: 2026-11-10 =

* Fix: Return client errors for invalid webhook requests: HTTP 405 for non-POST requests and HTTP 400 for empty bodies or missing/invalid signatures, instead of empty 200 or generic 500 responses. Note: BTCPay Server does not automatically retry 4xx responses, so redeliver affected events manually after correcting a webhook secret mismatch. (#98)
* Fix: Guard update scripts against direct web requests so they can no longer produce fatal errors when accessed directly. (#99)

= 2.8.7 :: 2026-10-30 =

* Fix: Keep the checkout return link on the host the customer is browsing, so shoppers on alternative domains (including Tor/onion) keep their WooCommerce session and reach the order confirmation. (#96)

= 2.8.6 :: 2026-10-20 =

* Fix: Return HTTP 503 when settled invoice verification fails so BTCPay can retry the webhook. (#95)
* Fix: Ignore duplicate webhook deliveries and protect completed or refunded orders from earlier invoice events. (#94)
* Security: Restrict changes to the review reminder setting to authorized administrators. (#92)
* Fix: Reject non-positive invoice and refund amounts. (#91)
* Security: Redact sensitive checkout data from debug logs and warn administrators when debug logging is enabled. (#90)
* Security: Validate API key permissions and prevent submitted callback data from overriding the setup configuration. (#87)
* Improvement: Warn when the configured BTCPay Server URL uses HTTP instead of HTTPS. (#89)
* Security: Escape webhook IDs when displaying them in the settings. (#88)

= 2.8.5 :: 2026-09-28 =

* Improvement: Allow order return link to be valid 24h, handle expired links gracefully.

= 2.8.4 :: 2026-09-21 =

Re-release of 2.8.3 due to an issue with the automatic build process.

* Fix: Global customer/checkout message inheritance in classic and Blocks checkout, supporting explicit per-gateway overrides while preserving existing custom messages.
* Fix: Gateway icon selection and removal not activating WooCommerce’s Save button on WooCommerce >=11.0.
* Fix: Improve security by masking api key and webhook secret on BTCPay settings.

= 2.8.3 :: 2026-09-21 =

* Fix: Global customer/checkout message inheritance in classic and Blocks checkout, supporting explicit per-gateway overrides while preserving existing custom messages.
* Fix: Gateway icon selection and removal not activating WooCommerce’s Save button on WooCommerce >=11.0.
* Fix: Improve security by masking api key and webhook secret on BTCPay settings.

= 2.8.2 :: 2026-08-19 =

* Fix: Double check invoice status on webhook updates.

= 2.8.1 :: 2026-08-10 =
* Fix: WooCommerce 11.0 compatibilty for modal checkout
* Fix: Remove option to send customer data to BTCPay
* Fix: Don't send additional order data to BTCPay
* Fix: Improve setup api wizard flow
* Maintenance: Test WordPress 7.0 compatibilty

= 2.8.0 :: 2026-04-20 =
* Feature: On customer order details show link to BTCPay invoice checkout page to see receipt or retry payment in case of interruption
* Feature: On customer order details show link refunds (setting "Customer visible refunds" needs to be enabled)
* Feature: Make separate payment gateways work for WooCommerce blocks checkout
* Feature: Add column to order overview with icons for BTCPay, Bitcoin and LN payments and link to the invoice on BTCPay


Changelog of older releases can be found [here](https://github.com/btcpayserver/woocommerce-greenfield-plugin/blob/master/changelog.txt)
