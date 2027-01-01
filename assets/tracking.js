(function () {
  'use strict';
  if (!window.EACM_TRACK || !window.EACM_TRACK.enabled) return;

  function cookieGet(name) {
    var match = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '=([^;]*)'));
    return match ? decodeURIComponent(match[1]) : '';
  }

  function cookieSet(name, value, days) {
    var expires = new Date(Date.now() + days * 864e5).toUTCString();
    document.cookie = name + '=' + encodeURIComponent(value) + '; expires=' + expires + '; path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
  }

  function cookieDelete(name) {
    cookieSet(name, '', -1);
  }

  function randomId() {
    if (!window.crypto || !window.crypto.getRandomValues) return '';
    var bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    return Array.prototype.map.call(bytes, function (byte) {
      return ('0' + byte.toString(16)).slice(-2);
    }).join('');
  }

  var sessionId = '';
  var consentAllowed = false;
  var currentNonce = EACM_TRACK.nonce || '';
  var nonceRefreshed = false;

  function clearTrackingCookies() {
    cookieDelete('eacm_sid');
    cookieDelete('eacm_attribution');
    cookieDelete('epc_sid');
    cookieDelete('epc_attribution');
    sessionId = '';
  }

  function checkConsentAndInitialize() {
    if (typeof window.wp_has_consent !== 'function' || !window.wp_has_consent('statistics')) {
      consentAllowed = false;
      clearTrackingCookies();
      return;
    }

    consentAllowed = true;
    sessionId = cookieGet('eacm_sid');
    if (!/^[a-f0-9]{32}$/i.test(sessionId)) {
      var legacySession = cookieGet('epc_sid');
      sessionId = /^[a-f0-9]{32}$/i.test(legacySession) ? legacySession.toLowerCase() : randomId();
    }
    if (sessionId) cookieSet('eacm_sid', sessionId, 30);
    observeImpressions();
  }

  document.addEventListener('wp_listen_for_consent_change', function (event) {
    var changes = event && event.detail ? event.detail : {};
    if (!Object.prototype.hasOwnProperty.call(changes, 'statistics')) return;
    if (changes.statistics === 'allow') checkConsentAndInitialize();
    else {
      consentAllowed = false;
      clearTrackingCookies();
    }
  });

  function matches(element, selector) {
    if (!selector || !element || !element.closest) return false;
    try { return !!element.closest(selector); } catch (error) { return false; }
  }

  function productId() {
    var body = document.body;
    if (!body) return 0;
    var match = (body.className || '').match(/postid-(\d+)/);
    if (match) return parseInt(match[1], 10) || 0;
    var product = document.querySelector('[data-product_id], [data-product-id]');
    if (product) return parseInt(product.getAttribute('data-product_id') || product.getAttribute('data-product-id'), 10) || 0;
    return 0;
  }

  function elementLabel(el) {
    if (!el) return '';
    var raw = el.getAttribute('data-eacm-label') || el.getAttribute('aria-label') || el.textContent || el.getAttribute('id') || '';
    raw = String(raw).replace(/\s+/g, ' ').trim();
    if (!raw && el.tagName === 'FORM') raw = el.getAttribute('id') || el.getAttribute('action') || 'form';
    return raw.slice(0, 120);
  }

  function detectType(element) {
    if (!element) return '';
    var type = element.getAttribute('data-eacm-event') || '';
    var href = (element.getAttribute('href') || '').toLowerCase();
    var selectors = EACM_TRACK.selectors || {};
    if (!type && element.tagName === 'FORM' && matches(element, selectors.form)) type = 'form_submit_attempt';
    if (!type && (href.indexOf('tel:') === 0 || matches(element, selectors.call))) type = 'call_click';
    if (!type && (href.indexOf('wa.me') !== -1 || href.indexOf('whatsapp') !== -1 || matches(element, selectors.whatsapp))) type = 'whatsapp_click';
    if (!type && (matches(element, selectors.joinchat) || matches(element, '.joinchat__button'))) type = 'joinchat_click';
    if (!type && matches(element, selectors.inquiry)) type = 'price_inquiry_click';
    if (type === 'call' || type === 'phone') type = 'call_click';
    if (type === 'inquiry' || type === 'price_inquiry') type = 'price_inquiry_click';
    if (type === 'whatsapp') type = 'whatsapp_click';
    if (type === 'joinchat') type = 'joinchat_click';
    return type;
  }

  function attributionData() {
    var raw = cookieGet('eacm_attribution');
    if (!raw) raw = cookieGet('epc_attribution');
    try { return JSON.parse(raw || '{}') || {}; } catch (error) { return {}; }
  }

  function refreshNonceAndRetry(payload) {
    if (nonceRefreshed || !EACM_TRACK.nonceEndpoint) return;
    nonceRefreshed = true;
    fetch(EACM_TRACK.nonceEndpoint, { method: 'GET', credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (json) {
        if (json && json.nonce) {
          currentNonce = json.nonce;
          postPayload(payload, false);
        }
      })
      .catch(function () {});
  }

  function postPayload(payload, allowRetry) {
    try {
      fetch(EACM_TRACK.endpoint, {
        method: 'POST',
        credentials: 'same-origin',
        keepalive: true,
        headers: { 'Content-Type': 'application/json', 'X-EACM-Nonce': currentNonce },
        body: JSON.stringify(payload)
      }).then(function (res) {
        if (res && res.status === 403 && allowRetry) {
          refreshNonceAndRetry(payload);
        }
      }).catch(function () {});
    } catch (error) {}
  }

  function send(type, interaction, label) {
    if (!consentAllowed || !sessionId || !/^[a-f0-9]{32}$/i.test(sessionId) || !type || !EACM_TRACK.endpoint) return;
    var attribution = attributionData();
    var payload = {
      event_type: type,
      interaction: interaction === 'impression' ? 'impression' : 'click',
      element_label: String(label || '').slice(0, 120),
      page_path: location.pathname,
      product_id: productId(),
      session_id: sessionId,
      utm_source: attribution.utm_source || '',
      utm_medium: attribution.utm_medium || '',
      utm_campaign: attribution.utm_campaign || '',
      referrer_host: attribution.referrer_host || ''
    };
    postPayload(payload, true);
  }

  var observedSet = typeof WeakSet === 'function' ? new WeakSet() : null;
  var impressionObserver = null;

  function observeImpressions() {
    if (!consentAllowed || !EACM_TRACK.trackImpressions || typeof window.IntersectionObserver !== 'function') return;
    if (!impressionObserver) {
      impressionObserver = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          if (!entry.isIntersecting) return;
          var el = entry.target;
          impressionObserver.unobserve(el);
          var type = detectType(el);
          if (type) {
            send(type, 'impression', elementLabel(el));
          }
        });
      }, { threshold: 0.45 });
    }

    var selectors = EACM_TRACK.selectors || {};
    var queryParts = ['a[href^="tel:"]', 'a[href*="wa.me"]', 'a[href*="whatsapp"]', '.joinchat__button', '[data-eacm-event]'];
    ['call', 'whatsapp', 'joinchat', 'inquiry', 'form'].forEach(function (k) {
      if (selectors[k]) queryParts.push(selectors[k]);
    });
    var candidates = [];
    try { candidates = document.querySelectorAll(queryParts.join(', ')); } catch (e) { candidates = []; }
    for (var i = 0; i < candidates.length && i < 120; i++) {
      var node = candidates[i];
      if (observedSet && observedSet.has(node)) continue;
      if (observedSet) observedSet.add(node);
      impressionObserver.observe(node);
    }
  }

  document.addEventListener('click', function (event) {
    var element = event.target && event.target.closest ? event.target.closest('a,button,[role="button"],[data-eacm-event]') : null;
    if (!element) return;
    var type = detectType(element);
    if (['call_click', 'price_inquiry_click', 'whatsapp_click', 'joinchat_click', 'custom_click'].indexOf(type) !== -1) {
      send(type, 'click', elementLabel(element));
    }
  }, true);

  document.addEventListener('submit', function (event) {
    if (event.target && event.target.tagName === 'FORM' && (matches(event.target, EACM_TRACK.selectors && EACM_TRACK.selectors.form) || event.target.getAttribute('data-eacm-event') === 'form_submit_attempt')) {
      send('form_submit_attempt', 'click', elementLabel(event.target));
    }
  }, true);

  if (window.waitfor_consent_hook && typeof window.wp_consent_type === 'undefined') {
    document.addEventListener('wp_consent_type_defined', checkConsentAndInitialize);
  } else {
    checkConsentAndInitialize();
  }
})();
