/**
 * ExactPlaces Checkout Address Autocomplete (Bundled Local Client)
 * Zero-dependency, zero-cookie WAI-ARIA combobox client for ExactPlaces v2.
 * License: MIT (https://opensource.org/licenses/MIT)
 */
(function (win, doc) {
  "use strict";

  var DEFAULT_BASE_URL = "https://eu-api.exactplaces.com";
  var CLASS_PREFIX = "ep-ac-";
  var FIELD_ATTRS = [
    "data-street",
    "data-housenumber",
    "data-postcode",
    "data-city",
    "data-country",
    "data-lat",
    "data-lon"
  ];
  var stylesInjected = false;

  function createEl(tag, classSuffix, text) {
    var el = doc.createElement(tag);
    if (classSuffix) {
      el.className = CLASS_PREFIX + classSuffix;
    }
    if (text) {
      el.textContent = text;
    }
    return el;
  }

  function queryTarget(selectorOrEl, root) {
    if (!selectorOrEl) {
      return null;
    }
    if (selectorOrEl.nodeType) {
      return selectorOrEl;
    }
    return (root || doc).querySelector(selectorOrEl);
  }

  function formatStreetLine(props) {
    if (props && props.street) {
      return props.housenumber ? props.street + " " + props.housenumber : props.street;
    }
    return (props && props.name) || "";
  }

  function sanitizeEndpoint(rawUrl) {
    try {
      var parsed = new URL(rawUrl, win.location ? win.location.href : DEFAULT_BASE_URL);
      var clean = parsed.origin + parsed.pathname;
      if (
        parsed.href === clean &&
        /^https:|^http:\/\/(localhost|127\.0\.0\.1|\[::1\])[:/]/.test(clean)
      ) {
        return clean.replace(/\/+$/, "");
      }
    } catch (_err) {
      return "";
    }
    return "";
  }

  function dispatchCustom(el, eventName, detail) {
    var EventCtor = win.CustomEvent || Event;
    el.dispatchEvent(new EventCtor(eventName, { bubbles: true, detail: detail }));
  }

  function setInputValue(target, value) {
    if (!target) {
      return;
    }
    var normalized = String(value == null ? "" : value);
    if (target.options) {
      var opts = Array.prototype.slice.call(target.options);
      for (var i = 0; i < opts.length; i++) {
        if (
          opts[i].value.toLowerCase() === normalized.toLowerCase() ||
          opts[i].text.toLowerCase() === normalized.toLowerCase()
        ) {
          target.selectedIndex = i;
          break;
        }
      }
    } else {
      try {
        var proto = Object.getPrototypeOf(target);
        var desc = Object.getOwnPropertyDescriptor(proto, "value");
        if (desc && typeof desc.set === "function") {
          desc.set.call(target, normalized);
        } else {
          target.value = normalized;
        }
      } catch (_err) {
        target.value = normalized;
      }
    }
    dispatchCustom(target, "input");
    dispatchCustom(target, "change");
  }

  function createExternalLink(href, label) {
    var a = createEl("a", "", label);
    a.href = href;
    a.target = "_blank";
    a.rel = "noopener noreferrer";
    return a;
  }

  function injectStyles(nonce) {
    if (stylesInjected) {
      return;
    }
    stylesInjected = true;
    var css =
      "." + CLASS_PREFIX + "list{position:fixed;z-index:99999;background:#fff;border:1px solid #d1d5db;border-radius:6px;box-shadow:0 8px 24px rgba(0,0,0,.12);margin:2px 0 0;padding:0;list-style:none;max-height:300px;overflow-y:auto;font-family:inherit}" +
      "." + CLASS_PREFIX + "list>*{padding:8px 10px}" +
      "." + CLASS_PREFIX + "opt{cursor:pointer;display:grid;gap:2px}" +
      "." + CLASS_PREFIX + "opt[aria-selected='true']{background:#f3f4f6}" +
      "." + CLASS_PREFIX + "sub,." + CLASS_PREFIX + "foot{font-size:85%;color:#6b7280}" +
      "." + CLASS_PREFIX + "foot{border-top:1px solid #f3f4f6}";
    try {
      var sheet = new win.CSSStyleSheet();
      sheet.replaceSync(css);
      doc.adoptedStyleSheets = doc.adoptedStyleSheets.concat([sheet]);
    } catch (_err) {
      var styleEl = createEl("style", "", css);
      if (nonce) {
        styleEl.nonce = nonce;
      }
      doc.head.appendChild(styleEl);
    }
  }

  function attach(configOrInput, extraOpts) {
    var inputEl = queryTarget(
      configOrInput && configOrInput.input ? configOrInput.input : configOrInput
    );
    if (!inputEl) {
      return null;
    }

    var opts = Object.assign(
      {},
      inputEl.dataset || {},
      extraOpts || (configOrInput && configOrInput.input ? configOrInput : {})
    );
    var apiKey = String(opts.token || opts.apiKey || opts.key || opts.tachyonKey || "").trim();
    var endpoint = sanitizeEndpoint(opts.endpoint || opts.baseUrl || DEFAULT_BASE_URL);

    if (/^(?:sk|tch)_/i.test(apiKey)) {
      win.console && win.console.error("[exactplaces] Secret API keys (sk_*/tch_*) are blocked in browser.");
      return { close: function () {}, destroy: function () {} };
    }
    if (!endpoint) {
      win.console && win.console.error("[exactplaces] Endpoint URL must use HTTPS.");
      return { close: function () {}, destroy: function () {} };
    }

    injectStyles(opts.nonce || "");

    var listbox = createEl("ul", "list");
    listbox.setAttribute("role", "listbox");
    listbox.hidden = true;
    doc.body.appendChild(listbox);

    inputEl.setAttribute("role", "combobox");
    inputEl.setAttribute("aria-expanded", "false");
    inputEl.autocomplete = "off";

    var features = [];
    var activeIndex = -1;
    var debounceTimer = null;
    var suppressInput = false;
    var sessionToken = 0;
    var abortController = null;

    function reposition() {
      var rect = inputEl.getBoundingClientRect();
      listbox.style.left = rect.left + "px";
      listbox.style.top = rect.bottom + "px";
      listbox.style.width = rect.width + "px";
    }

    function closeList() {
      listbox.hidden = true;
      listbox.textContent = "";
      features = [];
      activeIndex = -1;
      inputEl.setAttribute("aria-expanded", "false");
    }

    function highlight(index) {
      activeIndex = index;
      for (var i = 0; i < features.length; i++) {
        if (listbox.children[i]) {
          listbox.children[i].setAttribute("aria-selected", i === activeIndex ? "true" : "false");
        }
      }
    }

    function selectFeature(feature) {
      var props = (feature && feature.properties) || {};
      var coords = (feature && feature.geometry && feature.geometry.coordinates) || [];
      var countryCode = props.countrycode || "";
      var parsed = {
        lat: coords[1],
        lon: coords[0],
        countrycode: countryCode,
        street: props.street || props.name || "",
        housenumber: props.housenumber || "",
        postcode: props.postcode || "",
        city: props.city || props.state || "",
        country: props.country || countryCode
      };

      var targets = FIELD_ATTRS.map(function (attr, idx) {
        var key = attr.slice(5);
        var sel = opts[key] || (idx === 2 ? opts.zip : null);
        var el = queryTarget(sel) || queryTarget("[" + attr + "]", inputEl.form || doc);
        return el && el !== inputEl ? el : null;
      });

      var streetValue = targets[1] ? parsed.street : formatStreetLine(props);
      suppressInput = true;
      if (targets[0]) {
        setInputValue(targets[0], streetValue);
        setInputValue(inputEl, formatStreetLine(props));
      } else {
        setInputValue(inputEl, streetValue);
      }

      for (var i = 1; i < targets.length; i++) {
        if (!targets[i]) {
          continue;
        }
        var fieldKey = FIELD_ATTRS[i].slice(5);
        var fieldVal = i === 4 && targets[i].options ? countryCode || parsed.country : parsed[fieldKey];
        setInputValue(targets[i], fieldVal);
      }

      suppressInput = false;
      sessionToken = 0;
      closeList();
      if (typeof opts.onSelect === "function") {
        opts.onSelect(feature, parsed);
      }
      dispatchCustom(inputEl, "exactplaces:select", { feature: feature, parsed: parsed });
    }

    function renderFeatures(items) {
      closeList();
      if (!items || !items.length) {
        return;
      }
      features = items;
      for (var i = 0; i < items.length; i++) {
        (function (item, idx) {
          var props = item.properties || {};
          var li = createEl("li", "opt");
          li.setAttribute("role", "option");
          var title = formatStreetLine(props);
          var subtitle = [props.postcode, props.city, props.country].filter(Boolean).join(" ");
          li.appendChild(createEl("b", "", title || subtitle));
          if (subtitle && subtitle !== title) {
            li.appendChild(createEl("span", "sub", subtitle));
          }
          li.addEventListener("mousedown", function (evt) {
            evt.preventDefault();
            selectFeature(item);
          });
          li.addEventListener("mouseover", function () {
            highlight(idx);
          });
          listbox.appendChild(li);
        })(items[i], i);
      }

      if (opts.attribution !== "impressum") {
        var foot = createEl("li", "foot");
        foot.appendChild(createExternalLink("https://www.openstreetmap.org/copyright", "© OpenStreetMap contributors"));
        foot.appendChild(doc.createTextNode(" | "));
        foot.appendChild(createExternalLink("https://exactplaces.com/attributions", "ExactPlaces"));
        listbox.appendChild(foot);
      }

      reposition();
      listbox.hidden = false;
      inputEl.setAttribute("aria-expanded", "true");
    }

    function fetchSuggestions(query) {
      if (abortController) {
        abortController.abort();
      }
      abortController = new AbortController();
      var limitNum = Number(opts.limit);
      var limit = limitNum > 0 && limitNum <= 10 ? limitNum : 5;
      if (!sessionToken) {
        sessionToken = Date.now();
      }
      var url =
        endpoint +
        "/v1/api?q=" +
        encodeURIComponent(query) +
        "&limit=" +
        limit +
        "&session=" +
        sessionToken +
        (opts.lang ? "&lang=" + encodeURIComponent(opts.lang) : "");

      var headers = apiKey ? { "X-API-Key": apiKey } : {};
      win
        .fetch(url, {
          credentials: "omit",
          redirect: "error",
          headers: headers,
          signal: abortController.signal
        })
        .then(function (res) {
          return res.ok ? res.json() : null;
        })
        .then(function (data) {
          renderFeatures(data && data.features);
        })
        .catch(closeList);
    }

    function onInput() {
      if (suppressInput) {
        return;
      }
      win.clearTimeout(debounceTimer);
      var query = inputEl.value.trim();
      if (query.length < 2) {
        sessionToken = 0;
        closeList();
        return;
      }
      var delay = Number(opts.debounceMs) || 120;
      debounceTimer = win.setTimeout(function () {
        fetchSuggestions(query);
      }, delay);
    }

    function onKeyDown(evt) {
      if (listbox.hidden) {
        return;
      }
      if (evt.key === "ArrowDown" || evt.key === "ArrowUp") {
        evt.preventDefault();
        var delta = evt.key === "ArrowDown" ? 1 : -1;
        highlight((activeIndex + delta + features.length) % features.length);
      } else if (evt.key === "Enter" && features[activeIndex]) {
        evt.preventDefault();
        selectFeature(features[activeIndex]);
      } else if (evt.key === "Escape") {
        closeList();
      }
    }

    function onDocClick(evt) {
      if (evt.target !== inputEl && !listbox.contains(evt.target)) {
        closeList();
      }
    }

    function onViewportChange() {
      if (!listbox.hidden) {
        reposition();
      }
    }

    inputEl.addEventListener("input", onInput);
    inputEl.addEventListener("keydown", onKeyDown);
    doc.addEventListener("click", onDocClick);
    win.addEventListener("resize", onViewportChange);
    win.addEventListener("scroll", onViewportChange, true);

    return {
      close: closeList,
      destroy: function () {
        win.clearTimeout(debounceTimer);
        if (abortController) {
          abortController.abort();
        }
        closeList();
        inputEl.removeEventListener("input", onInput);
        inputEl.removeEventListener("keydown", onKeyDown);
        doc.removeEventListener("click", onDocClick);
        win.removeEventListener("resize", onViewportChange);
        win.removeEventListener("scroll", onViewportChange, true);
        listbox.remove();
      }
    };
  }

  win.ExactPlacesAutocomplete = win.TachyonAutocomplete = { attach: attach };
})(window, document);
