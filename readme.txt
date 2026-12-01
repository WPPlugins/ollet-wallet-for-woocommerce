=== Ollet – Wallet for WooCommerce ===
Contributors: beautifulplugins
Tags: wallet, store credit, woocommerce wallet, refund, top-up
Requires at least: 6.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A store wallet you can trust with real money: top-ups, wallet payments, refunds as store credit and a ledger that always adds up.

== Description ==

Ollet gives every registered WooCommerce customer a wallet for your store. Customers add funds with any payment method you accept, pay for orders with their balance in one click, and receive refunds and store credit straight into their wallet. You get a clear, auditable record of every cent and tools to prove that every balance is correct.

= Built for accuracy first =

* **Exact amounts.** Balances are stored and calculated in whole cents (minor units), never with floating point numbers, so there are no rounding drifts.
* **A ledger that cannot be rewritten.** Every change is a ledger entry with its date, reason, source and the person who made it. Entries are never edited or deleted; mistakes are corrected with a reversal that keeps both entries on record.
* **Safe under pressure.** Each payment locks the wallet in the database, so two tabs or two devices can never spend the same balance twice.
* **No double credits.** Every top-up, payment and refund has a unique key. Payment gateways that report the same payment several times cannot credit or charge a wallet twice.
* **Built-in reconciliation.** One click (or `wp ollet reconcile`) recalculates every wallet from its ledger and shows any difference. Opt in to a weekly check that emails you if something does not match.

= For your customers =

* A **Wallet** page in My Account with the available balance, store credit and paid-in funds, and a filterable transaction history.
* **Add funds** with suggested amounts or a custom amount, paid with any of your payment methods.
* **Pay with the wallet** on the classic checkout and on the Cart & Checkout blocks.
* **Refunds to the wallet**, restoring exactly the funds that were used.
* Clear **emails** when money is added to or removed from the wallet.

= For your team =

* **Overview** of what your store owes customers (outstanding balance), split into store credit and customer funds, plus 30-day activity.
* **Customers** list with search, filters and sorting, and a page per customer with balances, reserved funds and the full ledger.
* **Adjust balances** with a required internal reason, an optional customer note and email, and an extra confirmation for large amounts. There is no "set balance" button that could silently overwrite a balance: only additions and removals that are recorded.
* **Lock or close** a wallet when needed.
* **Order screen panel** showing what an order paid from the wallet, what was returned, and the related ledger entries.
* **Refunds** with WooCommerce's normal refund button. Wallet-paid orders can return money automatically when they are cancelled.

= Store credit and customer funds =

Ollet keeps two kinds of money apart:

* **Customer funds** – money customers paid you with a top-up.
* **Store credit** – value you granted: goodwill, compensation, refunds as credit.

You choose which is spent first. Refunds always return to the same kind of money the payment used. Keeping them apart makes your bookkeeping clearer and protects you if rules differ for each.

= Developer friendly =

* REST API (`ollet/v1`) for customers and administrators. Amounts are exchanged as decimal strings, and adjustments require an `Idempotency-Key` header.
* WP-CLI commands: `wp ollet balance`, `wp ollet ledger`, `wp ollet adjust` and `wp ollet reconcile`.
* A single service (`LedgerService`) moves money, with documented actions and filters, and an extension API for add-ons.
* Templates can be overridden from your theme.

= Compatibility =

* WooCommerce High-Performance Order Storage (HPOS) and the legacy order storage.
* WooCommerce Cart & Checkout blocks and the classic checkout.
* Multisite: each site has its own wallets.
* Requires a database with transactional tables (InnoDB), which is the default on almost every host. If the wallet tables are not transactional, Ollet disables wallet transactions and tells you why.

= Privacy =

Ollet does not send any data to external services and does not track you or your customers. It works with the WordPress personal data export and erasure tools and suggests text for your privacy policy.

= Important: legal and accounting =

Wallet balances are money you owe your customers. Depending on where you sell, prepaid balances and store credit can be subject to rules on gift cards, prepaid value, expiry and unclaimed property, and your payment provider may have rules about selling stored value. Top-ups are usually not revenue until they are spent. Ollet gives you accurate records, but it is not legal or accounting advice: please check your obligations with a qualified professional.

== Installation ==

1. Make sure WooCommerce is installed and active.
2. Install Ollet from **Plugins → Add New**, or upload the plugin folder to `/wp-content/plugins/`.
3. Activate the plugin.
4. Go to **WooCommerce → Wallets → Settings** to set top-up limits and suggested amounts.
5. Go to **WooCommerce → Settings → Payments** and make sure **Ollet Wallet** is enabled.
6. Customers find their wallet under **My Account → Wallet**. If that page shows "not found", visit **Settings → Permalinks** once to refresh the links.

