=== JezPress Woo Custom Fees ===
Contributors: jezweb
Tags: woocommerce, customs, import fees, tariffs, duties
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 8.1
Requires Plugins: woocommerce
WC requires at least: 8.0
WC tested up to: 11.3
Stable tag: 1.0.0
License: GPL-2.0+
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds customs and import fees to WooCommerce orders based on destination country, product origin, category and HS code.

== Description ==

JezPress Woo Custom Fees adds customs and import fees to WooCommerce carts and orders, calculated per product from the shipping destination, the product's country of origin, its category and its HS code. Customers see the landed cost at checkout instead of a surprise bill on delivery.

It is a drop-in replacement for Customs Fees for WooCommerce: on activation it copies that plugin's settings, rules and product data and switches it off, and the fee line keeps the same name, so the store and its integrations carry on unchanged.

= Features =

* **Rule engine** - rules by origin and destination country ("Any" and "EU Countries" included), for all products, product categories, HS code patterns, or category and HS code together.
* **Percentage or flat fees** - a percentage of the customs value, or a flat amount per matching cart line.
* **Customs valuation** - FOB (product value), CIF (adds a proportional share of shipping) or CIF + Insurance, globally or per rule.
* **Compound fees** - a rule can include other rules' fees in its base, for taxes charged on duty.
* **Stacking control** - Stack, Override or Exclusive, with priorities.
* **Presets** - ready-made rules for common trade routes, added to or replacing your rules in one click.
* **Product data** - Country of Origin and HS code on simple and variable products (variations inherit from the parent), in Quick Edit, Bulk Edit and CSV import and export.
* **Clear breakdown** - one "Customs & Import Fees" line with a per-rule breakdown in the cart, checkout, order screen, thank-you page, My Account and emails.
* **Classic and block checkout**, and HPOS.

= Switching from Customs Fees for WooCommerce =

* Activation copies the old plugin's global settings, rules, notice dismissals, and every product's HS code and country of origin, then deactivates the old plugin. Its data is left in place, so you can switch back.
* Orders placed before the switch keep their customs breakdown.
* The settings stay where they were: WooCommerce > Settings > Tax > Customs & Import Fees.
* If both plugins are active at once, this one pauses so the fee is never charged twice, and offers a one-click switch.

= Requirements =

* WordPress 6.0 or higher
* WooCommerce 8.0 or higher
* PHP 8.1 or higher
* A JezPress licence key for automatic updates (the plugin works without one)

= JezPress Manager Integration =

This plugin integrates with [JezPress Manager](https://github.com/JezwebTeam/jezpress-manager) for centralized license management and automatic updates.

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/jezpress-woo-custom-fees` directory, or install the plugin through the WordPress plugins screen.
2. Activate the plugin through the 'Plugins' screen in WordPress. If Customs Fees for WooCommerce is active, its data is imported and it is deactivated.
3. Configure rules under WooCommerce > Settings > Tax > Customs & Import Fees.
4. Give your products a Country of Origin (and an HS code if your rules use them) on the product's Inventory tab.
5. Enter your licence key under JezPress Manager > Woo Custom Fees > License (or WooCommerce > Custom Fees > License without the Manager) to receive updates.

== Frequently Asked Questions ==

= How are customs fees calculated? =

Each shipped product in the cart is matched against the rules by its country of origin, the shipping destination, its categories and its HS code. Each matching rule charges its percentage of the product's customs value, or its flat amount. Matching fees are added together as one "Customs & Import Fees" line with a breakdown.

= Which products are skipped? =

Virtual products and products that do not need shipping. A product with no Country of Origin uses the Default Product Origin setting.

= Does it work with the block checkout? =

Yes. The fee is added through WooCommerce's cart fee API, which the Cart and Checkout blocks use too.

= I used Customs Fees for WooCommerce. Will anything change? =

No. Activate this plugin and it imports everything and deactivates the old one. The fee name, the settings location and the breakdown on past orders stay the same. The overview page (JezPress Manager > Woo Custom Fees) shows what was imported.

= Where do I get a license key? =

License keys are provided when you purchase the plugin from JezPress. Contact jez@jezweb.net if you need assistance.

== Screenshots ==

1. Rules and settings under WooCommerce > Settings > Tax > Customs & Import Fees.
2. The fee breakdown in the cart.

== Changelog ==

= 1.0.0 =
* Initial release.
* Customs and import fee rules by origin, destination, category and HS code, with FOB, CIF and CIF + Insurance valuation, compound fees, stacking modes and presets.
* Country of Origin and HS code on products and variations, with Quick Edit, Bulk Edit and CSV support.
* Fee breakdown in the cart, checkout, orders and emails, for classic and block checkout.
* One-step switch from Customs Fees for WooCommerce: settings, rules and product data imported on activation.
* Code snippets that use the old plugin's cfwc_ filters keep working, and orders placed before the switch keep their fee breakdown.

== Upgrade Notice ==

= 1.0.0 =
Initial release. Replaces Customs Fees for WooCommerce and imports its data on activation.
