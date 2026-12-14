(function (CONFIG) {
    var reg = (window.wc && window.wc.wcBlocksRegistry) || null;
    var settingsNS = (window.wc && window.wc.wcSettings) || null;
    var el = (window.wp && window.wp.element) || null;
    if (!reg || !settingsNS || !el || !CONFIG) return;

    var h = el.createElement;
    var NAME = CONFIG.name;      // ex: 'easytransac-sepa'
    var SUB = CONFIG.subkey;    // 'sepa'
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
        // Émission vers le backend
        el.useEffect(function () {
            if (!props || !props.eventRegistration) return;
            var onPaymentSetup = props.eventRegistration.onPaymentSetup;
            if (typeof onPaymentSetup !== 'function') return;
            var responseTypes = (props.emitResponse && props.emitResponse.responseTypes) || {};
            var unsub = onPaymentSetup(function () {
                return {
                    type: responseTypes.SUCCESS || 'success',
                    meta: { paymentMethodData: { easytransac_unified_method: SUB } } // <— utilise SUB
                };
            });
            return function () { if (typeof unsub === 'function') unsub(); };
        }, []);
        return null;
    }

    reg.registerPaymentMethod({
        name: NAME,                                   // <— pas ET_BLOCK.name
        label: labelNode,
        ariaLabel: pmData.title || CONFIG.label || '',// <— pas ET_BLOCK.label
        content: h(Content, {}),
        edit: h(Content, {}),
        canMakePayment: function () { return true; },
        supports: { features: pmData.supports || ['products'] }
    });
})(window.ET_BLOCK_SEPA);
