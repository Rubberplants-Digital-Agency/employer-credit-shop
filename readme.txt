=== Employer Credit Shop ===
Contributors: rubberplants
Tags: woocommerce, gift shop, employee gifts, credits, invitations
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.25.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A WooCommerce shop where employers give employees a one-time credit to spend on a selection of products.

== Description ==

Employer Credit Shop turns a WooCommerce store into invitation-only gift shops. Each shop belongs to one employer: it has its own products, credit balance, logo, colour and schedule. Employees receive a personal invite link, spend their credit and check out without paying.

* Shops with an employer name, logo, welcome text, primary colour and a go-live and go-offline date.
* Invitations by email address, with resend, revoke and reset. Each employee gets the shop's credit balance (3 credits = €1).
* Sign-in through the invite link and a one-time email verification link, with no password.
* A shop page with filters, sorting, a cart drawer and a running credit balance. Checkout uses a credit payment gateway and only allows an order that spends the balance.
* Leftover credit can be donated to one of the shop's charity products.
* Home delivery and pickup locations per shop.
* PDF picking slips, order slips and an order overview per shop, made with Dompdf.
* Closing a shop deletes its shopper accounts and keeps the orders.
* A product import page that starts and follows a WP All Import Pro run.

It requires WooCommerce and Advanced Custom Fields PRO. The product import page also needs WP All Import Pro.

== Installation ==

1. Download `employer-credit-shop.zip` from the latest release (https://github.com/Rubberplants-Digital-Agency/employer-credit-shop/releases/latest).
2. Upload it under Plugins → Add New → Upload Plugin and activate it.
3. Create a shop under **Credit Shops → Add New**, set its credit balance and products, and invite employees.

Updates come from the GitHub releases and show under Dashboard → Updates like any other plugin's, auto-updates included. Install only from the `employer-credit-shop.zip` release asset, so the plugin sits in a folder named `employer-credit-shop`: GitHub's "Source code" zips unpack to another folder name (such as `employer-credit-shop-main`) and do not get updates.

== Changelog ==

= 1.25.2 =
* The quantity on order slips and picking slips is now shown right after the product name.

= 1.25.1 =
* First release from the public repository. Same code as 1.25.0.

= 1.25.0 =
* Updates now come from this plugin's GitHub releases.
* Licensed GPL-2.0-or-later. The bundled libraries now ship with their license files.
* An invite can only be used for one order, also when two checkouts run at the same time.
* Invite links only log in shopper accounts; other accounts are asked to log in.
* Shops have their own permissions, so only people allowed to manage a shop can change it or its invites.
* Updates are checked more strictly before they install.
* The admin "New order" email shows credits for every amount of a credit order.
* A cart only takes products from its own shop, also when it is empty.

= 1.24.0 =
* The home delivery address is shown on every order slip.

= 1.23.0 =
* Products set to draft show in the product import's Deleted column.

= 1.22.2 =
* The picking slip no longer merges deleted products into one row.
