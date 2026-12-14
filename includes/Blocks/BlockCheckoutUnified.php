<?php
namespace EasyTransacWoo\Blocks;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use EasyTransacWoo\Gateway\UnifiedGateway;

/**
 * Intégration WooCommerce Blocks pour le module unifié EasyTransac.
 *
 * Cette classe enregistre la méthode de paiement « unifiée » côté Blocks,
 * expose les scripts nécessaires et fournit les données (titre, description,
 * sous-méthodes, méta…) au front.
 */
final class BlockCheckoutUnified extends AbstractPaymentMethodType
{
    /**
     * Identifiant déclaré côté Blocks (doit correspondre à l'ID du gateway).
     *
     * @var string
     */
    protected $name = UnifiedGateway::ID; // "easytransac-unified"

    /**
     * Instance de la passerelle « classique » pour réutiliser titre, description,
     * capacités et logique d’éligibilité.
     *
     * @var \EasyTransacWoo\Gateway\UnifiedGateway
     */
    private $gateway;

    /**
     * Initialise l’intégration Blocks.
     *
     * Charge les réglages stockés par WooCommerce pour ce gateway et instancie
     * la passerelle « classique » afin de réutiliser sa configuration.
     *
     * @return void
     */
    public function initialize()
    {
        // Charge les réglages stockés par WooCommerce pour ce gateway
        $this->settings = get_option('woocommerce_' . UnifiedGateway::ID . '_settings', []);

        // Instancie la passerelle "classique" pour réutiliser titre, description, supports, etc.
        $this->gateway = new UnifiedGateway();
    }

    /**
     * Indique si la méthode de paiement doit être active côté Blocks.
     *
     * Déféré à la logique de la passerelle si disponible (méthode is_available()).
     * À défaut, vérifie si la méthode est activée ainsi qu’au moins une sous-méthode
     * (CB, SEPA ou Pay by Bank).
     *
     * @return bool True si la méthode est active/affichable, sinon false.
     */
    public function is_active()
    {
        // Laisse la logique au gateway (enabled + au moins une sous-méthode active, etc.)
        if (method_exists($this->gateway, 'is_available')) {
            return (bool) $this->gateway->is_available();
        }

        // Fallback si pas de is_available() custom :
        $enabled = $this->settings['enabled']     ?? 'no';
        $card    = $this->settings['enable_card'] ?? 'no';
        $sepa    = $this->settings['enable_sepa'] ?? 'no';
        $pbb     = $this->settings['enable_pbb']  ?? 'no';

        return ('yes' === $enabled) && ('yes' === $card || 'yes' === $sepa || 'yes' === $pbb);
    }

