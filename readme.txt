=== Poolnex Crypto Payments for WooCommerce ===
Contributors: poolnex
Tags: crypto, usdt, bitcoin, payment gateway, woocommerce
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Take USDT, USDC, Bitcoin and other crypto at your WooCommerce checkout, paid on the Poolnex payment page and credited to your Poolnex account.

== Description ==

Add "Crypto" to your checkout. Your customer picks it, pays on the secure Poolnex payment page in USDT, USDC, Bitcoin, Ethereum or Litecoin, and comes back to your shop. The order is marked paid once Poolnex confirms the payment, and the money is credited to your Poolnex business account.

= What your customers get =

* **Crypto at your checkout**, with the coin icons, next to your other payment methods.
* **A clear payment page:** they pick a coin and pay the exact amount shown, by QR code or address, from any wallet or exchange. The price is held while they pay.
* **Back to your shop** when it is done, with the usual WooCommerce emails.

= What you get =

* **Orders that update by themselves.** Paid orders move to Processing; anything unusual goes On hold with a note that says what arrived.
* **Your money in your Poolnex account.** Keep it in crypto, turn on auto-convert to receive one currency, or withdraw to your bank.
* **A guided setup.** The settings page walks you from no account to a working checkout, then shows a checklist of anything still to fix.

= Details =

* **Prices stay in your shop currency.** The payment page shows the coin amount live, at the moment the customer pays.
* **Orders follow Poolnex.** Paid orders move to Processing. A payment that arrives in part, or is still being checked, puts the order On hold with a note saying how much arrived. Unpaid payments end in Cancelled, and an order the plugin cancelled reopens if a late payment still arrives.
* **No missed payments.** Poolnex notifies your shop of every change, and the plugin also checks each waiting order on a schedule, so orders update even if your server blocks the notifications.
* **Classic and block checkout**, and WooCommerce order storage (HPOS).
* **One payment per order.** Clicking pay twice, or retrying after a network error, never makes a second payment; changing the order total makes a new one for the new total.
* **Refunds** are made by hand from your Poolnex account.

You need a Poolnex account with business mode turned on. Both are free; see Installation, or [poolnex.com/services/merchant-payments](https://poolnex.com/services/merchant-payments).

The full source code is in this plugin; there is no build step and nothing is minified. The coin icons are from [cryptocurrency-icons](https://github.com/spothq/cryptocurrency-icons) (CC0, public domain).

== External services ==

This plugin connects to the Poolnex payment service (https://poolnex.com), which is what takes the payment. Without it the plugin does nothing.

What is sent, and when:

* **When you save the settings, and about once a day after that:** your secret key, to read your Poolnex business name, the currencies Poolnex accepts, your allowed shop domains and the secret used to check Poolnex's notifications.
* **When a customer chooses Crypto at checkout:** the order number, the order total and its currency, a short description ("Order 123 at Your Shop"), the customer's email address, and three addresses on your shop: where to send the customer after paying, where to send them if they leave, and where Poolnex sends payment updates.
* **When Poolnex sends a payment update, when the customer comes back, and on a schedule for orders that are waiting:** the order number, to read the payment's state.

The customer is sent to Poolnex's payment page (on poolnex.com) to pay. Nothing is sent before you enter a key and enable the payment method.

Poolnex [Terms of Service](https://poolnex.com/terms) and [Privacy Policy](https://poolnex.com/privacy).

== Installation ==

About ten minutes. The plugin's settings page shows these same steps, with links.

1. Install and activate this plugin in WordPress.
2. No Poolnex account yet? Sign up free at [poolnex.com/signup](https://poolnex.com/signup) and confirm your email.
3. In Poolnex, open Profile, Business mode, Set up, and enter your business name.
4. Open Business, Settings, Online shop (set a PIN first if asked). Create an API key and copy it: it is shown only once. Under Shop domains, add your shop's domain, for example `shop.example.com`.
5. In WordPress, go to WooCommerce, Settings, Payments, Poolnex crypto payments. Paste the key, tick Enable and save. The page then shows your business name and a checklist of anything still to fix.
6. Place a small real order and pay it in crypto.

Your shop must use `https://`, and its currency must be one Poolnex accepts; otherwise the payment method stays hidden at checkout and the settings page says why.

== Frequently Asked Questions ==

= Is there a test mode? =

No. Check your setup with a small real payment.

= Which coins can my customers pay with? =

Every coin Poolnex accepts for payments at that moment: today USDT (on Ethereum and on Tron), USDC, Bitcoin, Ethereum and Litecoin. The customer chooses on the payment page.

= What if my shop does not receive Poolnex's notifications? =

The plugin also asks Poolnex about each waiting order every few minutes (through WooCommerce's scheduled actions), so orders still update. If your site has little traffic, set up a real cron job for WP-Cron.

= What happens if the customer pays too little, or too late? =

The order goes On hold with a note saying how much arrived. Check it in Poolnex and settle it with the customer.

= How do I refund a customer? =

From your Poolnex account, by hand. WooCommerce's refund button does not send money back.

= What happens when I deactivate or delete the plugin? =

Deactivating stops its scheduled checks. Deleting it also removes its settings. Orders keep their notes and Poolnex payment numbers.

== Screenshots ==

1. Crypto at your WooCommerce checkout, with the coins it takes.
2. On the Poolnex payment page, your customer chooses the coin.
3. The exact amount and the address to send it to, with a QR code and a countdown.
4. The order, marked paid by itself, with the Poolnex payment noted on it.
5. The settings page once connected: a checklist of what checkout needs.
6. The setup guide, for a shop with no Poolnex account yet.

== Changelog ==

= 1.1.0 =
* Coin icons next to Crypto at checkout (classic and block checkout); can be turned off.
* The settings page guides you from no Poolnex account to a working checkout, shows a checklist once connected, and pictures of what your customers see.

= 1.0.0 =
* First release.
