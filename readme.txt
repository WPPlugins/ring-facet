=== Ring Facet ===
Contributors: akshaydhanani
Tags: woocommerce, ring builder, jewelry, product configurator
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Add a Ring Facet ring or earring builder to a WooCommerce storefront and sell configured designs through the native cart.

== Description ==

This plugin connects WooCommerce to the Ring Facet service. A Ring Facet account and an active plan are required to publish a builder. Plan details are at https://ringfacet.com/pricing.

The storefront embed displays the builder and adds a completed design to a WooCommerce product. This plugin sends the design and store hostname to Ring Facet to verify its price, currency and order details. It sets the cart line price, displays verified options, and records the design on the order item. If verification fails, checkout is blocked for that cart.

The plugin communicates with https://ringfacet.com/api/ring-embed/ when WooCommerce calculates cart totals. The request includes the selected design, which may contain free-text engraving, and the site's hostname. Ring Facet returns the calculated amount, currency and order details. See https://ringfacet.com/privacy and https://ringfacet.com/terms.

By default, the shopper's own design is the picture on the cart line, at checkout, on the order and in order emails. The builder saves a picture of the design to Ring Facet, which keeps it at a https://ringfacet.com/api/ address for 30 days. When the order is placed, the plugin downloads that picture from Ring Facet into the store's Media Library, so the order keeps its own copy. The picture shows only the design, never the shopper. To use the product's own photo instead, turn off Design picture under WooCommerce > Ring Facet.

== Installation ==

1. Install and activate WooCommerce.
2. Install and activate this plugin.
3. Create a published simple product for configured designs. Leave its price empty.
4. In your Ring Facet dashboard, configure a builder, set its allowed domain to your store hostname, and set its currency to your WooCommerce store currency.
5. In the builder's Embed code panel, choose WooCommerce and enter the product ID.
6. In WordPress admin, open WooCommerce > Ring Facet and bind that Product ID to the Builder ID shown in the Ring Facet dashboard. Binding clears any stored product price. With the plugin inactive, WooCommerce cannot sell an unpriced product.
7. Paste the generated embed on the page where shoppers will build a design.
8. Place a test order and confirm that the cart price, currency, and order item details are correct.

After a design is added, the embed opens your WooCommerce cart page, including when WordPress is installed in a subfolder or the cart page has another address. To send shoppers elsewhere, set data-redirect on the embed script, or set it to none to keep them on the page.

== Frequently Asked Questions ==

= Does the plugin set the price from the browser? =

No. The plugin requests a price from Ring Facet on the server. The price and currency must be verified before checkout.

= Do I need to edit this plugin when I change prices? =

No. Pricing rules are managed in your Ring Facet dashboard.

= Can I show the product photo instead of the shopper's design? =

Yes. Under WooCommerce > Ring Facet, turn off Design picture. Cart lines and orders then use the product's own photo.

= Why is there no picture in my order emails? =

The plugin replaces the product picture wherever WooCommerce shows one. WooCommerce shows item pictures in emails when its email improvements are turned on.

= I installed "Ring Facet for WooCommerce" from the dashboard before. How do I move to this plugin? =

Install and activate Ring Facet, then deactivate and delete Ring Facet for WooCommerce (or remove its code snippet). Ring Facet stays inactive and shows a notice until the older copy is gone. Your product bindings and settings carry over.

= Can I use the builder without add-to-cart? =

Yes. The website embed can be used in quote mode without this plugin.

== Upgrade Notice ==

= 1.2.0 =
Ring Facet replaces Ring Facet for WooCommerce. Deactivate and delete the older plugin after activating this one.

== Changelog ==

= 1.2.1 =

* Sanitize and validate ring and earring selections before storing them or requesting a price.
* Prefix the quote cache with the plugin name.

= 1.2.0 =

* Renamed from Ring Facet for WooCommerce to Ring Facet (folder ring-facet). Product bindings and settings carry over; the older plugin must be deactivated and deleted.
* Show the shopper's own design as the picture in the cart, at checkout (classic and blocks), on the order and in order emails. The picture is copied into the Media Library when the order is placed. On by default; can be turned off under WooCommerce > Ring Facet.
* Hide the plugin's internal design fields from the order screen.
* Declare compatibility with WooCommerce order tables (HPOS) and the Cart and Checkout blocks.
* Require a store-manager binding between each WooCommerce product and its Ring Facet Builder ID.
* Block cart additions that do not match the binding.
* Clear the bound product's stored price and make it purchasable only while the plugin is active.
* Use server-verified cart and order details instead of shopper-submitted labels.

= 1.1.1 =

* Refuse a cart price when the Ring Facet currency differs from the WooCommerce store currency.
* Reject malformed or non-positive price responses.