    /**
     * Enregistre et retourne le handle du script JS utilisé par Blocks côté checkout.
     *
     * Déclare le script, localise quelques chaînes (fallback) et met en place la
     * traduction via `wp_set_script_translations` si disponible.
     *
     * @return string[] Tableau des handles de scripts à charger (au minimum un handle).
     */
    public function get_payment_method_script_handles() {

        // 1) Si ce n’est pas une page Checkout Blocks → ne charge rien
        if ( ! function_exists('wc_is_checkout_block_page') || ! wc_is_checkout_block_page() ) {
            return [];
        }

        // 2) JS principal pour le Checkout Blocks (React)
        wp_register_script(
            'wc-easytransac-unified-blocks',
            plugins_url('assets/js/checkout-unified.js', EASYTRANSAC_MAIN_FILE),
            [ 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-i18n', 'wc-blocks-checkout' ],
            '1.1.6',
            true
        );

        // 3) (optionnel) petit JS d’appoint pour le Blocks
        wp_register_script(
            'wc-easytransac-unified-blocks-js',
            plugin_dir_url(EASYTRANSAC_MAIN_FILE) . 'assets/js/custom-oneclick-unified.js',
            [ 'jquery' ],
            '1.0.0',
            true
        );

        wp_localize_script('wc-easytransac-unified-blocks', 'i18n', [
            'saved'   => __('Saved cards', 'easytransac_woocommerce'),
            'useNew'  => __('Use a new card', 'easytransac_woocommerce'),
            'loading' => __('Loading…', 'easytransac_woocommerce'),
            'none'    => __('No saved cards', 'easytransac_woocommerce'),
            'dropinLoading' => __('Loading secure payment form...', 'easytransac_woocommerce'),
            'dropinPending' => __('Drop-in checkout initialization will be available after the session endpoint is connected.', 'easytransac_woocommerce'),
            'dropinError'   => __('The card payment form could not be initialized. Please try again or choose another payment method.', 'easytransac_woocommerce'),
        ]);

        if ( function_exists('wp_set_script_translations') ) {
            wp_set_script_translations('wc-easytransac-unified-blocks', 'easytransac_woocommerce');
        }

        // On ne retourne les handles que sur un Checkout Blocks
        return [ 'wc-easytransac-unified-blocks', 'wc-easytransac-unified-blocks-js' ];
    }

    /**
     * Fournit les données de configuration envoyées au front (WooCommerce Blocks).
     *
     * Structure de retour (principales clés) :
     * - title (string)       : Titre affiché côté front.
     * - description (string) : Description affichée côté front.
     * - supports (string[])  : Capacités supportées (ex. "products").
     * - submethods (array)   : Liste des sous-méthodes activées (clé => libellé).
     * - meta (array)         : Métadonnées par sous-méthode (icône, description HTML, etc.).
     * - oneclick (bool|array): Info One-Click (attention : selon le code, peut être un bool ou un tableau).
     * - listcards_url (string): URL d’API listant les cartes (si one-click actif).
     *
     * @global \WC_Payment_Gateways wc()
     * @return array<string,mixed> Tableau associatif de données pour l’intégration Blocks.
     */
    public function get_payment_method_data()
    {
        $gw = wc()->payment_gateways()->payment_gateways()[UnifiedGateway::ID] ?? null;

        $data = [
            'title'       => $gw ? $gw->get_option('title', 'Easytransac') : 'EasyTransac',
            'description' => $gw ? $gw->get_option('description', '') : '',
            'supports'    => $this->get_supported_features() ?: ['products'],
            'submethods'  => [],
            'meta'        => [],
            // ⬇️ expose One-Click à JS (Blocks)
            'oneclick'    => [
                'enabled' => $gw ? ('yes' === $gw->get_option('oneclick_card', 'no')) : false,
                'listUrl' => add_query_arg(['wc-api' => 'easytransac', 'listcards' => 1], home_url('/')),
                'i18n'    => [
                    'saved'   => __('Saved cards', 'easytransac_woocommerce'),
                    'useNew'  => __('Use a new card', 'easytransac_woocommerce'),
                    'loading' => __('Loading…', 'easytransac_woocommerce'),
                    'none'    => __('No saved cards', 'easytransac_woocommerce'),
                ],
            ],
        ];

        if ($gw) {
            $base = plugins_url('assets/admin/icons/', EASYTRANSAC_MAIN_FILE);

            if ('yes' === $gw->get_option('enable_card', 'yes')) {
                $environment = $gw->get_option('card_environment', 'production');
                $environment = in_array($environment, ['sandbox', 'production'], true) ? $environment : 'production';
                $providers = ['card'];
                if ('yes' === $gw->get_option('apple_pay', 'no')) {
                    $providers[] = 'applepay';
                }
                if ('yes' === $gw->get_option('google_pay', 'no')) {
                    $providers[] = 'googlepay';
                }

                $data['submethods']['card'] = __('Credit card', 'easytransac_woocommerce');
                $data['meta']['card'] = [
                    'icon' => $base . 'cbs_all.svg',
                    'desc' => __('Use your credit card to pay.', 'easytransac_woocommerce'),
                ];
                $data['dropin'] = [
                    'enabled'     => 'dropin' === $gw->get_option('card_integration', 'redirect'),
                    'environment' => $environment,
                    'scriptUrl'   => $environment === 'sandbox'
                        ? 'https://sandbox.easytransac.com/api/js/dropin.js'
                        : 'https://www.easytransac.com/api/js/dropin.js',
                    'providers'   => array_values(array_unique($providers)),
                    'i18n'        => [
                        'loading' => __('Loading secure payment form...', 'easytransac_woocommerce'),
                        'pending' => __('Drop-in checkout initialization will be available after the session endpoint is connected.', 'easytransac_woocommerce'),
                        'error'   => __('The card payment form could not be initialized. Please try again or choose another payment method.', 'easytransac_woocommerce'),
                        'walletNotice' => __('Apple Pay and Google Pay appear only when the production domain has been validated with Easytransac support and the device/browser supports the wallet.', 'easytransac_woocommerce'),
                    ],
                ];
            }

            if ('yes' === $gw->get_option('enable_sepa', 'yes')) {
                $data['submethods']['sepa'] = __('SEPA Direct Debit', 'easytransac_woocommerce');
                $data['meta']['sepa'] = [
                    'icon' => $base . 'sepa.svg',
                    'desc' => __('Use your IBAN to pay.', 'easytransac_woocommerce'),
                ];
            }

            if ('yes' === $gw->get_option('enable_pbb', 'yes')) {
                $data['submethods']['pbb']  = __('Instant transfer', 'easytransac_woocommerce');
                $data['meta']['pbb'] = [
                    'icon' => $base . 'paybybank.svg',
                    'desc' => __('Pay directly from your bank', 'easytransac_woocommerce'),
                ];
            }

            // ➜ NEW: activer One-Click et donner l’URL listcards
            // NOTE : Ici, on écrase la clé `oneclick` définie plus haut (tableau) par un booléen.
            // Si tu veux un format stable, garde soit le tableau, soit le bool + `listcards_url`.
            $data['oneclick']      = ('yes' === $gw->get_option('oneclick_card', 'no'));
            $data['listcards_url'] = add_query_arg(['wc-api' => 'easytransac', 'listcards' => 1], home_url('/'));
        }

        return $data;
    }

    /**
     * Expose les fonctionnalités supportées par la passerelle.
     *
     * Retourne directement la propriété `$supports` de la passerelle si elle est un tableau,
     * sinon un tableau vide.
     *
     * @return string[] Tableau de fonctionnalités supportées (ex. ['products']).
     */
    public function get_supported_features(): array
    {
        return is_array($this->gateway->supports) ? $this->gateway->supports : [];
    }
}
