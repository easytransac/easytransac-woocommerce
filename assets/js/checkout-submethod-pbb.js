(function (CONFIG) {
    var reg = (window.wc && window.wc.wcBlocksRegistry) || null;
    var settingsNS = (window.wc && window.wc.wcSettings) || null;
    var el = (window.wp && window.wp.element) || null;
    if (!reg || !settingsNS || !el || !CONFIG) return;

    var h = el.createElement;
    var NAME = CONFIG.name;        // 'easytransac-pbb'
    var SUB = CONFIG.subkey;      // 'pbb'
    var pmData = settingsNS.getSetting(NAME + '_data', {}); // { title, icons, supports }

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

    function Content(props) {
        // Émission vers le backend (pas d'UI spécifique ici)
        el.useEffect(function () {
            if (!props || !props.eventRegistration) return;
            var onPaymentSetup = props.eventRegistration.onPaymentSetup;
            if (typeof onPaymentSetup !== 'function') return;
            var responseTypes = (props.emitResponse && props.emitResponse.responseTypes) || {};
            var unsub = onPaymentSetup(function () {
                return {
                    type: responseTypes.SUCCESS || 'success',
                    meta: { paymentMethodData: { easytransac_unified_method: SUB } } // 'pbb'
                };
            });
            return function () { if (typeof unsub === 'function') unsub(); };
        }, []);
        return null;
    }

    reg.registerPaymentMethod({
        name: NAME,
        label: labelNode,
        ariaLabel: pmData.title || CONFIG.label || '',
        content: h(Content, {}),
        edit: h(Content, {}),
        canMakePayment: function () { return true; },
        supports: { features: pmData.supports || ['products'] }
    });
})(window.ET_BLOCK_PBB);
