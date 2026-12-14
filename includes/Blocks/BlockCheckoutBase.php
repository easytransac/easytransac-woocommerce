<?php
namespace EasyTransacWoo\Blocks;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use EasyTransacWoo\Gateway\UnifiedGateway;

/**
 * Base integration for WooCommerce Blocks per submethod.
 * Each concrete class sets $name, $subkey, $title.
 */
abstract class BlockCheckoutBase extends AbstractPaymentMethodType {
    protected $name;   // ex: easytransac-unified-card
    protected $subkey; // 'card' | 'sepa' | 'pbb'
    protected $title;
    protected $settings = [];
    /** NEW: reuse gateway supports like subscriptions, refunds, etc. */
    protected $gateway;

    public function initialize() {
        // Read unified settings
        $unifiedId = defined('EasyTransacWoo\\Gateway\\UnifiedGateway::ID') ? UnifiedGateway::ID : 'easytransac-unified';
        $this->settings = get_option('woocommerce_' . $unifiedId . '_settings', []);

        // NEW: instantiate to reuse supported features
        $this->gateway = new UnifiedGateway();
    }

    public function is_active() {
        $enabled = ('yes' === ($this->settings['enabled'] ?? 'no'));
        $sub     = ('yes' === ($this->settings['enable_' . $this->subkey] ?? 'no'));
        return $enabled && $sub;
    }

