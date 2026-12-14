(function ($) {
    const configs = [
        {
            id: 'easytransac-unified',
            class: 'custom-easy-injected',
            topLogo: EasytransacGateways.logoEasy,
            bottomLogos: [
                { src: EasytransacGateways.logoCb, alt: 'CB' },
                { src: EasytransacGateways.logoSepa, alt: 'SDD' },
                { src: EasytransacGateways.logoPayBank, alt: 'Pay by bank' }
                

            ]
        },
    ];

    function injectLogos() {
        configs.forEach(config => {
            const item = document.getElementById(config.id);
            if (!item) return;

            const itemText = item.querySelector('.woocommerce-list__item-text');
            if (!itemText || itemText.classList.contains(config.class)) return;

            itemText.classList.add(config.class);

            // Logo haut
            const topLogoDiv = document.createElement('div');
            topLogoDiv.style.marginBottom = '6px';
            topLogoDiv.innerHTML = `<img src="${config.topLogo}" style="height:25px; margin-right: 5px;" alt="Easytransac" class="logo_easy_gateway">`;
            itemText.prepend(topLogoDiv);

            // Logos bas
            const contentSpan = itemText.querySelector('.woocommerce-list__item-content');
            if (contentSpan && config.bottomLogos.length > 0) {
                const bottomDiv = document.createElement('div');
                bottomDiv.style.marginTop = '8px';
                config.bottomLogos.forEach(logo => {
                    const img = document.createElement('img');
                    img.src = logo.src;
                    img.alt = logo.alt;
                    img.style.height = '25px';
                    img.style.marginRight = '5px';
                    bottomDiv.appendChild(img);
                });
                contentSpan.after(bottomDiv);
            }
            $('.logo_easy_gateway').hide();
            $('#easytransac').hide();
            $('#easytransac-sdd').hide();
            $('#easytransac-paybybank').hide();

        });
    }

    // 1. Injecter dès que possible
    document.addEventListener('DOMContentLoaded', injectLogos);

    // 2. Observer les changements dans le DOM (dû à AJAX WooCommerce)
    const targetNode = document.querySelector('#mainform'); // Cœur des blocs de paiements
    if (targetNode) {
        const observer = new MutationObserver((mutationsList, observer) => {
            for (const mutation of mutationsList) {
                if (mutation.type === 'childList') {
                    injectLogos();
                }
            }
        });

        observer.observe(targetNode, {
            childList: true,
            subtree: true
        });
    }
})(jQuery);
