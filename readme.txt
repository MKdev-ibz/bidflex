=== Bidflex ===
Contributors: desarrollowebdigital
Tags: auction, reverse auction, dutch auction, bidding, woocommerce
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Forward, reverse and Dutch auctions on any post type.

== Description ==

Bidflex adds auctions to the post types you choose (products, services, rentals…).

* **Forward auction**: the highest bid when the time is over wins. Optional hidden reserve price.
* **Reverse auction**: providers make lower and lower offers and you choose the one you prefer.
* **Dutch auction**: the price drops at regular intervals and the first person who accepts it wins.

The free version lets you use one auction type at a time.

== Installation ==

1. Upload the plugin and activate it.
2. Go to Bidflex → Settings and choose the post types that can have auctions and the auction type.
3. Edit one of those posts and use the “Auctions” box to add an auction.

Auctions are closed on time by WP-Cron. On low-traffic sites, set up a real server cron that calls wp-cron.php every few minutes.

== Changelog ==

= 0.1.0 =
* Development version.