== Frequently Asked Questions ==

= Who can have a wallet? =

Every customer with an account on your store. Guests do not have a wallet. A wallet is created automatically the first time it is needed.

= Can customers pay part of an order with the wallet? =

Not in version 1.0. The wallet is offered at checkout when the available balance covers the whole order total. Paying part of an order with the wallet and the rest with another method is planned for a future version.

= How do customers add funds? =

From **My Account → Wallet**: they pick a suggested amount or type one, and pay at checkout with any payment method you accept. The funds are added as soon as the payment is confirmed. Pending, on-hold and failed payments never add funds.

= Can coupons be used on a top-up? =

No. A coupon would add more to the wallet than the customer paid, so coupons are not accepted on top-ups. A top-up is also always paid on its own, separately from other products.

= What happens when I refund a top-up? =

The refunded amount is removed from the customer's funds. If the customer already spent part of it, Ollet never takes the wallet below zero: it removes what is available and adds an order note so you can follow up. The refund itself is never blocked.

= What happens when I refund an order paid with the wallet? =

Use the normal WooCommerce **Refund** button and choose **Refund via Ollet Wallet**. The money returns to the wallet, to the same kinds of funds the payment used. Partial refunds are split proportionally. You can never refund more to the wallet than the wallet paid.

= Can I edit or delete a transaction? =

No, and that is deliberate. A financial record that can be edited cannot be trusted. To correct a mistake, open the customer's wallet and **reverse** the entry: Ollet adds an opposite entry and keeps both on record.

= How do I know the balances are correct? =

Go to **WooCommerce → Wallets → Tools** and run the ledger check, or run `wp ollet reconcile`. It recalculates every wallet from its ledger. You can also enable a weekly check that emails the site administrator if anything does not match.

= Can customers withdraw their balance as cash or send it to someone else? =

No. Ollet is a closed-loop store wallet: balances can only be spent in your store. Cash withdrawals and transfers between customers can bring additional legal obligations and are not part of Ollet.

= Does Ollet work with multi-currency plugins? =

Ollet keeps wallets in your store's base currency. When a different currency is active at checkout, the wallet payment method is not offered, so amounts are never converted silently.

= What happens to wallet data when I delete the plugin? =

Nothing, unless you ask for it. Wallet records are kept by default because they are financial records. To remove all data on deletion, enable **Delete all wallet data** in **WooCommerce → Wallets → Settings** first.

= Does Ollet connect to external services? =

No. Ollet makes no requests to external services and contains no tracking.

== Screenshots ==

1. The Wallet page in My Account: balance, suggested top-up amounts and transaction history.
2. Paying with the wallet on the Checkout block.
3. Overview: outstanding balance, store credit, customer funds and 30-day activity.
4. A customer's wallet with the adjustment form and the full ledger.
5. The ledger check in Tools.
6. Wallet details on the order screen.
7. All wallets with search, status filters and sorting.

== Changelog ==

= 1.0.2 =
* Improved: the plugin now loads its classes with Composer's optimized autoloader.
* Tested with WooCommerce 11.3.

= 1.0.1 =
* Improved: admin notices (requirements, database engine and extension compatibility warnings) now appear only on the Plugins screen and the WooCommerce → Wallets page instead of across the whole dashboard.
* Improved: every admin action now checks the user's capability before reading any request data, then verifies the nonce.
* Improved: the My Account top-up form now explicitly requires a logged-in user in addition to its nonce check.

= 1.0.0 =
* Added: customer wallets with store credit and customer funds.
* Added: top-ups from My Account with suggested amounts and limits.
* Added: wallet payment method for the classic checkout and the Cart & Checkout blocks.
* Added: refunds to the wallet that restore the original fund types, and automatic return of the wallet payment when an order is cancelled.
* Added: top-up reversal on refund that never takes a wallet below zero.
* Added: Wallets admin screens: overview, customers, transactions, tools and settings.
* Added: balance adjustments with required reasons, reversals, wallet lock and close.
* Added: ledger reconciliation, rebuild of stored balances and an optional weekly check.
* Added: wallet credited and wallet debited emails.
* Added: REST API `ollet/v1`, WP-CLI commands, privacy exporter and eraser.

== Upgrade Notice ==

= 1.0.2 =
Internal improvements to how the plugin loads. No changes to wallets, balances or settings.

= 1.0.1 =
Security and admin-notice hardening from the WordPress.org plugin review.

= 1.0.0 =
First release.
