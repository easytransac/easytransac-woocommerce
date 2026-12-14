/* global jQuery, Swal, ETAdminAlert */
(function () {
    // —————————————————————————————————————————————
    // 1) Patch de window.alert -> SweetAlert (stoppe la popup native)
    // —————————————————————————————————————————————
    if (!window.__ET_ALERT_PATCHED__) {
        window.__ET_ALERT_PATCHED__ = true;

        var nativeAlert = window.alert;
        window.__ET_LAST_SWAL_MSG__ = '';

        function showSwalOnce(icon, title, text) {
            text = String(text || '');
            if (window.__ET_LAST_SWAL_MSG__ === text) return;
            window.__ET_LAST_SWAL_MSG__ = text;
            Swal.fire({ icon: icon, title: title, text: text });
        }

        window.alert = function (msg) {
            try {
                if (typeof Swal === 'function') {
                    showSwalOnce(
                        'error',
                        (window.ETAdminAlert && ETAdminAlert.errorTitle) || 'Erreur',
                        String(msg || '')
                    );
                    return; // on NE déclenche PAS l’alerte native
                }
            } catch (e) { /* no-op */ }
            nativeAlert.apply(window, arguments); // fallback si Swal pas prêt
        };

        // Expose pour la suite
        window.__ET_showSwalOnce = showSwalOnce;
    }
})();

jQuery(function ($) {
    // —————————————————————————————————————————————
    // 2) Utilitaires
    // —————————————————————————————————————————————
    function isRefundAjaxCall(settings) {
        if (!settings) return false;

        var isAdminAjax = settings.url && settings.url.indexOf('admin-ajax.php') !== -1;
        var data = settings.data;
        var hasRefundAction = false;

        if (typeof data === 'string') {
            hasRefundAction = data.indexOf('action=woocommerce_refund_line_items') !== -1;
        } else if (data && typeof data === 'object') {
            hasRefundAction =
                (data.action && data.action === 'woocommerce_refund_line_items') ||
                (typeof data.get === 'function' && data.get('action') === 'woocommerce_refund_line_items');
        }
        return isAdminAjax && hasRefundAction;
    }

    function parseResponse(xhr) {
        if (!xhr || !xhr.responseText) return null;
        try { return JSON.parse(xhr.responseText); } catch (e) { return null; }
    }

    function errorTextFrom(res) {
        if (!res) return ETAdminAlert.unknownError;
        if (typeof res.data === 'string' && res.data) return res.data;
        if (res.data && res.data.error) return res.data.error;
        if (res.message) return res.message;
        return ETAdminAlert.unknownError;
    }

    function hideNotices() {
        $('.woocommerce-error, .notice-error, .error, .updated, .notice-success').hide();
    }

    // —————————————————————————————————————————————
    // 3) Interception AJAX refund (admin-ajax) + SweetAlert
    // —————————————————————————————————————————————
    $(document).ajaxComplete(function (evt, xhr, settings) {
        if (!isRefundAjaxCall(settings)) return;

        hideNotices(); // empêche l’affichage des bandeaux natifs

        var res = parseResponse(xhr);
        if (res && res.success) {
            window.__ET_showSwalOnce('success', ETAdminAlert.successTitle, ETAdminAlert.successText);
        } else {
            window.__ET_showSwalOnce('error', ETAdminAlert.errorTitle, errorTextFrom(res));
        }
    });

    // —————————————————————————————————————————————
    // 4) Filet de sécu : MutationObserver -> convertit toute notice en SweetAlert
    // —————————————————————————————————————————————
    var observer = new MutationObserver(function (mutations) {
        mutations.forEach(function (m) {
            $(m.target)
                .find('.woocommerce-error, .notice-error, .error, .updated, .notice-success')
                .each(function () {
                    var $n = $(this);
                    if ($n.data('et-swal-handled')) return;
                    $n.data('et-swal-handled', true);

                    var text = $n.text().trim().replace(/\s+/g, ' ');
                    $n.hide(); // masque la notice native
                    var isErr = $n.is('.woocommerce-error, .notice-error, .error');
                    window.__ET_showSwalOnce(
                        isErr ? 'error' : 'success',
                        isErr ? ETAdminAlert.errorTitle : ETAdminAlert.successTitle,
                        text
                    );
                });
        });
    });
    observer.observe(document.body, { childList: true, subtree: true });

    // —————————————————————————————————————————————
    // 5) Si une notice existe déjà au chargement, on la convertit
    // —————————————————————————————————————————————
    $('.woocommerce-error, .notice-error, .error, .updated, .notice-success').each(function () {
        var $n = $(this);
        if ($n.data('et-swal-handled')) return;
        $n.data('et-swal-handled', true);
        var text = $n.text().trim().replace(/\s+/g, ' ');
        $n.hide();
        var isErr = $n.is('.woocommerce-error, .notice-error, .error');
        window.__ET_showSwalOnce(
            isErr ? 'error' : 'success',
            isErr ? ETAdminAlert.errorTitle : ETAdminAlert.successTitle,
            text
        );
    });
});
