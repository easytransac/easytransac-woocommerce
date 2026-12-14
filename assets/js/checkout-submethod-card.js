(function (CONFIG) {
  var reg = (window.wc && window.wc.wcBlocksRegistry) || null;
  var settingsNS = (window.wc && window.wc.wcSettings) || null;
    var el = (window.wp && window.wp.element) || null;
    var i18n = (window.wp && window.wp.i18n) || null;
  if (!reg || !settingsNS || !el || !i18n || !CONFIG) return;
  var __ = i18n.__; // <-- helper de traduction
  var h = el.createElement;
  var useState = el.useState;
  var useEffect = el.useEffect;
  var useRef = el.useRef;

  var NAME = CONFIG.name;         // 'easytransac-card'
  var SUB  = CONFIG.subkey;       // 'card'
  var pmData = settingsNS.getSetting(NAME + '_data', {}); // { title, icons, supports }
  var dropinSessionRequests = {};

  var PMLabel = reg.PaymentMethodLabel;
  var labelNode = PMLabel
    ? h(PMLabel, { title: pmData.title || CONFIG.label || '', icons: pmData.icons || [] })
    : h('span', { className: 'et-pm-label' }, [
        pmData.title || CONFIG.label || '',
        h('span', { className: 'wc-block-components-payment-method__icon-list' },
          (pmData.icons || []).map(function (ic, i) {
            return h('img', { key: i, src: ic.src, alt: ic.alt || '', className: 'wc-block-components-payment-method__icon' });
          })
        )
      ]);

  function loadDropinScript(url) {
    if (window.EasyDropin) return Promise.resolve();

    var existing = document.querySelector('script[data-et-dropin-script="' + url + '"]');
    if (existing) {
      return new Promise(function (resolve, reject) {
        existing.addEventListener('load', resolve);
        existing.addEventListener('error', reject);
      });
    }

    return new Promise(function (resolve, reject) {
      var script = document.createElement('script');
      script.src = url;
      script.async = true;
      script.setAttribute('data-et-dropin-script', url);
      script.onload = resolve;
      script.onerror = reject;
      document.head.appendChild(script);
    });
  }

  function getDropinErrorMessage(err, fallback) {
    if (!err) return fallback;
    if (typeof err === 'string') return normalizeDropinErrorMessage(err, fallback);
    return normalizeDropinErrorMessage(err.Error || err.Message || err.message || err.type || fallback, fallback);
  }

  function normalizeDropinErrorMessage(message, fallback) {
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

  function requestDropinSession(dropin, checkoutData, fingerprint) {
    if (dropinSessionRequests[fingerprint]) {
      return dropinSessionRequests[fingerprint];
    }

    var form = new window.FormData();
    form.append('action', 'easytransac_dropin_session');
    form.append('nonce', dropin.nonce || '');
    Object.keys(checkoutData).forEach(function (key) {
      form.append('checkout[' + key + ']', checkoutData[key]);
    });

    dropinSessionRequests[fingerprint] = fetch(dropin.sessionUrl || '', {
      method: 'POST',
      credentials: 'same-origin',
      body: form
    })
      .then(function (response) {
        return response.json().catch(function () {
          return { success: false, data: { message: '' } };
        });
      })
      .finally(function () {
        delete dropinSessionRequests[fingerprint];
      });

    return dropinSessionRequests[fingerprint];
  }

  function hasRenderedDropin(container) {
    var nodes;
    var rect;
    var i;

    if (!container) return false;
    if (container.querySelector('iframe')) return true;
    if (String(container.textContent || '').trim() !== '') return true;
    if (container.querySelector('iframe, form, button, input, [role="alert"], [aria-live]')) return true;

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
        if (completed) return;
        completed = true;
        if (observer) observer.disconnect();
        if (interval) window.clearInterval(interval);
        if (timer) window.clearTimeout(timer);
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
      if (completed) return;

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

  function toggleBlocksPlaceOrderButton(hidden) {
    var selectors = [
      '.wc-block-components-checkout-place-order-button',
      '.wp-block-woocommerce-checkout-actions-block button[type="submit"]',
      '.wc-block-checkout__actions button[type="submit"]'
    ];
    var buttons = document.querySelectorAll(selectors.join(','));

    buttons.forEach(function (button) {
      if (hidden) {
        if (!button.hasAttribute('data-et-dropin-original-disabled')) {
          button.setAttribute('data-et-dropin-original-disabled', button.disabled ? '1' : '0');
        }
        button.disabled = true;
        button.setAttribute('aria-hidden', 'true');
        button.style.display = 'none';
      } else if (button.hasAttribute('data-et-dropin-original-disabled')) {
        button.disabled = button.getAttribute('data-et-dropin-original-disabled') === '1';
        button.removeAttribute('data-et-dropin-original-disabled');
        button.removeAttribute('aria-hidden');
        button.style.display = '';
      }
    });
  }

  function getBlocksCheckoutData(props) {
    var billing = (props && props.billing && (props.billing.billingData || props.billing.billingAddress)) || {};
    var data = {};
    var map = {
      first_name: 'billing_first_name',
      last_name: 'billing_last_name',
      company: 'billing_company',
      address_1: 'billing_address_1',
      address_2: 'billing_address_2',
      city: 'billing_city',
      state: 'billing_state',
      postcode: 'billing_postcode',
      country: 'billing_country',
      email: 'billing_email',
      phone: 'billing_phone'
    };

    Object.keys(map).forEach(function (key) {
      if (billing[key] !== undefined && billing[key] !== null) {
        data[map[key]] = billing[key];
      }
    });

    return mergeDefaultCheckoutData(mergeDomCheckoutData(data));
  }

  function mergeDefaultCheckoutData(data) {
    var defaults = (CONFIG.dropin && CONFIG.dropin.billingDefaults) || {};
    Object.keys(defaults).forEach(function (key) {
      if (String(data[key] || '').trim() === '' && String(defaults[key] || '').trim() !== '') {
        data[key] = defaults[key];
      }
    });
    return data;
  }

  function readField(selectors) {
    for (var i = 0; i < selectors.length; i++) {
      var field = document.querySelector(selectors[i]);
      if (field && field.value !== undefined && String(field.value || '').trim() !== '') {
        return field.value;
      }
    }
    return '';
  }

  function mergeDomCheckoutData(data) {
    var domMap = {
      billing_email: [
        'input[name="billing_email"]',
        'input[name="email"]',
        '#billing_email',
        '#email',
        'input[type="email"]'
      ],
      billing_first_name: [
        'input[name="billing_first_name"]',
        'input[name="billing-first_name"]',
        '#billing_first_name',
        '#billing-first_name',
        'input[id$="first_name"]'
      ],
      billing_last_name: [
        'input[name="billing_last_name"]',
        'input[name="billing-last_name"]',
        '#billing_last_name',
        '#billing-last_name',
        'input[id$="last_name"]'
      ],
      billing_address_1: [
        'input[name="billing_address_1"]',
        'input[name="billing-address_1"]',
        '#billing_address_1',
        '#billing-address_1',
        'input[id$="address_1"]'
      ],
      billing_city: [
        'input[name="billing_city"]',
        'input[name="billing-city"]',
        '#billing_city',
        '#billing-city',
        'input[id$="city"]'
      ],
      billing_postcode: [
        'input[name="billing_postcode"]',
        'input[name="billing-postcode"]',
        '#billing_postcode',
        '#billing-postcode',
        'input[id$="postcode"]'
      ],
      billing_country: [
        'select[name="billing_country"]',
        'select[name="billing-country"]',
        '#billing_country',
        '#billing-country'
      ],
      billing_phone: [
        'input[name="billing_phone"]',
        'input[name="billing-phone"]',
        '#billing_phone',
        '#billing-phone',
        'input[type="tel"]'
      ]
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

  function Content(props) {
    var ocEnabled = !!(CONFIG.oneclick && CONFIG.oneclick.enabled);
    var dropin = CONFIG.dropin || {};
    if (dropin.enabled) ocEnabled = false;
    var listUrl   = ocEnabled ? (CONFIG.oneclick.listUrl || '') : '';

    var _cards = useState([]), cards = _cards[0], setCards = _cards[1];
    var _alias = useState(null), alias = _alias[0], setAlias = _alias[1];
    var _loading = useState(false), loading = _loading[0], setLoading = _loading[1];
    var _dropinState = useState(dropin.enabled ? 'loading' : 'idle'), dropinState = _dropinState[0], setDropinState = _dropinState[1];
    var _formVersion = useState(0), formVersion = _formVersion[0], setFormVersion = _formVersion[1];
    var mountRef = useRef(null);
    var dropinInstanceRef = useRef(null);
    var checkoutData = getBlocksCheckoutData(props);
    var checkoutFingerprint = JSON.stringify(checkoutData) + ':' + formVersion;

    useEffect(function () {
      if (!ocEnabled || !listUrl) return;
      setLoading(true);
      fetch(listUrl, { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (json) {
          var arr = Array.isArray(json) ? json : (json.cards || []);
          setCards(arr || []);
        })
        .catch(function () { setCards([]); })
        .finally(function () { setLoading(false); });
    }, []);

    useEffect(function () {
      if (!dropin.enabled) return;
      toggleBlocksPlaceOrderButton(true);
      return function () {
        toggleBlocksPlaceOrderButton(false);
      };
    }, []);

    useEffect(function () {
      if (!dropin.enabled) return;
      var timer = null;
      var bump = function () {
        window.clearTimeout(timer);
        timer = window.setTimeout(function () {
          setFormVersion(function (version) { return version + 1; });
        }, 300);
      };

      document.addEventListener('input', bump, true);
      document.addEventListener('change', bump, true);

      return function () {
        window.clearTimeout(timer);
        document.removeEventListener('input', bump, true);
        document.removeEventListener('change', bump, true);
      };
    }, []);

    useEffect(function () {
      if (!dropin.enabled) return;
      if (dropinInstanceRef.current && typeof dropinInstanceRef.current.destroy === 'function') {
        try { dropinInstanceRef.current.destroy(); } catch (e) {}
      }
      dropinInstanceRef.current = null;
      if (mountRef.current) {
        mountRef.current.innerHTML = '';
      }

      if (!validateBillingData(checkoutData)) {
        setDropinState({ status: 'waiting', message: (dropin.i18n && dropin.i18n.waitingBilling) || 'Enter your billing details to load the secure payment form.' });
        return;
      }

      setDropinState('loading');

      var active = true;

      requestDropinSession(dropin, checkoutData, checkoutFingerprint)
        .then(function (response) {
          if (!response || !response.success || !response.data || !response.data.token) {
            var errorMessage = response && response.data && response.data.message
              ? response.data.message
              : ((dropin.i18n && dropin.i18n.error) || 'The card payment form could not be initialized.');
            setDropinState({ status: 'error', message: errorMessage });
            return;
          }

          return loadDropinScript(response.data.scriptUrl || dropin.scriptUrl)
            .then(function () {
              if (!active) return;
              if (!window.EasyDropin || typeof window.EasyDropin.init !== 'function') {
                throw new Error((dropin.i18n && dropin.i18n.error) || 'The card payment form could not be initialized.');
              }

              var validateSession = typeof window.EasyDropin.getSessionInfo === 'function'
                ? window.EasyDropin.getSessionInfo(response.data.token)
                : Promise.resolve();

              return validateSession.then(function () {
                return window.EasyDropin.init({
                  token: response.data.token,
                  container: mountRef.current,
                  providers: response.data.providers || dropin.providers || ['card'],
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
              });
            })
            .then(function (dropinInstance) {
              if (!active || !dropinInstance) return;
              dropinInstanceRef.current = dropinInstance;

              dropinInstance.on('paymentStart', function () {
                setDropinState({ status: 'ready' });
              });
              dropinInstance.on('paymentSuccess', function () {
                setDropinState({ status: 'ready' });
              });
              dropinInstance.on('paymentPending', function () {
                setDropinState({ status: 'ready' });
              });
              dropinInstance.on('paymentFailed', function (err) {
                var failedMessage = getDropinErrorMessage(err, '');
                if (failedMessage) {
                  setDropinState({ status: 'error', message: failedMessage });
                }
              });
              dropinInstance.on('error', function (err) {
                var type = err && err.type ? err.type : '';
                setDropinState({
                  status: 'error',
                  message: type === 'invalid_session'
                    ? 'The payment session is invalid or expired. Please refresh the page and try again.'
                    : getDropinErrorMessage(err, (dropin.i18n && dropin.i18n.error) || 'The card payment form could not be initialized.')
                });
              });

              return waitForDropinRender(mountRef.current, dropin.renderTimeout || 10000)
                .then(function () {
                  if (!active) return;
                  setDropinState({ status: 'ready', instance: dropinInstance });
                });
            });
        })
        .catch(function (err) {
          setDropinState({
            status: 'error',
            message: getDropinErrorMessage(err, (dropin.i18n && dropin.i18n.error) || 'The card payment form could not be initialized.')
          });
        });

      return function () {
        active = false;
        if (dropinInstanceRef.current && typeof dropinInstanceRef.current.destroy === 'function') {
          try { dropinInstanceRef.current.destroy(); } catch (e) {}
        }
        dropinInstanceRef.current = null;
      };
    }, [checkoutFingerprint]);

    useEffect(function () {
      if (!props || !props.eventRegistration) return;
      var onPaymentSetup = props.eventRegistration.onPaymentSetup;
      if (typeof onPaymentSetup !== 'function') return;
      var responseTypes = (props.emitResponse && props.emitResponse.responseTypes) || {};
      var unsubscribe = onPaymentSetup(function () {
        return {
          type: responseTypes.SUCCESS || 'success',
          meta: {
            paymentMethodData: {
              easytransac_unified_method: SUB,
              is_oneclick: alias ? '1' : '',
              oneclick_alias: alias || ''
            }
          }
        };
      });
      return function () { if (typeof unsubscribe === 'function') unsubscribe(); };
    }, [alias]);

    if (dropin.enabled) {
      var di18n = dropin.i18n || {};
      var stateName = typeof dropinState === 'string' ? dropinState : (dropinState.status || 'idle');
      var message = stateName === 'waiting'
        ? (dropinState.message || di18n.waitingBilling || 'Enter your billing details to load the secure payment form.')
        : stateName === 'error'
        ? (dropinState.message || di18n.error || 'The card payment form could not be initialized.')
        : (di18n.loading || 'Loading secure payment form...');
      var hasWalletProvider = (dropin.providers || []).some(function (provider) {
        return provider === 'applepay' || provider === 'googlepay';
      });

      return h('div', { className: 'et-dropin-checkout et-dropin-blocks', 'data-state': stateName },
        stateName === 'loading' || stateName === 'waiting'
          ? h('div', { className: 'et-dropin-loading', role: 'status', 'aria-live': 'polite' },
              stateName === 'loading' ? h('span', { className: 'et-dropin-spinner', 'aria-hidden': 'true' }) : null,
              h('span', null, message)
            )
          : null,
        h('div', { className: 'et-dropin-mount', ref: mountRef, hidden: false }),
        stateName === 'error'
          ? h('div', { className: 'et-dropin-error', role: 'alert' }, message)
          : null,
        hasWalletProvider && di18n.walletNotice
          ? h('p', { className: 'et-dropin-wallet-note' }, di18n.walletNotice)
          : null
      );
    }

    if (!ocEnabled) return null;
    if (loading) return h('div', { className: 'et-oc-loading' }, CONFIG.loading);   // <-- traduit
    if (!cards || !cards.length) return null;

    var selectOptions = [h('option', { key: 'new-card', value: '' }, CONFIG.useNew || 'Use a new card')].concat(
      cards.map(function (c, i) {
        var cardAlias = c.alias || c.Alias || '';
        var exp = c.exp || ((c.Month && c.Year) ? (c.Month + '/' + String(c.Year).slice(-2)) : '');
        var label = (c.masked || c.pan_mask || c.CardNumber || '**** **** ****') + (exp ? ' · ' + exp : '');
        return h('option', { key: cardAlias || i, value: cardAlias }, label);
      })
    );

    return h('div', { className: 'et-oc-block' },
      h('div', { className: 'et-oc-head' }, CONFIG.saved),
      h('div', { className: 'et-oc-select-wrap' },
        h('select', {
          className: 'et-oc-select',
          name: NAME + '_oc',
          value: alias || '',
          onChange: function (event) { setAlias(event.target.value || null); }
        }, selectOptions)
      ),
      alias ? h('div', { className: 'et-oc-actions', style: { marginTop: '8px' } },
        h('button', { type: 'button', onClick: function () { setAlias(null); } }, CONFIG.useNew)
      ) : null
    );

    return h('div', { className: 'et-oc-block' },
        h('div', { className: 'et-oc-head' }, CONFIG.saved),                      // <-- traduit
      h('ul', { className: 'et-oc-cards' },
        cards.map(function (c, i) {
          var checked = alias === c.alias;
          var label = (c.masked || c.pan_mask || '**** **** ****') + (c.exp ? ' · ' + c.exp : '');
          return h('li', { key: c.alias || i },
            h('label', null,
              h('input', {
                type: 'radio',
                name: NAME + '_oc',
                value: c.alias || '',
                checked: checked,
                onChange: function () { setAlias(c.alias || null); }
              }),
              ' ',
              label
            )
          );
        })
      ),
      h('div', { className: 'et-oc-actions', style: { marginTop: '8px' } },
          h('button', { type: 'button', onClick: function () { setAlias(null); } }, CONFIG.useNew) // <-- traduit
      )
    );
  }

  reg.registerPaymentMethod({
    name: NAME,
    label: labelNode,
    ariaLabel: pmData.title || CONFIG.label || '',
    content: el.createElement(Content, {}),
    edit: el.createElement(Content, {}),
    canMakePayment: function () { return true; },
    supports: { features: pmData.supports || ['products'] }
  });
})(window.ET_BLOCK_CARD);