    public function get_payment_method_script_handles() {
        $version = defined('EASYTRANSAC_VERSION') ? \EASYTRANSAC_VERSION : '1.0.2';
        $main    = defined('EASYTRANSAC_MAIN_FILE') ? \EASYTRANSAC_MAIN_FILE : __FILE__;
        $handle  = 'wc-easytransac-' . $this->subkey; // ex: wc-easytransac-card

        // 1) Script JS spécifique (card|sepa|pbb)
        wp_register_script(
            $handle,
            plugins_url('assets/js/checkout-submethod-' . $this->subkey . '.js', $main),
            [ 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-i18n', 'wc-blocks-checkout' ],
            $version,
            true
        );

        // 2) Config par sous-méthode
        $supports = is_array($this->gateway->supports) ? array_values($this->gateway->supports) : ['products'];
        $config   = [
            'name'     => $this->name,    // ex. easytransac-card
            'label'    => $this->title,   // ex. Carte bancaire
            'subkey'   => $this->subkey,  // 'card'|'sepa'|'pbb'
            'saved' => __('Saved cards', 'easytransac_woocommerce'), 
            'useNew' => __('Use a new card', 'easytransac_woocommerce'), 
            'loading' => __('Loading…', 'easytransac_woocommerce'), 
            'none' => __('No saved cards', 'easytransac_woocommerce'),
            'supports' => $supports,
            'oneclick' => [
                'enabled' => ('card' === $this->subkey) && ('yes' === ($this->settings['oneclick_card'] ?? 'no')),
                'listUrl' => add_query_arg(['wc-api' => 'easytransac', 'listcards' => 1], home_url('/')),
            ],
        ];

        if ($this->subkey === 'card') {
            $environment = $this->settings['card_environment'] ?? 'production';
            $environment = in_array($environment, ['sandbox', 'production'], true) ? $environment : 'production';
            $providers = ['card'];
            if ('yes' === ($this->settings['apple_pay'] ?? 'no')) {
                $providers[] = 'applepay';
            }
            if ('yes' === ($this->settings['google_pay'] ?? 'no')) {
                $providers[] = 'googlepay';
            }

            $config['dropin'] = [
                'enabled'     => 'dropin' === ($this->settings['card_integration'] ?? 'redirect'),
                'environment' => $environment,
                'scriptUrl'   => $environment === 'sandbox'
                    ? 'https://sandbox.easytransac.com/api/js/dropin.js'
                    : 'https://www.easytransac.com/api/js/dropin.js',
                'sessionUrl'  => admin_url('admin-ajax.php'),
                'nonce'       => wp_create_nonce('easytransac_dropin_session'),
                'providers'   => array_values(array_unique($providers)),
                'billingDefaults' => $this->getDropinBillingDefaults(),
                'i18n'        => [
                    'loading' => __('Loading secure payment form...', 'easytransac_woocommerce'),
                    'waitingEmail' => __('Enter your billing email address to load the secure payment form.', 'easytransac_woocommerce'),
                    'waitingBilling' => __('Enter your billing details to load the secure payment form.', 'easytransac_woocommerce'),
                    'pending' => __('Drop-in checkout session is ready. The payment form renderer will be connected next.', 'easytransac_woocommerce'),
                    'error'   => __('The card payment form could not be initialized. Please try again or choose another payment method.', 'easytransac_woocommerce'),
                    'walletNotice' => __('Apple Pay and Google Pay appear only when the production domain has been validated with Easytransac support and the device/browser supports the wallet.', 'easytransac_woocommerce'),
                ],
            ];
        }

        // 3) Variable unique AVANT le fichier : ET_BLOCK_CARD / _SEPA / _PBB
        $var = 'ET_BLOCK_' . strtoupper($this->subkey);
        wp_add_inline_script(
            $handle,
            'window.' . $var . ' = ' . wp_json_encode($config) . ';',
            'before'
        );

        // 6) Script jQuery annexe — UNIQUEMENT pour CARD (one-click)
        $handles = [ $handle ];
        if ( $this->subkey === 'card' ) {
            $jq_handle = $handle . '-ux';
            wp_register_script(
                $jq_handle,
                plugins_url('assets/js/custom-oneclick-unified.js', $main),
                [ 'jquery' ],
                $version,
                true
            );
            // Passe le NAME pour cibler le bon name d’input côté JS
            wp_localize_script($jq_handle, 'ET_CARD_CTX', [
                'name' => $this->name, // ex. easytransac-card
            ]);
            $handles[] = $jq_handle;
        }

        return $handles;
    }

    private function getDropinBillingDefaults(): array {
        $defaults = [
            'billing_email' => '',
            'billing_first_name' => '',
            'billing_last_name' => '',
            'billing_company' => '',
            'billing_address_1' => '',
            'billing_address_2' => '',
            'billing_city' => '',
            'billing_state' => '',
            'billing_postcode' => '',
            'billing_country' => '',
            'billing_phone' => '',
        ];

        $customer = function_exists('WC') ? WC()->customer : null;
        foreach ($defaults as $field => $value) {
            $method = 'get_' . $field;
            if ($customer && method_exists($customer, $method)) {
                $defaults[$field] = (string) $customer->$method();
            }
        }

        $user_id = get_current_user_id();
        if ($user_id > 0) {
            foreach ($defaults as $field => $value) {
                if (trim((string) $value) === '') {
                    $defaults[$field] = (string) get_user_meta($user_id, $field, true);
                }
            }

            if ($defaults['billing_email'] === '') {
                $user = get_userdata($user_id);
                if ($user && !empty($user->user_email)) {
                    $defaults['billing_email'] = (string) $user->user_email;
                }
            }
        }

        return array_map('wc_clean', $defaults);
    }

    // Dans ta classe Blocks (ex: BlockCheckoutCard/Sepa/Pbb)
    private function get_icons_for_subkey(): array {
        $base = plugin_dir_url(EASYTRANSAC_MAIN_FILE) . 'assets/admin/icons/';

        switch ($this->subkey) {
            case 'card':
                return [
                    [ 'src' => $base . 'cbs_all.svg',    'alt' => __( 'Credit card', 'easytransac_woocommerce' ) ],
                    // ajoute ce que tu veux : amex.svg, applepay.svg, etc.
                ];
            case 'sepa':
                return [
                    [ 'src' => $base . 'sepa.svg', 'alt' => 'SEPA' ],
                ];
            case 'pbb':
                return [
                    [ 'src' => $base . 'paybybank.svg', 'alt' => 'Pay by Bank' ],
                ];
            default:
                return [
                    [ 'src' => $base . 'icon.png', 'alt' => 'EasyTransac' ],
                ];
        }
    }


    /** Data for Blocks header (label + icon + supports) */
    public function get_payment_method_data() {
        $supports = is_array($this->gateway->supports) ? array_values($this->gateway->supports) : ['products'];
        return [
            'title'    => $this->title,
            'icons'    => $this->get_icons_for_subkey(), // <-- plusieurs icônes
            'supports' => $supports,
        ];
    }
}
