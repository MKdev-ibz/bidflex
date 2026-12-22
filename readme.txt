=== Bidflex ===
Contributors: desarrollowebdigital
Tags: auction, reverse auction, dutch auction, bidding, woocommerce
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Forward, reverse, open-offers and Dutch auctions on any post type, with live updates and payment through WooCommerce or Stripe.

== Description ==

Bidflex adds auctions to the post types you choose: products, services, trips, rentals, events… The auction is shown inside the post with a block or a shortcode, and it updates live while people bid.

= Four auction types =

* **Forward auction**: the highest bid when the time is over wins. Minimum increment and optional hidden reserve price.
* **Reverse auction**: providers make lower and lower offers and the lowest one wins automatically when the time is over.
* **Open offers**: providers send one or more sealed offers, each with a comment about what it includes, and you choose the one you prefer.
* **Dutch auction**: the price drops at regular intervals until a minimum price, and the first person who accepts it wins.

The free version uses one auction type at a time (you choose it in the settings). Existing auctions keep their type when you change it.

= Made to be reliable =

* Bids are saved one at a time per auction, so two people can never win the same item or place the same bid at the same moment.
* Auctions close on time with WP-Cron, a five-minute safety sweep and a check every time an auction is viewed.
* Amounts are stored as whole cents: no rounding errors.
* Prices, countdowns and bid histories update live without reloading the page.

= Payment =

* **WooCommerce**: an order is created for the winner, with the auctioned product when the post is a product.
* **Stripe**: a Stripe payment page, without WooCommerce. Payments are confirmed by webhook.
* **Manual**: you contact the winner and mark the auction as paid.

You set the time to pay and an optional reminder. If the winner does not pay in time, you decide: give a new deadline, relaunch the auction or close it without sale.

= For bidders and providers =

* Clear status on every auction: leading, outbid, you won (with the payment link)…
* “My auctions” page with a shortcode, a block or a tab in the WooCommerce “My account” page.
* Follow an auction without bidding: it appears under “Following” in “My auctions”, and you get an email when it starts and shortly before it ends.
* Emails for every important moment: outbid, auction ending soon, you won, payment reminder, offer chosen… Each one can be turned off.

= Privacy =

* In public, bidders appear as “Bidder 1”, “Bidder 2”…, never with their names.
* Integrated with the WordPress personal data exporter and eraser. On erasure, bids are kept as anonymous amounts so the auction history stays correct.
* No IP addresses or extra personal data are stored.

= For developers =

* Templates can be overridden in your theme (`your-theme/bidflex/`).
* Actions and filters for bids, closing, payments and emails.
* REST API under `bidfx/v1`.

== Installation ==

1. Install and activate the plugin.
2. Go to **Bidflex → Settings** and choose the post types that can have auctions and the auction type.
3. Choose the payment method in the **Payments** tab.
4. Edit one of those posts and use the **Auctions** box to add an auction.
5. Show it in the post with the **Auctions** block or the `[bidflex_auctions]` shortcode. In block themes you can also add the block to the template of that post type, so every post shows its auctions.

Auctions are closed on time by WP-Cron. On low-traffic sites, set up a real server cron that calls `wp-cron.php` every few minutes.

== Frequently Asked Questions ==

= Do I need WooCommerce? =

No. Without WooCommerce you can use Stripe or the manual payment method. With WooCommerce, an order is created for the winner and its currency settings are used.

= Who can bid? =

By default, any logged-in user. You can restrict it to users with the Bidder or Provider role. Reverse auctions and open offers always require the Provider role.

= Can bidders see who else is bidding? =

No. Everyone sees the amounts and dates, with anonymous names (“Bidder 1”, “Bidder 2”…). Each user sees their own bids as “You”. In open offers, the amounts are sealed: providers only see their own offers.

= What happens if a winner does not pay? =

After the time to pay, the auction is marked as “Payment expired” and you receive an email. From the auction screen you can give a new deadline, relaunch the auction or close it without sale.

= Can I cancel a bid? =

An administrator can void a bid while the auction is active, for example if it was placed by mistake. The leading bid is recalculated.

= Where do I put the auction terms? =

Create a page with your terms and choose it in **Settings → General**. Bidders will have to accept it before bidding. The wording of the terms is your responsibility.

= How do I change the look? =

Copy the templates from `wp-content/plugins/bidflex/templates/` to `your-theme/bidflex/` and edit them. The styles use your theme colours and fonts where possible.

== External services ==

This plugin can connect to **Stripe** to take the payment of the winner of an auction. It is only used if you choose Stripe as the payment method and enter your Stripe keys in the settings. No data is sent to Stripe otherwise.

* **What is sent and when**: when the winner clicks “Pay now”, the plugin creates a Stripe Checkout Session on `api.stripe.com` with the amount, the currency, the name of the auctioned item, the auction ID, the return addresses of your site and the email of the winner. The winner is then redirected to the Stripe payment page (`checkout.stripe.com`). When the winner comes back, the plugin asks Stripe for the status of that session. Stripe also sends payment notifications (webhooks) to your site.
* Stripe Services Agreement: https://stripe.com/legal/ssa
* Stripe Privacy Policy: https://stripe.com/privacy

== Screenshots ==

1. A forward auction inside a post: current bid, countdown, bid form and anonymous bid history.
2. A Dutch auction: the price drops at regular intervals until someone accepts it.
3. Open offers from the provider's point of view: sealed offers with a comment.
4. Auction settings: post, type, dates and prices. Prices are locked once there are bids.
5. Choosing the winning offer in an open-offers auction.
6. “My auctions”: auctions in progress, won (with the payment link) and finished.
7. Settings: every email can be turned on or off.

== Changelog ==

= 0.3.0 =
* New: follow an auction. Logged-in visitors can follow an auction without bidding and find it under “Following” in “My auctions”.
* New: email to followers when a scheduled auction starts. Scheduled auctions now open at their exact start time.
* The “ends soon” email also reaches the people who follow the auction.
* The watch list is included in the personal data exporter and eraser.
* Uninstalling on a multisite network cleans every site, each according to its own settings.

= 0.2.0 =
* New: refunds. Refund a Stripe payment from the auction screen, or refund the WooCommerce order: the auction is marked as refunded and the winner receives an email. Manual payments can be marked as refunded.
* New: limit of bids per minute and person (Settings > Participation).
* Whoever publishes an auction, or the post it belongs to, can no longer bid in it.
* Fixed: currencies without decimals, such as the Japanese yen, were charged a hundred times too much with Stripe.
* The bid history is only read again when there is a new bid, so auctions with many visitors load the server less.
* If you use Stripe, add the event charge.refunded to your webhook, so that refunds made in the Stripe dashboard are also noted.

= 0.1.1 =
* Stripe: each payment counts only once, even if Stripe reports it twice (this could mark the rest of a deposit as paid).
* Stripe: opening the payment link again reuses the same payment page, so the winner cannot pay twice.
* Stripe: if a payment cannot be saved at that moment, Stripe is asked to report it again.
* New: payments that do not match the auction are listed in its screen and sent to the administration by email.

= 0.1.0 =
* First version: forward, reverse, open-offers and Dutch auctions; payment with WooCommerce, Stripe or manual; emails; “My auctions”; personal data exporter and eraser.

== Upgrade Notice ==

= 0.3.0 =
Adds a watch list and an email when a followed auction starts.

= 0.2.0 =
Fixes the amounts charged by Stripe in currencies without decimals and adds refunds. With Stripe, add the event charge.refunded to your webhook.

= 0.1.1 =
Important fixes for payments with Stripe. Please update if you use it.

= 0.1.0 =
First version.
