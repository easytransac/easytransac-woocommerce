jQuery(function ($) {

    /* -------------------------------------------------------------
       1) Harmonisation du label : texte + icônes dans des <span>
    ------------------------------------------------------------- */
    function restructurePaymentLabels() {
        $('#payment .wc_payment_method > label').each(function () {
            const $label = $(this);

            // Éviter de dupliquer si déjà fait
            if ($label.find('.et-pm-label').length) return;

            // Récupère les images et le texte sans images
            const $images = $label.find('img');
            const textOnly = $label
                .clone() // clone du label
                .children('img') // enlève les images
                .remove()
                .end()
                .text()
                .trim();

            // Crée la structure type Blocks
            const $wrapper = $('<span class="et-pm-label"></span>');
            const $text = $('<span class="et-pm-text"></span>').text(textOnly);
            const $icons = $('<span class="et-pm-icons wc-block-components-payment-method__icon-list"></span>');

            // Déplace les images existantes dans le bloc d’icônes
            $images.appendTo($icons);
            $wrapper.append($text).append($icons);

            // Remplace le contenu du label par la nouvelle structure
            $label.empty().append($wrapper);
        });
    }


    /* -------------------------------------------------------------
       2) Fallback JS pour le highlight du mode sélectionné
    ------------------------------------------------------------- */
    function refreshRootSelection() {
        $('#payment .wc_payment_method').each(function () {
            const $li = $(this);
            const checked = $li.find('> input.input-radio').is(':checked');
            $li.toggleClass('is-selected', checked);
        });
    }

    /* -------------------------------------------------------------
       3) Fallback JS pour les cartes enregistrées sélectionnées
    ------------------------------------------------------------- */
    function refreshCardSelection(scope) {
        const $scope = scope ? $(scope) : $(document);
        $scope.find('.et-oc-cards').each(function () {
            $(this).find('li').each(function () {
                const checked = $(this).find('input[type="radio"]').is(':checked');
                $(this).toggleClass('is-oc-checked', checked);
            });
        });
    }


    /* -------------------------------------------------------------
       4) Initialisation au chargement
    ------------------------------------------------------------- */
    restructurePaymentLabels();
    refreshRootSelection();
    refreshCardSelection();


    /* -------------------------------------------------------------
       5) Écoutes sur les changements utilisateur
    ------------------------------------------------------------- */
    $(document).on('change', '#payment input[name="payment_method"]', function () {
        refreshRootSelection();
    });

    $(document).on('change', '.et-oc-cards input[type="radio"]', function () {
        refreshCardSelection($(this).closest('.et-oc-cards'));
    });

    /* -------------------------------------------------------------
       6) Ré-application après mise à jour Ajax du checkout
          (WooCommerce reconstruit parfois la section paiement)
    ------------------------------------------------------------- */
    $(document.body).on('updated_checkout', function () {
        restructurePaymentLabels();
        refreshRootSelection();
        refreshCardSelection();
    });

});
