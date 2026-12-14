(function () {
    'use strict';

    var config = window.easytransacDropin;
    var container = document.getElementById('easytransac-dropin');
    if (!config || !container) {
        return;
    }

    function fail() {
        container.textContent = config.error;
    }

    if (!window.EasyDropin) {
        fail();
        return;
    }

    window.EasyDropin.init({ token: config.token, container: container, hideUnsupported: true })
        .then(function (dropin) {
            dropin.on('paymentSuccess', function (event) {
                if (event && event.redirect) {
                    return;
                }
                window.location.href = config.returnUrl;
            });
            dropin.on('paymentPending', function (event) {
                if (event && event.redirect) {
                    window.location.href = event.redirect;
                }
            });
            dropin.on('error', function () {
                container.insertAdjacentText('beforeend', config.error);
            });
        })
        .catch(fail);
})();
