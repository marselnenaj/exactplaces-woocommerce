<?php
/**
 * Plugin Name:       ExactPlaces Checkout Address Autocomplete (Powered by Tachyon)
 * Plugin URI:        https://exactplaces.com/docs#plugins-sdk
 * Description:       GDPR-friendly, zero-cookie address autocomplete and optional address validation for WooCommerce checkout powered by ExactPlaces (Tachyon MIT).
 * Version:           1.1.0
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            ExactPlaces (Marsel Nenaj)
 * Author URI:        https://exactplaces.com
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       tachyon-checkout
 * WC requires at least: 7.0
 * WC tested up to:   9.8
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('Tachyon_WC_Checkout')) {
    final class Tachyon_WC_Checkout {
        public const VERSION = '1.1.0';
        public const SETTINGS_TAB = 'tachyon_checkout';
        public const DEFAULT_ENDPOINT = 'https://eu-api.exactplaces.com';
        private const DEFAULT_ALLOWED_ENDPOINT_HOSTS = [
            'eu-api.exactplaces.com',
            'api.exactplaces.com',
        ];

        private const OPTION_ENDPOINT = 'tachyon_checkout_endpoint';
        private const OPTION_CUSTOM_ENDPOINT_SIG = 'tachyon_checkout_endpoint_sig';
        private const OPTION_PUBLISHABLE_KEY = 'tachyon_checkout_publishable_key';
        private const OPTION_SECRET_KEY = 'tachyon_checkout_secret_key';
        private const OPTION_ENABLE_BILLING = 'tachyon_checkout_enable_billing';
        private const OPTION_ENABLE_SHIPPING = 'tachyon_checkout_enable_shipping';
        private const OPTION_LIMIT = 'tachyon_checkout_limit';
        private const OPTION_DEBOUNCE_MS = 'tachyon_checkout_debounce_ms';
        private const OPTION_LANG = 'tachyon_checkout_lang';
        private const OPTION_VALIDATE_MODE = 'tachyon_checkout_validate_mode';

        private static ?self $instance = null;

        public static function instance(): self {
            if (self::$instance === null) {
                self::$instance = new self();
            }
            return self::$instance;
        }

        private function __construct() {
            add_action('before_woocommerce_init', [$this, 'declare_wc_compatibility']);
            add_action('plugins_loaded', [$this, 'boot']);
        }

        public function declare_wc_compatibility(): void {
            if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
                \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
                    'custom_order_tables',
                    __FILE__,
                    true
                );
            }
        }

        public function boot(): void {
            if (!class_exists('WooCommerce')) {
                return;
            }

            add_filter('plugin_action_links_' . plugin_basename(__FILE__), [$this, 'add_plugin_action_links']);
            add_filter('woocommerce_settings_tabs_array', [$this, 'add_settings_tab'], 50);
            add_action('woocommerce_settings_tabs_' . self::SETTINGS_TAB, [$this, 'render_settings_tab']);
            add_action('woocommerce_update_options_' . self::SETTINGS_TAB, [$this, 'save_settings_tab']);

            add_action('wp_enqueue_scripts', [$this, 'enqueue_checkout_assets']);
            add_action('woocommerce_after_checkout_validation', [$this, 'validate_checkout_address'], 20, 2);
        }

        /**
         * @param array<int, string> $links
         * @return array<int, string>
         */
        public function add_plugin_action_links(array $links): array {
            $settings_url = admin_url('admin.php?page=wc-settings&tab=' . self::SETTINGS_TAB);
            $settings_link = sprintf(
                '<a href="%s">%s</a>',
                esc_url($settings_url),
                esc_html__('Settings', 'tachyon-checkout')
            );
            array_unshift($links, $settings_link);
            return $links;
        }

        /**
         * @param array<string, string> $tabs
         * @return array<string, string>
         */
        public function add_settings_tab(array $tabs): array {
            $tabs[self::SETTINGS_TAB] = __('ExactPlaces Address', 'tachyon-checkout');
            return $tabs;
        }

        public function render_settings_tab(): void {
            if (!function_exists('woocommerce_admin_fields')) {
                return;
            }
            woocommerce_admin_fields($this->get_settings_fields());
        }

        public function save_settings_tab(): void {
            if (!function_exists('woocommerce_update_options')) {
                return;
            }
            if (!current_user_can('manage_woocommerce')) {
                return;
            }

            $can_manage_options = current_user_can('manage_options');
            $previous_endpoint = $this->sanitize_endpoint((string) get_option(self::OPTION_ENDPOINT, self::DEFAULT_ENDPOINT));
            $previous_pk = sanitize_text_field(trim((string) get_option(self::OPTION_PUBLISHABLE_KEY, '')));
            $previous_sk = sanitize_text_field(trim((string) get_option(self::OPTION_SECRET_KEY, '')));

            $fields_to_save = $this->get_settings_fields();
            if (!$can_manage_options) {
                // Shop Managers (manage_woocommerce without manage_options) must NOT modify OPTION_ENDPOINT.
                $fields_to_save = array_values(
                    array_filter(
                        $fields_to_save,
                        static fn(array $field): bool => ($field['id'] ?? '') !== self::OPTION_ENDPOINT
                    )
                );
            }

            woocommerce_update_options($fields_to_save);

            // Normalize and sanitize stored options strictly.
            $raw_endpoint = (string) get_option(self::OPTION_ENDPOINT, self::DEFAULT_ENDPOINT);
            $sanitized_endpoint = $this->sanitize_endpoint($raw_endpoint);
            if (!$can_manage_options) {
                $attempted_post_change = false;
                if (isset($_POST[self::OPTION_ENDPOINT])) {
                    $posted_raw = function_exists('wp_unslash')
                        ? (string) wp_unslash($_POST[self::OPTION_ENDPOINT])
                        : (string) $_POST[self::OPTION_ENDPOINT];
                    if ($this->sanitize_endpoint($posted_raw) !== $previous_endpoint) {
                        $attempted_post_change = true;
                    }
                }
                if ($sanitized_endpoint !== $previous_endpoint || $attempted_post_change) {
                    update_option(self::OPTION_ENDPOINT, $previous_endpoint);
                    if (class_exists('WC_Admin_Settings')) {
                        WC_Admin_Settings::add_error(
                            esc_html__(
                                'Only site administrators (manage_options) may modify the API Endpoint URL.',
                                'tachyon-checkout'
                            )
                        );
                    }
                } else {
                    // Shop Manager did not attempt to change the endpoint: preserve the
                    // administrator-configured endpoint (including custom self-hosted hosts).
                    update_option(self::OPTION_ENDPOINT, $previous_endpoint);
                }
            } else {
                $this->save_admin_endpoint($sanitized_endpoint, $previous_endpoint);
            }

            $raw_pk = (string) get_option(self::OPTION_PUBLISHABLE_KEY, '');
            $clean_pk = sanitize_text_field(trim($raw_pk));
            if (preg_match('/^(?:sk|tch)_/i', $clean_pk) === 1) {
                $fallback_pk = preg_match('/^(?:sk|tch)_/i', $previous_pk) === 1 ? '' : $previous_pk;
                update_option(self::OPTION_PUBLISHABLE_KEY, $fallback_pk);
                if (class_exists('WC_Admin_Settings')) {
                    WC_Admin_Settings::add_error(
                        esc_html__(
                            'Secret keys (sk_* / tch_*) cannot be used in the browser Publishable API Key field. Only publishable keys (pk_live_...) may be used in the browser.',
                            'tachyon-checkout'
                        )
                    );
                }
            } else {
                update_option(self::OPTION_PUBLISHABLE_KEY, $clean_pk);
            }

            $raw_sk = (string) get_option(self::OPTION_SECRET_KEY, '');
            $clean_sk = sanitize_text_field(trim($raw_sk));
            if ($clean_sk === '' && $previous_sk !== '') {
                // Preserve existing stored secret key when the masked password input is submitted empty.
                update_option(self::OPTION_SECRET_KEY, $previous_sk);
            } else {
                update_option(self::OPTION_SECRET_KEY, $clean_sk);
            }

            $limit = absint(get_option(self::OPTION_LIMIT, 5));
            update_option(self::OPTION_LIMIT, max(1, min(10, $limit ?: 5)));

            $debounce = absint(get_option(self::OPTION_DEBOUNCE_MS, 120));
            update_option(self::OPTION_DEBOUNCE_MS, max(50, min(1000, $debounce ?: 120)));

            $lang = sanitize_text_field((string) get_option(self::OPTION_LANG, ''));
            $lang = strtolower(substr(preg_replace('/[^a-zA-Z]/', '', $lang) ?? '', 0, 2));
            update_option(self::OPTION_LANG, $lang);

            $mode = sanitize_text_field((string) get_option(self::OPTION_VALIDATE_MODE, 'no'));
            if (!in_array($mode, ['no', 'block_not_found', 'require_house'], true)) {
                $mode = 'no';
            }
            update_option(self::OPTION_VALIDATE_MODE, $mode);
        }

        /**
         * @return array<int, array<string, mixed>>
         */
        private function get_settings_fields(): array {
            $site_origin = esc_attr($this->get_site_origin());
            $can_manage_options = current_user_can('manage_options');
            $has_stored_sk = sanitize_text_field(trim((string) get_option(self::OPTION_SECRET_KEY, ''))) !== '';

            $endpoint_field = [
                'title'       => __('API Endpoint URL', 'tachyon-checkout'),
                'id'          => self::OPTION_ENDPOINT,
                'type'        => 'url',
                'default'     => self::DEFAULT_ENDPOINT,
                'placeholder' => self::DEFAULT_ENDPOINT,
                'desc'        => esc_html__(
                    'Base URL of your ExactPlaces EU endpoint or self-hosted Tachyon gateway (without trailing slash). Only site administrators (manage_options) may modify this endpoint.',
                    'tachyon-checkout'
                ),
                'desc_tip'    => true,
                'css'         => 'min-width: 360px;',
            ];
            if (!$can_manage_options) {
                $endpoint_field['custom_attributes'] = [
                    'readonly' => 'readonly',
                    'disabled' => 'disabled',
                ];
            }

            return [
                [
                    'title' => __('ExactPlaces Checkout Address Autocomplete', 'tachyon-checkout'),
                    'type'  => 'title',
                    'desc'  => sprintf(
                        /* translators: %s: current shop origin URL */
                        esc_html__(
                            'Zero-cookie, EU-hosted address autocomplete and validation for WooCommerce checkout. Add your shop origin (%s) to the allowed origins list of your publishable key in the ExactPlaces Dashboard.',
                            'tachyon-checkout'
                        ),
                        '<code>' . $site_origin . '</code>'
                    ),
                    'id'    => 'tachyon_checkout_section_title',
                ],
                $endpoint_field,
                [
                    'title'       => __('Publishable API Key', 'tachyon-checkout'),
                    'id'          => self::OPTION_PUBLISHABLE_KEY,
                    'type'        => 'text',
                    'default'     => '',
                    'placeholder' => 'pk_live_...',
                    'desc'        => esc_html__(
                        'Browser-safe publishable key (pk_live_...) restricted to your storefront domain.',
                        'tachyon-checkout'
                    ),
                    'desc_tip'    => true,
                    'css'         => 'min-width: 360px;',
                ],
                [
                    'title'       => __('Enable for Billing Address', 'tachyon-checkout'),
                    'id'          => self::OPTION_ENABLE_BILLING,
                    'type'        => 'checkbox',
                    'default'     => 'yes',
                    'desc'        => esc_html__(
                        'Attach autocomplete to #billing_address_1, #billing_postcode, #billing_city, and #billing_country.',
                        'tachyon-checkout'
                    ),
                ],
                [
                    'title'       => __('Enable for Shipping Address', 'tachyon-checkout'),
                    'id'          => self::OPTION_ENABLE_SHIPPING,
                    'type'        => 'checkbox',
                    'default'     => 'yes',
                    'desc'        => esc_html__(
                        'Attach autocomplete to #shipping_address_1, #shipping_postcode, #shipping_city, and #shipping_country.',
                        'tachyon-checkout'
                    ),
                ],
                [
                    'title'             => __('Suggestion Limit', 'tachyon-checkout'),
                    'id'                => self::OPTION_LIMIT,
                    'type'              => 'number',
                    'default'           => '5',
                    'custom_attributes' => [
                        'min'  => '1',
                        'max'  => '10',
                        'step' => '1',
                    ],
                    'desc'              => esc_html__('Maximum suggestions shown in the dropdown (1-10).', 'tachyon-checkout'),
                    'desc_tip'          => true,
                ],
                [
                    'title'             => __('Debounce (ms)', 'tachyon-checkout'),
                    'id'                => self::OPTION_DEBOUNCE_MS,
                    'type'              => 'number',
                    'default'           => '120',
                    'custom_attributes' => [
                        'min'  => '50',
                        'max'  => '1000',
                        'step' => '10',
                    ],
                    'desc'              => esc_html__('Typing delay before sending a search request.', 'tachyon-checkout'),
                    'desc_tip'          => true,
                ],
                [
                    'title'       => __('Preferred Language', 'tachyon-checkout'),
                    'id'          => self::OPTION_LANG,
                    'type'        => 'text',
                    'default'     => '',
                    'placeholder' => 'de',
                    'desc'        => esc_html__(
                        'Optional 2-letter language code (de, en, fr, it). Leave empty to auto-detect from WordPress locale.',
                        'tachyon-checkout'
                    ),
                    'desc_tip'    => true,
                    'css'         => 'width: 80px;',
                ],
                [
                    'title'    => __('Checkout Address Validation', 'tachyon-checkout'),
                    'id'       => self::OPTION_VALIDATE_MODE,
                    'type'     => 'select',
                    'default'  => 'no',
                    'options'  => [
                        'no'              => __('Disabled (autocomplete only)', 'tachyon-checkout'),
                        'block_not_found' => __('Validate via POST /v1/validate - block unrecognized addresses', 'tachyon-checkout'),
                        'require_house'   => __('Validate via POST /v1/validate - require confirmed house number', 'tachyon-checkout'),
                    ],
                    'desc'     => esc_html__(
                        'Server-side address check before placing an order. Fails open if the API is temporarily unreachable so orders are never blocked by network issues.',
                        'tachyon-checkout'
                    ),
                    'desc_tip' => true,
                ],
                [
                    'title'             => __('Server Validation Key (Optional)', 'tachyon-checkout'),
                    'id'                => self::OPTION_SECRET_KEY,
                    'type'              => 'password',
                    'default'           => '',
                    'value'             => '',
                    'placeholder'       => $has_stored_sk ? '•••••••• (gespeichert)' : 'sk_live_...',
                    'desc'              => esc_html__(
                        'Optional secret key (sk_live_...) used for server-side POST /v1/validate calls. Leave empty to keep the currently stored key; enter a new key to replace it. If empty and none is stored, the publishable key is used with your storefront Origin header.',
                        'tachyon-checkout'
                    ),
                    'desc_tip'          => true,
                    'css'               => 'min-width: 360px;',
                    'custom_attributes' => [
                        'autocomplete' => 'new-password',
                    ],
                ],
                [
                    'type' => 'sectionend',
                    'id'   => 'tachyon_checkout_section_end',
                ],
            ];
        }

        public function enqueue_checkout_assets(): void {
            if (!function_exists('is_checkout') || !is_checkout()) {
                return;
            }
            if (function_exists('is_order_received_page') && is_order_received_page()) {
                return;
            }

            $enable_billing = get_option(self::OPTION_ENABLE_BILLING, 'yes') === 'yes';
            $enable_shipping = get_option(self::OPTION_ENABLE_SHIPPING, 'yes') === 'yes';
            if (!$enable_billing && !$enable_shipping) {
                return;
            }

            $publishable_key = sanitize_text_field(trim((string) get_option(self::OPTION_PUBLISHABLE_KEY, '')));
            if ($publishable_key === '' || preg_match('/^(?:sk|tch)_/i', $publishable_key) === 1) {
                return;
            }

            $endpoint = $this->get_endpoint();
            $script_url = esc_url_raw(plugins_url('assets/exactplaces-autocomplete.js', __FILE__));
            if ($script_url === '') {
                return;
            }

            wp_enqueue_script(
                'tachyon-autocomplete',
                $script_url,
                [],
                self::VERSION,
                true
            );

            $config = [
                'endpoint'       => $endpoint,
                'apiKey'         => $publishable_key,
                'enableBilling'  => $enable_billing,
                'enableShipping' => $enable_shipping,
                'limit'          => max(1, min(10, absint(get_option(self::OPTION_LIMIT, 5)) ?: 5)),
                'debounceMs'     => max(50, min(1000, absint(get_option(self::OPTION_DEBOUNCE_MS, 120)) ?: 120)),
                'lang'           => $this->resolve_language(),
            ];

            $inline_js = $this->build_inline_bootstrap_js($config);
            wp_add_inline_script('tachyon-autocomplete', $inline_js, 'after');
        }

        /**
         * @param array<string, mixed> $config
         */
        private function build_inline_bootstrap_js(array $config): string {
            $json_config = wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            if (!is_string($json_config)) {
                return '';
            }

            return <<<JS
(function () {
  var cfg = {$json_config};
  var bound = new WeakMap();

  function setNativeValue(el, value) {
    if (!el || value == null) return;
    var proto = el.tagName === 'SELECT'
      ? window.HTMLSelectElement && window.HTMLSelectElement.prototype
      : window.HTMLInputElement && window.HTMLInputElement.prototype;
    var desc = proto && Object.getOwnPropertyDescriptor(proto, 'value');
    if (desc && typeof desc.set === 'function') {
      desc.set.call(el, value);
    } else {
      el.value = value;
    }
    el.dispatchEvent(new Event('input', { bubbles: true }));
    el.dispatchEvent(new Event('change', { bubbles: true }));
  }

  function notifyWooCountry(countrySelector, isBlock) {
    var el = document.querySelector(countrySelector);
    if (!el) return;
    if (!isBlock && window.jQuery) {
      window.jQuery(el).trigger('change');
      window.jQuery(document.body).trigger('update_checkout');
    } else {
      el.dispatchEvent(new Event('change', { bubbles: true }));
    }
  }

  function bindTarget(selectors, isBlock) {
    var ac = window.ExactPlacesAutocomplete || window.TachyonAutocomplete;
    if (!ac || typeof ac.attach !== 'function') {
      return;
    }
    var inputEl = document.querySelector(selectors.input);
    if (!inputEl || bound.has(inputEl)) {
      return;
    }
    var instance = ac.attach({
      input: inputEl,
      endpoint: cfg.endpoint,
      apiKey: cfg.apiKey,
      postcode: selectors.postcode,
      city: selectors.city,
      country: selectors.country,
      limit: cfg.limit,
      debounceMs: cfg.debounceMs,
      lang: cfg.lang || undefined,
      onSelect: function (_feature, addr) {
        if (isBlock && addr) {
          var line = [addr.street, addr.housenumber].filter(Boolean).join(' ');
          if (line) setNativeValue(inputEl, line);
          if (addr.postcode) setNativeValue(document.querySelector(selectors.postcode), addr.postcode);
          if (addr.city) setNativeValue(document.querySelector(selectors.city), addr.city);
          if (addr.countrycode) {
            var cEl = document.querySelector(selectors.country);
            if (cEl && cEl.options) {
              for (var i = 0; i < cEl.options.length; i++) {
                if (String(cEl.options[i].value).toUpperCase() === String(addr.countrycode).toUpperCase()) {
                  setNativeValue(cEl, cEl.options[i].value);
                  break;
                }
              }
            }
          }
        }
        notifyWooCountry(selectors.country, isBlock);
      }
    });
    if (instance) {
      bound.set(inputEl, instance);
    }
  }

  function bindSection(prefix) {
    // Classic WooCommerce Checkout (#billing_address_1 / #shipping_address_1)
    bindTarget({
      input: '#' + prefix + '_address_1',
      postcode: '#' + prefix + '_postcode',
      city: '#' + prefix + '_city',
      country: '#' + prefix + '_country'
    }, false);
    // WooCommerce Block Checkout (#billing-address_1 / #shipping-address_1)
    bindTarget({
      input: '#' + prefix + '-address_1',
      postcode: '#' + prefix + '-postcode',
      city: '#' + prefix + '-city',
      country: '#' + prefix + '-country'
    }, true);
  }

  function bindAll() {
    if (cfg.enableBilling) {
      bindSection('billing');
    }
    if (cfg.enableShipping) {
      bindSection('shipping');
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bindAll);
  } else {
    bindAll();
  }

  if (window.jQuery) {
    window.jQuery(document.body).on('updated_checkout', bindAll);
  }

  // Observe late-mounted WooCommerce Block Checkout inputs (React hydration)
  if (typeof window.MutationObserver === 'function' && document.body) {
    var obs = new window.MutationObserver(function () {
      bindAll();
    });
    obs.observe(document.body, { childList: true, subtree: true });
    setTimeout(function () { obs.disconnect(); }, 15000);
  }
})();
JS;
        }

        /**
         * Optional server-side address verification via POST /v1/validate.
         *
         * @param array<string, mixed> $data
         * @param WP_Error             $errors
         */
        public function validate_checkout_address(array $data, $errors): void {
            $mode = sanitize_text_field((string) get_option(self::OPTION_VALIDATE_MODE, 'no'));
            if ($mode === 'no' || $mode === '') {
                return;
            }

            if ($errors instanceof WP_Error && $errors->has_errors()) {
                return;
            }

            $api_key = sanitize_text_field((string) get_option(self::OPTION_SECRET_KEY, ''));
            if ($api_key === '') {
                $api_key = sanitize_text_field((string) get_option(self::OPTION_PUBLISHABLE_KEY, ''));
            }
            if ($api_key === '') {
                return;
            }

            $use_shipping = !empty($data['ship_to_different_address']);
            $prefix = $use_shipping ? 'shipping' : 'billing';

            $address_1 = sanitize_text_field((string) ($data[$prefix . '_address_1'] ?? ''));
            $postcode = sanitize_text_field((string) ($data[$prefix . '_postcode'] ?? ''));
            $city = sanitize_text_field((string) ($data[$prefix . '_city'] ?? ''));
            $country = strtoupper(sanitize_text_field((string) ($data[$prefix . '_country'] ?? '')));

            if ($address_1 === '' || $city === '') {
                return;
            }

            $parsed = $this->split_street_and_housenumber($address_1);

            $payload = array_filter(
                [
                    'street'      => $parsed['street'],
                    'housenumber' => $parsed['housenumber'],
                    'postcode'    => $postcode,
                    'city'        => $city,
                    'countrycode' => $country,
                ],
                static fn($value): bool => $value !== ''
            );

            $endpoint = $this->get_endpoint();
            $response = wp_safe_remote_post(
                esc_url_raw($endpoint . '/v1/validate'),
                [
                    'timeout'     => 3,
                    'redirection' => 0,
                    'headers'     => [
                        'Content-Type'  => 'application/json; charset=utf-8',
                        'Accept'        => 'application/json',
                        'Authorization' => 'Bearer ' . $api_key,
                        'Origin'        => $this->get_site_origin(),
                    ],
                    'body'        => wp_json_encode($payload),
                ]
            );

            // Fail open on transport/timeout errors so checkout never breaks.
            if (is_wp_error($response)) {
                return;
            }

            $code = (int) wp_remote_retrieve_response_code($response);
            if ($code < 200 || $code >= 300) {
                return;
            }

            $body = json_decode((string) wp_remote_retrieve_body($response), true);
            if (!is_array($body)) {
                return;
            }

            $status = sanitize_text_field((string) ($body['status'] ?? $body['verdict'] ?? ''));
            if ($status === 'not_found') {
                $errors->add(
                    'tachyon_address_not_found',
                    esc_html__(
                        'We could not verify the entered delivery address. Please check street, house number, postal code, and city.',
                        'tachyon-checkout'
                    )
                );
                return;
            }

            if ($mode === 'require_house' && $status === 'street_only') {
                $errors->add(
                    'tachyon_housenumber_unverified',
                    esc_html__(
                        'The street was found, but the house number could not be confirmed. Please double-check your house number.',
                        'tachyon-checkout'
                    )
                );
            }
        }

        /**
         * Splits common European ("Mariahilfer Str 120a") and leading-number ("120 Main St") lines.
         *
         * @return array{street: string, housenumber: string}
         */
        private function split_street_and_housenumber(string $line): array {
            $trimmed = trim($line);
            if (strlen($trimmed) > 256) {
                $trimmed = function_exists('mb_substr')
                    ? trim(mb_substr($trimmed, 0, 256, 'UTF-8'))
                    : trim(substr($trimmed, 0, 256));
            }
            if (preg_match('/^(.+\S)\s+(\d+[a-zA-Z]?(?:[-\/]\d+[a-zA-Z]?)?)$/', $trimmed, $m) === 1) {
                return [
                    'street'      => trim($m[1]),
                    'housenumber' => trim($m[2]),
                ];
            }
            if (preg_match('/^(\d+[a-zA-Z]?)\s+(.+)$/', $trimmed, $m) === 1) {
                return [
                    'street'      => trim($m[2]),
                    'housenumber' => trim($m[1]),
                ];
            }
            return [
                'street'      => $trimmed,
                'housenumber' => '',
            ];
        }

        /**
         * @return array<int, string>
         */
        private function get_allowed_endpoint_hosts(): array {
            $hosts = self::DEFAULT_ALLOWED_ENDPOINT_HOSTS;
            if (function_exists('apply_filters')) {
                $filtered = apply_filters('tachyon_checkout_allowed_endpoint_hosts', $hosts);
                if (is_array($filtered)) {
                    $hosts = $filtered;
                }
            }
            $normalized = [];
            foreach ($hosts as $host) {
                if (!is_string($host)) {
                    continue;
                }
                $clean = strtolower(trim($host));
                if ($clean !== '') {
                    $normalized[] = $clean;
                }
            }
            return array_values(array_unique($normalized));
        }

        private function is_allowed_endpoint_host(string $endpoint): bool {
            $parsed = wp_parse_url($endpoint);
            if (!is_array($parsed) || empty($parsed['host'])) {
                return false;
            }
            $host = strtolower((string) $parsed['host']);
            return in_array($host, $this->get_allowed_endpoint_hosts(), true);
        }

        private function sign_custom_endpoint(string $endpoint): string {
            $salt = function_exists('wp_salt')
                ? (string) wp_salt('auth')
                : ((defined('AUTH_SALT') ? (string) AUTH_SALT : '') . (defined('NONCE_SALT') ? (string) NONCE_SALT : ''));
            if ($salt === '') {
                return '';
            }
            return hash_hmac('sha256', 'tachyon_checkout_endpoint|' . $endpoint, $salt);
        }

        private function is_verified_custom_endpoint(string $endpoint): bool {
            $expected = $this->sign_custom_endpoint($endpoint);
            if ($expected === '') {
                return false;
            }
            $stored = (string) get_option(self::OPTION_CUSTOM_ENDPOINT_SIG, '');
            return $stored !== '' && hash_equals($expected, $stored);
        }

        private function is_permitted_endpoint(string $endpoint): bool {
            return $this->is_allowed_endpoint_host($endpoint) || $this->is_verified_custom_endpoint($endpoint);
        }

        private function save_admin_endpoint(string $sanitized_endpoint, string $previous_endpoint): void {
            if ($this->is_allowed_endpoint_host($sanitized_endpoint)) {
                update_option(self::OPTION_ENDPOINT, $sanitized_endpoint);
                if (function_exists('delete_option')) {
                    delete_option(self::OPTION_CUSTOM_ENDPOINT_SIG);
                }
                return;
            }

            if (current_user_can('unfiltered_html')) {
                $sig = $this->sign_custom_endpoint($sanitized_endpoint);
                if ($sig !== '') {
                    update_option(self::OPTION_ENDPOINT, $sanitized_endpoint);
                    update_option(self::OPTION_CUSTOM_ENDPOINT_SIG, $sig);
                    return;
                }
            }

            $fallback = $this->is_permitted_endpoint($previous_endpoint)
                ? $previous_endpoint
                : self::DEFAULT_ENDPOINT;
            update_option(self::OPTION_ENDPOINT, $fallback);
            if ($this->is_allowed_endpoint_host($fallback) && function_exists('delete_option')) {
                delete_option(self::OPTION_CUSTOM_ENDPOINT_SIG);
            }
            if (class_exists('WC_Admin_Settings')) {
                WC_Admin_Settings::add_error(
                    esc_html__(
                        'Custom API endpoint hosts must be allowlisted via the tachyon_checkout_allowed_endpoint_hosts filter or configured by a user with unfiltered_html capability.',
                        'tachyon-checkout'
                    )
                );
            }
        }

        private function get_endpoint(): string {
            $raw = (string) get_option(self::OPTION_ENDPOINT, self::DEFAULT_ENDPOINT);
            $sanitized = $this->sanitize_endpoint($raw);
            if ($this->is_allowed_endpoint_host($sanitized) || $this->is_verified_custom_endpoint($sanitized)) {
                return $sanitized;
            }
            return self::DEFAULT_ENDPOINT;
        }

        private function sanitize_endpoint(string $raw): string {
            $trimmed = trim($raw);
            if ($trimmed === '' || str_contains($trimmed, '?') || str_contains($trimmed, '#')) {
                return self::DEFAULT_ENDPOINT;
            }
            $url = esc_url_raw($trimmed, ['https']);
            if ($url === '' || str_contains($url, '?') || str_contains($url, '#')) {
                return self::DEFAULT_ENDPOINT;
            }
            $parsed = wp_parse_url($url);
            if (!is_array($parsed)) {
                return self::DEFAULT_ENDPOINT;
            }
            $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
            $host = (string) ($parsed['host'] ?? '');
            if (
                $scheme !== 'https'
                || $host === ''
                || isset($parsed['user'])
                || isset($parsed['pass'])
                || isset($parsed['query'])
                || isset($parsed['fragment'])
            ) {
                return self::DEFAULT_ENDPOINT;
            }
            $rebuilt = 'https://' . $host;
            if (isset($parsed['port'])) {
                $port = (int) $parsed['port'];
                if ($port < 1 || $port > 65535) {
                    return self::DEFAULT_ENDPOINT;
                }
                $rebuilt .= ':' . $port;
            }
            $path = isset($parsed['path']) ? rtrim((string) $parsed['path'], '/') : '';
            if ($path !== '') {
                $rebuilt .= $path;
            }
            return $rebuilt;
        }

        private function get_site_origin(): string {
            $parsed = wp_parse_url(home_url());
            if (!is_array($parsed) || empty($parsed['scheme']) || empty($parsed['host'])) {
                return esc_url_raw(home_url());
            }
            $origin = $parsed['scheme'] . '://' . $parsed['host'];
            if (!empty($parsed['port'])) {
                $origin .= ':' . (int) $parsed['port'];
            }
            return $origin;
        }

        private function resolve_language(): string {
            $configured = sanitize_text_field((string) get_option(self::OPTION_LANG, ''));
            if ($configured !== '') {
                return strtolower(substr($configured, 0, 2));
            }
            $locale = function_exists('get_locale') ? (string) get_locale() : '';
            $lang = strtolower(substr($locale, 0, 2));
            if (in_array($lang, ['de', 'en', 'fr', 'es', 'it', 'nl'], true)) {
                return $lang;
            }
            return '';
        }
    }

    Tachyon_WC_Checkout::instance();
}
