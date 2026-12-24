=== ExactPlaces Checkout Address ===
Contributors: marselnenaj
Tags: woocommerce, checkout, address autocomplete, address validation, gdpr
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
WC requires at least: 7.0
WC tested up to: 9.8
Stable tag: 1.1.3
License: MIT
License URI: https://opensource.org/licenses/MIT

Fast, zero-cookie, EU-hosted address autocomplete and optional address validation for WooCommerce checkout powered by ExactPlaces (Tachyon MIT).

== Description ==

ExactPlaces Checkout Address Autocomplete adds fast, typo-tolerant address suggestions directly to your WooCommerce billing and shipping checkout fields without Google Places pricing or third-party tracking cookies.

Key features:

* **Zero cookies and zero tracking:** No cookies, no user profiling, and 0 bytes of query or IP logs on the EU-hosted ExactPlaces gateway (IONOS SE, Germany).
* **Checkout-only local script loading:** Bundles the lightweight, readable `assets/exactplaces-autocomplete.js` client locally inside the plugin (zero remote JS files) and loads it strictly on the WooCommerce checkout page (`is_checkout()`), keeping all other storefront pages untouched.
* **Automatic WooCommerce binding (Classic & Block Checkout):** Automatically populates `#billing_address_1`, `#billing_postcode`, `#billing_city`, `#billing_country` (Classic Checkout) as well as `#shipping-address_1` / `#billing-address_1` (WooCommerce 8.3+ Block Checkout with React native value setters), and triggers WooCommerce checkout recalculation for shipping rates and tax.
* **Clean uninstall:** Includes `uninstall.php` to remove all plugin options cleanly when uninstalled.
* **Official house-number coverage (277M+ house numbers):** Built on OpenStreetMap Planet (220 countries, ODbL 1.0) plus 7 directly integrated official EU open address registers: Austria (AT BEV), Belgium (BE BOSA BeST), Switzerland (CH swisstopo/GWR), Czechia (CZ CUZK RUIAN), Germany (8 Open-Data states), France (FR BAN), and Luxembourg (LU ACT).
* **Optional server-side validation:** Verify delivery addresses before order submission via `POST /v1/validate`, with fail-open behavior so transient network outages never block customer orders.
* **HPOS compatible:** Declares compatibility with WooCommerce High-Performance Order Storage.

== Installation ==

1. Download `exactplaces-woocommerce-checkout.zip` from `https://exactplaces.com/downloads/exactplaces-woocommerce-checkout.zip` and install it via **Plugins -> Add New -> Upload Plugin**.
2. Activate the plugin in WordPress.
3. Navigate to **WooCommerce -> Settings -> ExactPlaces Address**.
4. Enter your **API Endpoint URL** (default: `https://eu-api.exactplaces.com`) and your domain-restricted **Publishable API Key** (`pk_live_...`).
5. Ensure your shop's origin (for example `https://shop.example.com`) is listed in your publishable key's Allowed Origins in the ExactPlaces Dashboard (`https://exactplaces.com/dashboard`).
6. Choose whether to enable Billing autocomplete, Shipping autocomplete, and optional `POST /v1/validate` checkout validation, then click **Save changes**.

== External services ==

This plugin connects to the ExactPlaces EU Geo API (`https://eu-api.exactplaces.com`, operated by Marsel Nenaj / nenaj.at, Vienna, Austria) or an administrator-configured HTTPS endpoint to provide real-time checkout address autocomplete and optional address deliverability validation.

* **When data is sent:**
  1. When a shopper types an address into the WooCommerce checkout billing or shipping street field, the bundled local script sends the typed query text, language code, and a random per-session numeric token via HTTPS `GET /v1/api` (`credentials: 'omit'`, zero cookies).
  2. If optional server-side Checkout Address Validation is enabled in settings, WordPress sends the entered street, house number, postcode, city, and country code via HTTPS `POST /v1/validate` during checkout submission.
* **Privacy & Terms:** ExactPlaces operates 100% EU-hosted servers in Germany with zero query logging and zero tracking cookies.
  * Terms of Service: https://exactplaces.com/legal#terms
  * Privacy Policy & Art. 28 GDPR DPA: https://exactplaces.com/legal#privacy

== Frequently Asked Questions ==

= Does this plugin set any cookies or track shoppers? =

No. The autocomplete script uses `credentials: 'omit'`, sets no cookies, uses no localStorage tracking identifiers, and ExactPlaces stores 0 bytes of query logs or IP addresses.

= Which external service does this plugin connect to? =

The autocomplete JavaScript (`assets/exactplaces-autocomplete.js`) is bundled locally inside this plugin. When enabled on the WooCommerce checkout page, the shopper's browser sends address search queries to `{endpoint}/v1/api` (default endpoint: `https://eu-api.exactplaces.com`). If Checkout Address Validation is enabled in settings, the WordPress server sends the entered shipping or billing address to `{endpoint}/v1/validate` during checkout submission. You can point the API Endpoint URL to your own self-hosted Tachyon instance at any time.

= Does it work with Select2 / SelectWoo country dropdowns? =

Yes. After selecting an address suggestion, the plugin sets the country value, dispatches `change` on the country field, and triggers WooCommerce's `update_checkout` event so shipping zones and VAT recalculate automatically.

= What happens if the Tachyon API is temporarily unreachable during validation? =

The checkout validation hook uses a 3-second timeout and fails open on network or 5xx errors, so legitimate customers are never blocked from completing an order.

= Can I store geocoded addresses permanently in WooCommerce orders? =

Yes. Unlike Google Places API terms, OpenStreetMap (ODbL 1.0) and open government registers allow permanent storage of customer delivery addresses in your store database with standard attribution.

== Screenshots ==

1. WooCommerce -> Settings -> Tachyon Address configuration screen.
2. Live checkout address autocomplete dropdown on the WooCommerce billing form.

== Changelog ==

= 1.1.3 =
* Scoped `uninstall.php` inside an anonymous closure (zero global variables, 0 Plugin Check warnings).

= 1.1.2 =
* Resolved all remaining WordPress Plugin Check warnings (direct `wp_unslash()` and prefixed globals in `uninstall.php`).

= 1.1.1 =
* Extracted WooCommerce checkout bootstrap into bundled `assets/exactplaces-wc-bootstrap.js` (removed heredoc syntax).
* Aligned plugin text domain to `exactplaces-checkout-address`.
* Tested up to WordPress 7.2.

= 1.1.0 =
* Bundled readable `assets/exactplaces-autocomplete.js` locally inside the plugin (WordPress.org Guideline #8 compliant, zero remote script loading).
* Added full External Services disclosure with Terms of Service and Privacy Policy links in `readme.txt`.
* Tested up to WordPress 6.8 and WooCommerce 9.8.

= 1.0.0 =
* Initial release.
* WooCommerce Settings tab for endpoint, publishable key, billing/shipping toggles, debounce, limit, language, and optional `POST /v1/validate` checkout validation.
* Checkout-only script enqueue (`is_checkout()`), SelectWoo country updates, and HPOS compatibility.

== Upgrade Notice ==

= 1.0.0 =
Initial release of Tachyon Checkout Address Autocomplete.
