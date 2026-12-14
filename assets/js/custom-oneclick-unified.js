jQuery(function ($) {
    function getAliasSelector() {
        if (window.ET_CARD_CTX && ET_CARD_CTX.name) {
            return 'input[name="' + ET_CARD_CTX.name + '_oc"], input[name="' + ET_CARD_CTX.name + '_oc_alias"]';
        }

        return 'input[name="easytransac_oc"], input[name="easytransac_oc_alias"], input[name="easytransac-unified_oc_alias"]';
    }

    function syncOneClickUi($scope) {
        var aliasSelector = getAliasSelector();
        var $cards = $scope.find('ul.et-oc-cards');

        if (!$cards.length) {
            return;
        }

        $cards.each(function () {
            var $list = $(this);
            var $container = $list.closest('.et-oc-block, .et-oneclick');
            var $button = $container.find('.et-oc-actions button');
            var hasSelection = $list.find(aliasSelector + ':checked').length > 0;

            if ($button.length) {
                $button.toggle(hasSelection);
            }
        });
    }

    $(document).on('change', getAliasSelector(), function () {
        syncOneClickUi($(document.body));
    });

    $(document).on('click', '.et-oc-actions button', function () {
        var $container = $(this).closest('.et-oc-block, .et-oneclick');
        $container.find(getAliasSelector()).prop('checked', false).trigger('change');
        syncOneClickUi($container);

        setTimeout(function () {
            $('.wc-block-components-checkout-place-order-button').trigger('click');
        }, 300);
    });

    var observer = new MutationObserver(function () {
        syncOneClickUi($(document.body));
    });

    observer.observe(document.body, {
        childList: true,
        subtree: true
    });

    syncOneClickUi($(document.body));
});
