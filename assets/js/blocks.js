(function () {
    'use strict';

    var registry = window.wc && window.wc.wcBlocksRegistry;
    var settings = window.wc && window.wc.wcSettings;
    var el = window.wp.element.createElement;
    var useState = window.wp.element.useState;
    var useEffect = window.wp.element.useEffect;
    var decode = window.wp.htmlEntities.decodeEntities;
    var __ = window.wp.i18n.__;

    if (!registry || !settings) {
        return;
    }

    function SavedCards(props) {
        var cards = props.cards;
        var alias = useState(cards.length ? cards[0].alias : '');
        var cvv = useState('');
        var onPaymentSetup = props.eventRegistration.onPaymentSetup;

        useEffect(function () {
            return onPaymentSetup(function () {
                if (alias[0] && !/^\d{3,4}$/.test(cvv[0])) {
                    return { type: 'error', message: __('Enter the security code of the saved card.', 'easytransac') };
                }
                return {
                    type: 'success',
                    meta: { paymentMethodData: { easytransac_alias: alias[0], easytransac_cvv: alias[0] ? cvv[0] : '' } }
                };
            });
        }, [onPaymentSetup, alias[0], cvv[0]]);

        var options = cards.map(function (card) {
            return el('label', { key: card.alias, style: { display: 'block' } },
                el('input', { type: 'radio', name: 'easytransac_alias', value: card.alias, checked: alias[0] === card.alias,
                    onChange: function () { alias[1](card.alias); } }),
                ' ', card.label);
        });
        options.push(el('label', { key: 'new', style: { display: 'block' } },
            el('input', { type: 'radio', name: 'easytransac_alias', value: '', checked: alias[0] === '',
                onChange: function () { alias[1](''); } }),
            ' ', __('Use a new card', 'easytransac')));
        if (alias[0]) {
            options.push(el('label', { key: 'cvv', style: { display: 'block', marginTop: '8px' } },
                __('Security code of the saved card', 'easytransac'), ' ',
                el('input', { type: 'password', inputMode: 'numeric', autoComplete: 'cc-csc', maxLength: 4, value: cvv[0], style: { width: '6em' },
                    onChange: function (e) { cvv[1](e.target.value.replace(/\D/g, '')); } })));
        }

        return el('fieldset', { className: 'easytransac-saved-cards' }, options);
    }

    ['easytransac', 'easytransac-sdd', 'easytransac-paybybank'].forEach(function (name) {
        var data = settings.getSetting(name + '_data', null);
        if (!data) {
            return;
        }
        var title = decode(data.title || '');
        var Content = function (props) {
            var children = [];
            if (data.description) {
                children.push(el('p', { key: 'd' }, decode(data.description)));
            }
            if (data.savedCards && data.savedCards.length) {
                children.push(el(SavedCards, { key: 's', cards: data.savedCards, eventRegistration: props.eventRegistration }));
            }
            return el('div', null, children);
        };

        registry.registerPaymentMethod({
            name: name,
            label: el('span', { style: { display: 'inline-flex', alignItems: 'center', gap: '8px' } },
                data.icon ? el('img', { src: data.icon, alt: '', width: 38, height: 24 }) : null, title),
            ariaLabel: title,
            content: el(Content),
            edit: el(Content),
            canMakePayment: function () { return true; },
            supports: { features: data.supports || ['products'] }
        });
    });
})();
