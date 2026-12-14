(function () {
  var wc = window.wc || {};
  var wp = window.wp || {};
  var registry = wc.wcBlocksRegistry;
  var settingsAPI = wc.wcSettings;
  var el = wp.element;

  if (!registry || !settingsAPI || !el) return;

  var h = el.createElement;
  var Fragment = el.Fragment;
  var useState = el.useState;
  var useEffect = el.useEffect;

  var METHOD = 'easytransac-unified';
  var settings = settingsAPI.getSetting(METHOD + '_data', {}) || {};
  var submethods = settings.submethods || {};
  var meta = settings.meta || {};
  var oneclick = !!settings.oneclick;
  var listcardsUrl = settings.listcards_url || '';
  var dropin = settings.dropin || {};
  function Content(props) {
    var keys = Object.keys(submethods);
    var initial = null;

    var _useState = useState(initial), selected = _useState[0], setSelected = _useState[1];
    var _useAlias = useState(null), ocAlias = _useAlias[0], setOcAlias = _useAlias[1];
    var _useCards = useState([]), cards = _useCards[0], setCards = _useCards[1];
    var _useLoad = useState(false), loading = _useLoad[0], setLoading = _useLoad[1];
    var _useDropinState = useState('idle'), dropinState = _useDropinState[0], setDropinState = _useDropinState[1];

    // Fetch cartes sauvegardées quand "card" sélectionné
    useEffect(function(){
      if (!oneclick || selected !== 'card' || !listcardsUrl) return;
      setLoading(true);
      fetch(listcardsUrl, { credentials: 'same-origin' })
        .then(function(r){ return r.json(); })
        .then(function(json){
          var arr = Array.isArray(json) ? json : (json.cards || []);
          setCards(arr);
        })
        .catch(function(){ setCards([]); })
        .finally(function(){ setLoading(false); });
    }, [selected]);

    // Reset alias quand on change de sous-méthode
    useEffect(function(){ setOcAlias(null); }, [selected]);

    useEffect(function(){
      if (!dropin.enabled || selected !== 'card') {
        setDropinState('idle');
        return;
      }
      setDropinState('loading');
      var timer = setTimeout(function(){ setDropinState('error'); }, 350);
      return function(){ clearTimeout(timer); };
    }, [selected]);

    // Brancher l’envoi vers le backend
    useEffect(function(){
      if (!props || !props.eventRegistration) return;
      var onPaymentSetup = props.eventRegistration.onPaymentSetup;
      if (typeof onPaymentSetup !== 'function') return;

      var responseTypes = (props.emitResponse && props.emitResponse.responseTypes) || {};
      var unsubscribe = onPaymentSetup(function () {
        return {
          type: responseTypes.SUCCESS || 'success',
          meta: {
            paymentMethodData: {
              easytransac_unified_method: selected,
              is_oneclick: ocAlias ? '1' : '',
              oneclick_alias: ocAlias || ''
            }
          }
        };
      });
      return function(){ if (typeof unsubscribe === 'function') unsubscribe(); };
    }, [selected, ocAlias]);

    function renderOneClick() {
      // Afficher le bloc One-Click uniquement sur "card"
      if (dropin.enabled || !oneclick || selected !== 'card') return null;

      // Pas d'indicateur "Loading…" -> on reste silencieux
      if (loading) return null;

      // Aucune carte => ne rien afficher (zéro titre, zéro bouton)
      if (!cards || !cards.length) return null;

      var selectOptions = [h('option', { key: 'new-card', value: '' }, i18n.useNew || 'Use a new card')].concat(
        cards.map(function(c, i){
          var alias = c.alias || c.Alias || '';
          var exp = c.exp || ((c.Month && c.Year) ? (c.Month + '/' + String(c.Year).slice(-2)) : '');
          var label = (c.masked || c.pan_mask || c.CardNumber || '**** **** ****') + (exp ? ' · ' + exp : '');
          return h('option', { key: alias || i, value: alias }, label);
        })
      );

      return h('div', { className: 'et-oc-block' },
        h('div', { className: 'et-oc-head' }, i18n.saved || 'Saved cards'),
        h('div', { className: 'et-oc-select-wrap' },
          h('select', {
            className: 'et-oc-select',
            name: METHOD + '_oc_alias',
            value: ocAlias || '',
            onChange: function(event){ setOcAlias(event.target.value || null); }
          }, selectOptions)
        ),
        ocAlias ? h('div', { className: 'et-oc-actions', style: { marginTop: '8px' } },
          h('button', { type: 'button', onClick: function(){ setOcAlias(null); } },
            i18n.useNew || 'Use a new card'
          )
        ) : null
      );

      // Il y a des cartes -> on rend le bloc complet
      return h('div', { className: 'et-oc-block' },
        h('div', { className: 'et-oc-head' }, i18n.saved || 'Saved cards'),
        h('ul', { className: 'et-oc-cards' },
          cards.map(function(c, i){
            var checked = ocAlias === c.alias;
            return h('li', { key: (c.alias || i) },
              h('label', null,
                h('input', {
                  type: 'radio',
                  name: METHOD + '_oc_alias',
                  value: c.alias || '',
                  checked: checked,
                  onChange: function(){ setOcAlias(c.alias || null); }
                }),
                ' ',
                (c.masked || c.pan_mask || '**** **** ****') + (c.exp ? ' · ' + c.exp : '')
              )
            );
          })
        ),
        // Le bouton "Use a new card" n'apparaît que s'il y a des cartes
        h('div', { className: 'et-oc-actions', style: { marginTop: '8px' } },
          h('button', { type: 'button', onClick: function(){ setOcAlias(null); } },
            i18n.useNew || 'Use a new card'
          )
        )
      );
    }

    function renderDropin() {
      if (!dropin.enabled || selected !== 'card') return null;

      var i18nDropin = dropin.i18n || {};
      var message = dropinState === 'error'
        ? (i18nDropin.pending || (window.i18n && window.i18n.dropinPending) || 'Drop-in checkout initialization will be available after the session endpoint is connected.')
        : (i18nDropin.loading || (window.i18n && window.i18n.dropinLoading) || 'Loading secure payment form...');
      var hasWalletProvider = (dropin.providers || []).some(function (provider) {
        return provider === 'applepay' || provider === 'googlepay';
      });

      return h('div', { className: 'et-dropin-checkout et-dropin-blocks', 'data-state': dropinState },
        dropinState === 'loading'
          ? h('div', { className: 'et-dropin-loading', role: 'status', 'aria-live': 'polite' },
              h('span', { className: 'et-dropin-spinner', 'aria-hidden': 'true' }),
              h('span', null, message)
            )
          : null,
        h('div', { className: 'et-dropin-mount', hidden: dropinState !== 'ready' }),
        dropinState === 'error'
          ? h('div', { className: 'et-dropin-error', role: 'alert' }, message)
          : null,
        hasWalletProvider && i18nDropin.walletNotice
          ? h('p', { className: 'et-dropin-wallet-note' }, i18nDropin.walletNotice)
          : null
      );
    }


    return h(
      Fragment,
      null,
      h(
        'ul',
        { className: 'et-unified-submethods' },
        keys.map(function (k) {
          var m = meta[k] || {};
          var isActive = selected === k;
          return h(
            'li',
            { key: k, className: 'et-submethod' + (isActive ? ' is-active' : '') },
            h(
              'label',
              { className: 'et-submethod-line' },
              h('input', {
                type: 'radio',
                name: METHOD + '_choice',
                value: k,
                checked: isActive,
                onChange: function () { setSelected(k); }
              }),
              h('span', { className: 'et-radio-visual', 'aria-hidden': 'true' }),
              h('span', { className: 'et-submethod-label' }, submethods[k]),
              isActive
                ? h(
                    'div',
                    { className: 'et-subinfo' },
                    m.icon ? h('img', { className: 'et-subinfo-logo', src: m.icon, alt: submethods[k] }) : null,
                    m.desc
                      ? h('div', { className: 'et-subinfo-desc', dangerouslySetInnerHTML: { __html: m.desc } })
                      : (settings.description ? h('div', { className: 'et-subinfo-desc' }, settings.description) : null),
                    // ➜ Bloc One-Click sous "card"
                    renderDropin(),
                    renderOneClick()
                  )
                : null
            )
          );
        })
      )
    );
  }

  registry.registerPaymentMethod({
    name: METHOD,
    label: settings.title || 'EasyTransac',
    ariaLabel: settings.title || 'EasyTransac',
    content: h(Content, {}),
    edit: h(Content, {}),
    canMakePayment: function () { return Object.keys(submethods).length > 0; },
    supports: { features: settings.supports || ['products'] }
  });
})();
