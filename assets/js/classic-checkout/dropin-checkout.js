(function ($) {
  'use strict';

  function getConfig() {
    return window.ET_DROPIN_CLASSIC || {};
  }

  function isCardSelected() {
    return $('input[name="payment_method"]:checked').val() === 'easytransac';
  }

  function isDropinActive() {
    return $('.payment_method_easytransac .et-dropin-checkout').length > 0 && isCardSelected();
  }

  function toggleWooPlaceOrderButton() {
    var active = isDropinActive();
    var $button = $('#place_order');

    if (!$button.length) {
      return;
    }

    if (active) {
      if (!$button.data('et-dropin-original-disabled-stored')) {
        $button.data('et-dropin-original-disabled', $button.prop('disabled'));
        $button.data('et-dropin-original-disabled-stored', true);
      }
      $button.prop('disabled', true).attr('aria-hidden', 'true').hide();
      return;
    }

    if ($button.data('et-dropin-original-disabled-stored')) {
      $button.prop('disabled', !!$button.data('et-dropin-original-disabled'));
      $button.removeData('et-dropin-original-disabled');
      $button.removeData('et-dropin-original-disabled-stored');
    } else {
      $button.prop('disabled', false);
    }
    $button.removeAttr('aria-hidden').show();
  }

  function setState($box, state, message) {
    $box.attr('data-state', state);
    $box.find('.et-dropin-loading').prop('hidden', state !== 'loading' && state !== 'waiting');
    $box.find('.et-dropin-spinner').prop('hidden', state !== 'loading');
    $box.find('.et-dropin-mount').prop('hidden', state !== 'ready');
    $box.find('.et-dropin-error').prop('hidden', state !== 'error').text(state === 'error' ? (message || '') : '');
    if (state === 'loading' || state === 'waiting') {
      $box.find('.et-dropin-loading span').last().text(message || '');
    }
  }

  function getErrorMessage(err, fallback) {
    if (!err) {
      return fallback;
    }
    if (typeof err === 'string') {
      return normalizeErrorMessage(err, fallback);
    }
    return normalizeErrorMessage(err.Error || err.Message || err.message || err.type || fallback, fallback);
  }

  function normalizeErrorMessage(message, fallback) {
    var text = message || fallback;
    var normalized = String(text || '').toLowerCase();

    if (
      normalized.indexOf('token validation') !== -1 ||
      normalized.indexOf('invalid_session') !== -1 ||
      normalized.indexOf('invalid session') !== -1
    ) {
      return 'The payment session is invalid. Please check that the EasyTransac environment (Sandbox or Production) matches the API key, then refresh the checkout page.';
    }

    return text;
  }

  function loadScript(url) {
    if (window.EasyDropin) {
      return $.Deferred().resolve().promise();
    }

    var existing = $('script[data-et-dropin-script="' + url + '"]');
    if (existing.length) {
      var deferredExisting = $.Deferred();
      existing.on('load', function () { deferredExisting.resolve(); });
      existing.on('error', function () { deferredExisting.reject(); });
      return deferredExisting.promise();
    }

    var deferred = $.Deferred();
    var script = document.createElement('script');
    script.src = url;
    script.async = true;
    script.setAttribute('data-et-dropin-script', url);
    script.onload = function () { deferred.resolve(); };
    script.onerror = function () { deferred.reject(); };
    document.head.appendChild(script);
    return deferred.promise();
  }

  function hasRenderedDropin(container) {
    var nodes;
    var rect;
    var i;

    if (!container) {
      return false;
    }
    if (container.querySelector('iframe')) {
      return true;
    }
    if (String(container.textContent || '').trim() !== '') {
      return true;
    }
    if (container.querySelector('iframe, form, button, input, [role="alert"], [aria-live]')) {
      return true;
    }

    nodes = container.querySelectorAll('*');
    for (i = 0; i < nodes.length; i++) {
      if (nodes[i].shadowRoot && hasRenderedDropin(nodes[i].shadowRoot)) {
        return true;
      }
    }

    rect = container.getBoundingClientRect ? container.getBoundingClientRect() : null;
    return !!(container.children.length && rect && rect.height > 32);
  }

  function afterNextPaint(callback) {
    window.requestAnimationFrame(function () {
      window.requestAnimationFrame(callback);
    });
  }

  function waitForDropinRender(container, timeout) {
    return new Promise(function (resolve, reject) {
      var completed = false;
      var observer = null;
      var interval = null;
      var timer = null;

      function finish(fn, value) {
        if (completed) {
          return;
        }
        completed = true;
        if (observer) {
          observer.disconnect();
        }
        if (interval) {
          window.clearInterval(interval);
        }
        if (timer) {
          window.clearTimeout(timer);
        }
        afterNextPaint(function () {
          fn(value);
        });
      }

      function check() {
        if (hasRenderedDropin(container)) {
          finish(resolve);
        }
      }

      if (!container) {
        finish(reject, new Error('The card payment form could not be displayed. Please refresh the checkout page and try again.'));
        return;
      }

      check();
      if (completed) {
        return;
      }

      if (window.MutationObserver) {
        observer = new window.MutationObserver(check);
        observer.observe(container, {
          childList: true,
          subtree: true,
          attributes: true,
          characterData: true
        });
      } else {
        interval = window.setInterval(check, 100);
      }

      timer = window.setTimeout(function () {
        finish(reject, new Error('The card payment form could not be displayed. Please refresh the checkout page and try again.'));
      }, timeout || 10000);
    });
  }

  function destroyDropin($box) {
    var instance = $box.data('et-dropin-instance');
    if (instance && typeof instance.destroy === 'function') {
      try { instance.destroy(); } catch (e) {}
    }
    $box.removeData('et-dropin-instance');
  }

  function getCheckoutData() {
    var data = {};
    $('form.checkout').serializeArray().forEach(function (field) {
      data[field.name] = field.value;
    });
    return mergeDefaultCheckoutData(mergeDomCheckoutData(data));
  }

  function mergeDefaultCheckoutData(data) {
    var config = getConfig();
    var defaults = config.billingDefaults || {};
    Object.keys(defaults).forEach(function (key) {
      if (String(data[key] || '').trim() === '' && String(defaults[key] || '').trim() !== '') {
        data[key] = defaults[key];
      }
    });
    return data;
  }

  function readField(selectors) {
    for (var i = 0; i < selectors.length; i++) {
      var $field = $(selectors[i]).first();
      if ($field.length && String($field.val() || '').trim() !== '') {
        return $field.val();
      }
    }
    return '';
  }

  function mergeDomCheckoutData(data) {
    var domMap = {
      billing_email: ['input[name="billing_email"]', 'input[name="email"]', '#billing_email', '#email', 'input[type="email"]'],
      billing_first_name: ['input[name="billing_first_name"]', 'input[name="billing-first_name"]', '#billing_first_name', '#billing-first_name', 'input[id$="first_name"]'],
      billing_last_name: ['input[name="billing_last_name"]', 'input[name="billing-last_name"]', '#billing_last_name', '#billing-last_name', 'input[id$="last_name"]'],
      billing_address_1: ['input[name="billing_address_1"]', 'input[name="billing-address_1"]', '#billing_address_1', '#billing-address_1', 'input[id$="address_1"]'],
      billing_city: ['input[name="billing_city"]', 'input[name="billing-city"]', '#billing_city', '#billing-city', 'input[id$="city"]'],
      billing_postcode: ['input[name="billing_postcode"]', 'input[name="billing-postcode"]', '#billing_postcode', '#billing-postcode', 'input[id$="postcode"]'],
      billing_country: ['select[name="billing_country"]', 'select[name="billing-country"]', '#billing_country', '#billing-country'],
      billing_phone: ['input[name="billing_phone"]', 'input[name="billing-phone"]', '#billing_phone', '#billing-phone', 'input[type="tel"]']
    };

    Object.keys(domMap).forEach(function (key) {
      if (String(data[key] || '').trim() === '') {
        data[key] = readField(domMap[key]);
      }
    });

    return data;
  }

  function isValidEmail(email) {
    return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(email || '').trim());
  }

  function validateBillingData(data) {
    var required = [
      'billing_email',
      'billing_first_name',
      'billing_last_name',
      'billing_address_1',
      'billing_city',
      'billing_postcode',
      'billing_country'
    ];
    var missing = required.some(function (key) {
      return String(data[key] || '').trim() === '';
    });

    if (missing || !isValidEmail(data.billing_email)) {
      return false;
    }

    return true;
  }

  function requestSession(config) {
    return $.ajax({
      url: config.sessionUrl,
      method: 'POST',
      dataType: 'json',
      data: {
        action: 'easytransac_dropin_session',
        nonce: config.nonce,
        checkout: getCheckoutData()
      }
    });
  }

  function bootDropin() {
    var config = getConfig();
    var $box = $('.payment_method_easytransac .et-dropin-checkout');

    if (!config.enabled || !$box.length || !isCardSelected()) {
      toggleWooPlaceOrderButton();
      return;
    }

    toggleWooPlaceOrderButton();

    if ($box.data('et-dropin-booted')) {
      return;
    }

    if (!validateBillingData(getCheckoutData())) {
      $box.removeData('et-dropin-booted');
      setState($box, 'waiting', (config.i18n && config.i18n.waitingBilling) || 'Enter your billing details to load the secure payment form.');
      return;
    }

    $box.data('et-dropin-booted', true);
    setState($box, 'loading', (config.i18n && config.i18n.loading) || 'Loading secure payment form...');
    $box.find('.et-dropin-mount').prop('hidden', false).empty();

    requestSession(config)
      .done(function (response) {
        if (!response || !response.success || !response.data || !response.data.token) {
          setState($box, 'error', (response && response.data && response.data.message) || (config.i18n && config.i18n.error) || 'The card payment form could not be initialized.');
          return;
        }

        $box.data('et-dropin-token', response.data.token);
        $box.data('et-dropin-request-id', response.data.requestId || '');
        loadScript(response.data.scriptUrl || config.scriptUrl)
          .done(function () {
            if (!window.EasyDropin || typeof window.EasyDropin.init !== 'function') {
              setState($box, 'error', (config.i18n && config.i18n.error) || 'The card payment form could not be initialized.');
              return;
            }

            var validateSession = typeof window.EasyDropin.getSessionInfo === 'function'
              ? window.EasyDropin.getSessionInfo(response.data.token)
              : Promise.resolve();

            validateSession.then(function () {
              return window.EasyDropin.init({
                token: response.data.token,
                container: $box.find('.et-dropin-mount').get(0),
                providers: response.data.providers || config.providers || ['card'],
                hideUnsupported: true,
                walletLayout: 'row',
                walletPosition: 'top',
                styles: {
                  colorPrimary: '#0f2f4f',
                  colorPrimaryText: '#ffffff',
                  colorText: '#111827',
                  colorBackground: '#ffffff',
                  colorDanger: '#b42318',
                  height: '48px',
                  padding: '12px',
                  borderRadius: '10px',
                  fontSize: '15px',
                  fontWeight: '600'
                }
              });
            }).then(function (dropin) {
              $box.data('et-dropin-instance', dropin);

              dropin.on('paymentStart', function () {
                setState($box, 'ready', '');
              });
              dropin.on('paymentSuccess', function () {
                setState($box, 'ready', '');
              });
              dropin.on('paymentPending', function () {
                setState($box, 'ready', '');
              });
              dropin.on('paymentFailed', function (err) {
                var message = getErrorMessage(err, '');
                if (message) {
                  setState($box, 'error', message);
                }
              });
              dropin.on('error', function (err) {
                var type = err && err.type ? err.type : '';
                setState($box, 'error', type === 'invalid_session'
                  ? 'The payment session is invalid or expired. Please refresh the page and try again.'
                  : getErrorMessage(err, (config.i18n && config.i18n.error) || 'The card payment form could not be initialized.')
                );
              });

              return waitForDropinRender($box.find('.et-dropin-mount').get(0), config.renderTimeout || 10000)
                .then(function () {
                  setState($box, 'ready', '');
                });
            }).catch(function (err) {
              setState($box, 'error', getErrorMessage(err, (config.i18n && config.i18n.error) || 'The card payment form could not be initialized.'));
            });
          })
          .fail(function () {
            setState($box, 'error', (config.i18n && config.i18n.error) || 'The card payment form could not be initialized.');
          });
      })
      .fail(function (xhr) {
        var response = xhr && xhr.responseJSON;
        setState($box, 'error', (response && response.data && response.data.message) || (config.i18n && config.i18n.error) || 'The card payment form could not be initialized.');
      });
  }

  $(function () {
    var billingChangeTimer = null;

    toggleWooPlaceOrderButton();
    bootDropin();

    $(document).on('change', 'input[name="payment_method"]', function () {
      toggleWooPlaceOrderButton();
      bootDropin();
    });

    $(document).on('change input', 'form.checkout input, form.checkout select, form.checkout textarea', function () {
      if (!isDropinActive()) {
        return;
      }

      window.clearTimeout(billingChangeTimer);
      billingChangeTimer = window.setTimeout(function () {
        var $box = $('.payment_method_easytransac .et-dropin-checkout');
        destroyDropin($box);
        $box.removeData('et-dropin-booted');
        bootDropin();
      }, 500);
    });

    $(document).on('submit.etDropinCheckout', 'form.checkout', function (event) {
      if (isDropinActive()) {
        event.preventDefault();
        event.stopImmediatePropagation();
        return false;
      }
    });

    $(document.body).on('updated_checkout', function () {
      var $box = $('.payment_method_easytransac .et-dropin-checkout');
      destroyDropin($box);
      $box.removeData('et-dropin-booted');
      toggleWooPlaceOrderButton();
      bootDropin();
    });
  });
})(jQuery);
