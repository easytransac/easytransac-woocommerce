jQuery(function ($) {

    // --- Helpers ---------------------------------------------------------------
    function hasOcAlias() {
        return $('input[name="et_oc_alias"], select[name="et_oc_alias"]').length > 0;
    }
    function hasDropinBox() {
        return $('.payment_method_easytransac .et-dropin-checkout').length > 0;
    }
    function isGatewayEasyTransac() {
        return $('input[name="payment_method"]:checked').val() === 'easytransac';
    }
    function setHiddenOneClick(alias) {
        // attendus côté PHP d'après ton HTML
        const $isOneClick = $('input[name="is_oneclick"]');
        const $alias = $('input[name="oneclick_alias"]');

        if (alias) {
            $isOneClick.val('1');
            $alias.val(alias);
        } else {
            $isOneClick.val('');
            $alias.val('');
        }
    }
    function toggleEasytransacBox() {
        const show = isGatewayEasyTransac() && (hasOcAlias() || hasDropinBox());
        $('.payment_method_easytransac')[show ? 'show' : 'hide']();
    }

    // --- Initial toggle & bindings --------------------------------------------
    function bindEventsOnce() {
        // Changement de méthode de paiement
        $(document).on('change', 'input[name="payment_method"]', toggleEasytransacBox);

        // Sélection d’un alias (radio)
        $(document).on('change', 'input[name="et_oc_alias"], select[name="et_oc_alias"]', function () {
            var alias = $(this).is('select') ? $(this).val() : ($(this).is(':checked') ? $(this).val() : '');
            setHiddenOneClick(alias);
            $('.et-oc-actions .et-oc-use-new').toggle(!!alias);
            toggleEasytransacBox();
        });

        // Clic “Utiliser une nouvelle carte”
        $(document).on('click', '.et-oc-actions .et-oc-use-new', function (e) {
            e.preventDefault();
            if (hasDropinBox()) {
                setHiddenOneClick('');
                return;
            }
            // On "reset" le mode one-click
            $('input[name="et_oc_alias"]').prop('checked', false);
            $('select[name="et_oc_alias"]').val('');
            setHiddenOneClick('');
            // On peut cacher le bouton et déclencher le paiement si c’est ton flow
            $(this).hide();
            setTimeout(function () {
                $('input[name="woocommerce_checkout_place_order"]').click();
                //$('.wc-block-components-checkout-place-order-button').trigger('click');
            }, 300);
        });

        // Hide radios de sous-méthodes si tu le souhaites
        $('.et-submethod-line input[type="radio"]').hide();
    }

    // --- MutationObserver : attendre l’injection du bloc ----------------------
    const observer = new MutationObserver(function () {
        // Le bloc est présent quand la liste de cartes arrive
        if ($('ul.et-oc-cards, select.et-oc-select').length > 0 || $('.et-dropin-checkout').length > 0 || $('.payment_method_easytransac').length > 0) {
            // Nettoyage éventuel d’un ancien bloc
            $('.payment_method_easytransac-unified').remove();

            // Premier toggle à l’instant T
            toggleEasytransacBox();

            // On garde l’observer actif car Woo rafraîchit souvent le DOM (coupons, frais, etc.)
            // => Pas de disconnect ici.
        }
    });

    observer.observe(document.body, { childList: true, subtree: true });

    // Bind standards
    bindEventsOnce();

    // Toggle au load
    toggleEasytransacBox();

    // Re-toggle à chaque refresh checkout WooCommerce
    $(document.body).on('updated_checkout', function () {
        toggleEasytransacBox();
    });
});
