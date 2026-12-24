/**
 * ExactPlaces WooCommerce Checkout Bootstrap (Classic & Block Checkout)
 * License: MIT
 */
(function () {
  "use strict";

  var cfg = window.exactplacesWcConfig;
  if (!cfg || !cfg.endpoint || !cfg.apiKey) {
    return;
  }

  var bound = new WeakMap();

  function setNativeValue(el, value) {
    if (!el || value == null) {
      return;
    }
    var proto =
      el.tagName === "SELECT"
        ? window.HTMLSelectElement && window.HTMLSelectElement.prototype
        : window.HTMLInputElement && window.HTMLInputElement.prototype;
    var desc = proto && Object.getOwnPropertyDescriptor(proto, "value");
    if (desc && typeof desc.set === "function") {
      desc.set.call(el, value);
    } else {
      el.value = value;
    }
    el.dispatchEvent(new Event("input", { bubbles: true }));
    el.dispatchEvent(new Event("change", { bubbles: true }));
  }

  function notifyWooCountry(countrySelector, isBlock) {
    var el = document.querySelector(countrySelector);
    if (!el) {
      return;
    }
    if (!isBlock && window.jQuery) {
      window.jQuery(el).trigger("change");
      window.jQuery(document.body).trigger("update_checkout");
    } else {
      el.dispatchEvent(new Event("change", { bubbles: true }));
    }
  }

  function bindTarget(selectors, isBlock) {
    var ac = window.ExactPlacesAutocomplete || window.TachyonAutocomplete;
    if (!ac || typeof ac.attach !== "function") {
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
          var line = [addr.street, addr.housenumber].filter(Boolean).join(" ");
          if (line) {
            setNativeValue(inputEl, line);
          }
          if (addr.postcode) {
            setNativeValue(document.querySelector(selectors.postcode), addr.postcode);
          }
          if (addr.city) {
            setNativeValue(document.querySelector(selectors.city), addr.city);
          }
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
    bindTarget(
      {
        input: "#" + prefix + "_address_1",
        postcode: "#" + prefix + "_postcode",
        city: "#" + prefix + "_city",
        country: "#" + prefix + "_country"
      },
      false
    );
    bindTarget(
      {
        input: "#" + prefix + "-address_1",
        postcode: "#" + prefix + "-postcode",
        city: "#" + prefix + "-city",
        country: "#" + prefix + "-country"
      },
      true
    );
  }

  function bindAll() {
    if (cfg.enableBilling) {
      bindSection("billing");
    }
    if (cfg.enableShipping) {
      bindSection("shipping");
    }
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", bindAll);
  } else {
    bindAll();
  }

  if (window.jQuery) {
    window.jQuery(document.body).on("updated_checkout", bindAll);
  }

  if (typeof window.MutationObserver === "function" && document.body) {
    var obs = new window.MutationObserver(function () {
      bindAll();
    });
    obs.observe(document.body, { childList: true, subtree: true });
    setTimeout(function () {
      obs.disconnect();
    }, 15000);
  }
})();
