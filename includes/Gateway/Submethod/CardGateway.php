<?php
namespace EasyTransacWoo\Gateway\Submethod;

use EasyTransacWoo\Gateway\UnifiedGateway;

if ( ! defined('ABSPATH') ) { exit; }

/**
 * Passerelle "proxy" Carte (CB/Visa/Mastercard) s'appuyant sur la passerelle unifiée.
 *
 * Cette classe :
 * - Force la sous-méthode `card` tout en réutilisant la configuration de l'unifiée.
 * - Expose les champs One-Click côté front si activés.
 * - Gère l'icônographie, les assets front et le routage du paiement.
 *
 * @package EasyTransacWoo
 */
class CardGateway extends UnifiedGateway
{
    /**
     * Identifiant historique de la gateway (WooCommerce).
     * @var string
     */
    const ID = 'easytransac';

    /**
     * Sous-méthode forcée pour ce proxy.
     * @var string
     */
    const FORCED_SUB = 'card';

    /**
     * Constructeur : prépare l'ID, le titre, les supports, les assets et l'icône.
     *
     * Réutilise les réglages stockés par la passerelle unifiée pour l'affichage
     * et le comportement de paiement.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();

        $this->id           = self::ID;
        $this->method_title = __( 'Credit card', 'easytransac_woocommerce' );

        // Réutilise les réglages unifiés
        $this->settings     = get_option('woocommerce_easytransac-unified_settings', []);

        // Titre côté front
        $this->title        = $this->method_title;

        // Support /order-pay
        $this->supports = array_unique(array_merge(
            (array) ($this->supports ?? []),
            ['pay_for_order']
        ));

        // On rend nos champs (zone One-Click)
        $this->has_fields = true;

        // Assets front
        add_action('wp_enqueue_scripts', [ $this, 'enqueue_proxy_assets' ]);
        add_action('wp_ajax_easytransac_dropin_session', [ $this, 'ajax_dropin_session' ]);
        add_action('wp_ajax_nopriv_easytransac_dropin_session', [ $this, 'ajax_dropin_session' ]);

        // Icônes
        add_filter('woocommerce_gateway_icon', [ $this, 'gateway_icon' ], 10, 2);
    }

    /**
     * Retourne la sous-méthode postée/forcée pour ce proxy.
     *
     * @return string 'card'
     */
    protected function getPostedSubmethod(): string
    {
        return self::FORCED_SUB;
    }

    /**
     * Rendu des champs de paiement (bloc One-Click si activé).
     *
     * Sortie HTML directe via echo (attendu par WooCommerce).
     *
     * @return void
     */
    public function payment_fields()
    {
        if ('dropin' === $this->get_option('card_integration', 'redirect')) {
            $has_wallet = 'yes' === $this->get_option('apple_pay', 'no') || 'yes' === $this->get_option('google_pay', 'no');
            echo '<div class="et-dropin-checkout" data-state="loading">';
            echo '  <div class="et-dropin-loading" role="status" aria-live="polite">';
            echo '    <span class="et-dropin-spinner" aria-hidden="true"></span>';
            echo '    <span>' . esc_html__('Loading secure payment form...', 'easytransac_woocommerce') . '</span>';
            echo '  </div>';
            echo '  <div class="et-dropin-mount" hidden></div>';
            echo '  <div class="et-dropin-error" role="alert" hidden></div>';
            if ($has_wallet) {
                echo '  <p class="et-dropin-wallet-note">' . esc_html__(
                    'Apple Pay and Google Pay appear only when the production domain has been validated with Easytransac support and the device/browser supports the wallet.',
                    'easytransac_woocommerce'
                ) . '</p>';
            }
            echo '</div>';
            return;
        }

        if (
            'dropin' !== $this->get_option('card_integration', 'redirect')
            && 'yes' === $this->get_option('oneclick_card', 'no')
        ) {
            echo '<div class="et-oc-head">' . esc_html__('Saved cards', 'easytransac_woocommerce') .'</div>';
            echo '<div class="et-oneclick" style="margin:.5em 0">';
            echo '  <input type="hidden" name="is_oneclick" value="">';
            echo '  <input type="hidden" name="oneclick_alias" value="">';
            echo '  <div class="et-oc-list" aria-live="polite"></div>';
            // actions (affichées quand une carte est sélectionnée)
            echo '  <div class="et-oc-actions">';
            echo '    <button type="button" class="button et-oc-use-new">'
                    . esc_html__('Use a new card', 'easytransac_woocommerce') .
                '</button>';
            echo '  </div>';
            echo '</div>';
        }
    }

    /**
     * Enqueue des assets front pour le proxy (JS One-Click + inline boot).
     *
     * Ne charge que sur la page de checkout si l'option One-Click est active.
     *
     * @return void
     */
    public function enqueue_proxy_assets()
    {
        if ( ! function_exists('is_checkout') || ! is_checkout() ) return;

        if ('dropin' === $this->get_option('card_integration', 'redirect')) {
            wp_enqueue_script(
                'et-dropin-classic',
                plugins_url('assets/js/classic-checkout/dropin-checkout.js', EASYTRANSAC_MAIN_FILE),
                ['jquery'],
                '1.0.0',
                true
            );

            $environment = $this->get_option('card_environment', 'production');
            $environment = in_array($environment, ['sandbox', 'production'], true) ? $environment : 'production';
            $providers = ['card'];
            if ('yes' === $this->get_option('apple_pay', 'no')) {
                $providers[] = 'applepay';
            }
            if ('yes' === $this->get_option('google_pay', 'no')) {
                $providers[] = 'googlepay';
            }

            wp_localize_script('et-dropin-classic', 'ET_DROPIN_CLASSIC', [
                'enabled'     => true,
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
            ]);
        }

        if ('yes' === $this->get_option('oneclick_card', 'no')) {
            wp_enqueue_script(
                'et-oneclick-unified',
                plugins_url('assets/js/oneclick-unified.js', EASYTRANSAC_MAIN_FILE),
                ['jquery'],
                '1.0.0',
                true
            );
            wp_localize_script('et-oneclick-unified', 'ET_ONECLICK', [
                'listUrl' => add_query_arg(['wc-api' => 'easytransac', 'listcards' => 1], home_url('/')),
                'i18n'    => [
                    'loading' => __('Loading…', 'easytransac_woocommerce'),
                    'saved'   => __('Saved cards', 'easytransac_woocommerce'),
                    'use'     => __('Use this card', 'easytransac_woocommerce'),
                    'new'     => __('Use a new card', 'easytransac_woocommerce'),
                ],
            ]);

            // Boot robuste (updated_checkout / change / payment_method_selected)
            $selector = '.payment_method_' . esc_js(self::ID);

            // JS en NOWDOC : pas d'interpolation de $ par PHP
            $inline = <<<'JS'
            (function($){
            var SEL_WRAP   = '__SEL__';
            var SEL_BOX    = SEL_WRAP + ' .payment_box:visible .et-oneclick';
            var SEL_LIST   = SEL_BOX  + ' .et-oc-list';
            var SEL_BTNNEW = SEL_BOX  + ' .et-oc-use-new';

            function setAlias($box, alias){
                $box.find('input[name="is_oneclick"]').val(alias ? '1' : '');
                $box.find('input[name="oneclick_alias"]').val(alias || '');
                $box.find('select[name="et_oc_alias"]').val(alias || '');
                // toggle bouton
                $box.find('.et-oc-actions').toggle(!!alias);
                // marquer visuellement la sélection si possible
                var $items = $(SEL_LIST + ' [data-alias]');
                $items.removeClass('is-selected').attr('aria-checked','false');
                if (alias) {
                  $items.filter('[data-alias="'+ alias +'"]').addClass('is-selected').attr('aria-checked','true');
                }
            }

            function attachHandlers($box){
                // 1) Sélection d'une carte (fallback générique si la lib ne déclenche pas d'event)
                $(document).off('click.etOC', SEL_LIST + ' [data-alias]').on('click.etOC', SEL_LIST + ' [data-alias]', function(e){
                  var alias = $(this).attr('data-alias');
                  if (!alias) return;
                  setAlias($box, alias);
                });

                // 2) Event éventuel émis par ta lib (si existant)
                $(document).off('et_oneclick_selected.etOC').on('et_oneclick_selected.etOC', function(e, payload){
                  if (!payload) return;
                  setAlias($box, payload.alias || '');
                });

                // 3) Bouton "Pay with a new card"
                $(document).off('click.etOCnew', SEL_BTNNEW).on('click.etOCnew', SEL_BTNNEW, function(){
                  setAlias($box, '');
                });
            }

            function bootOC(){
                var $box = $(SEL_BOX);
                if (!$box.length) return;

                // Boot de la liste (une seule fois par refresh)
                if (!$box.data('booted')) {
                  $(document).trigger('et_oneclick_boot', {
                      mount: $box.find('.et-oc-list'),
                      listUrl: (window.ET_ONECLICK && ET_ONECLICK.listUrl) ? ET_ONECLICK.listUrl : ''
                  });
                  $box.data('booted', true);
                }

                // Attacher les handlers à chaque apparition
                attachHandlers($box);
            }

            // 1) Chargement initial
            $(document).ready(bootOC);

            // 2) Quand Woo rafraîchit le checkout
            $(document.body).on('updated_checkout', function(){
                $(SEL_WRAP + ' .et-oneclick').removeData('booted');
                bootOC();
            });

            // 3) Changement de moyen de paiement
            $(document).on('change', 'input[name="payment_method"]', function(){
                $(SEL_WRAP + ' .et-oneclick').removeData('booted');
                bootOC();
            });

            // 4) Certains thèmes envoient cet event
            $(document.body).on('payment_method_selected', bootOC);
            })(jQuery);
            JS;

            // Injecter le sélecteur PHP dans le JS
            $inline = str_replace('__SEL__', $selector, $inline);

            // Ajouter le script inline
            wp_add_inline_script('et-oneclick-unified', $inline, 'after');
        }
    }

    /**
     * Filtre l'icône de la gateway pour afficher CB/Visa/Mastercard.
     *
     * @param string $icon       HTML actuel de l'icône.
     * @param string $gateway_id Identifiant de la passerelle filtrée.
     * @return string HTML final de l'icône (inchangé si autre gateway).
     */
    public function gateway_icon($icon, $gateway_id)
    {
        if ($gateway_id !== self::ID) return $icon;
        $base = trailingslashit(plugins_url('assets/admin/icons/', EASYTRANSAC_MAIN_FILE));
        return sprintf(
            ' <img src="%1$scbs_all.svg" alt="CB" />',
            esc_url($base)
        );
    }

    /**
     * Traite le paiement : mémorise la sous-méthode et délègue au moteur unifié.
     *
     * @param int|string $order_id Identifiant de la commande.
     * @return array<string,mixed> Tableau attendu par WooCommerce (ex. ['result' => 'success', 'redirect' => '...']).
     */
    public function process_payment( $order_id )
    {
        // Mémoriser la sous-méthode
        update_post_meta( $order_id, \EasyTransacWoo\Gateway\UnifiedGateway::META_SUBMETHOD, 'card' );

        if ( $order = wc_get_order( $order_id ) ) {
            $this->applyConcreteGatewayToOrder( $order, 'card' );
        }
        return $this->dep('card')->processPaymentByOperationType( $order_id, 'payment' );
    }

    /**
     * Détermine la disponibilité de la méthode en fonction des réglages unifiés.
     *
     * @return bool True si disponible, sinon false.
     */
    public function is_available()
    {
        $settings = get_option('woocommerce_easytransac-unified_settings', []);
        if ( ('yes' !== ($settings['enabled'] ?? 'no')) ) return false;
        if ( 'yes' !== ($settings['enable_card'] ?? 'no') ) return false;
        return \WC_Payment_Gateway::is_available();
    }

    /**
     * Redirige la page d'options de ce proxy vers la page de réglages unifiés.
     *
     * @return void
     */
    public function admin_options()
    {
        wp_safe_redirect( admin_url('admin.php?page=wc-settings&tab=checkout&section=easytransac-unified') );
        exit;
    }

    /**
     * Creates an EasyTransac Drop-in session for the current checkout cart.
     *
     * @return void
     */
    public function ajax_dropin_session()
    {
        if (!check_ajax_referer('easytransac_dropin_session', 'nonce', false)) {
            $this->debugDropin('invalid nonce');
            wp_send_json_error([
                'message' => __('The payment session could not be initialized. Please refresh the page and try again.', 'easytransac_woocommerce'),
            ], 403);
        }

        try {
            $this->debugDropin('ajax_dropin_session start', [
                'plugin_file' => defined('EASYTRANSAC_MAIN_FILE') ? EASYTRANSAC_MAIN_FILE : '',
                'user_id' => get_current_user_id(),
            ]);

            if (!function_exists('WC') || !WC()->cart || WC()->cart->is_empty()) {
                $this->debugDropin('cart empty');
                wp_send_json_error([
                    'message' => __('Your cart is empty. Please refresh the page and try again.', 'easytransac_woocommerce'),
                ], 400);
            }

            WC()->cart->calculate_totals();

            $api_key = (string) $this->get_option('api_key_card', '');
            if ($api_key === '') {
                $api_key = (string) $this->get_option('api_key', '');
            }

            if ($api_key === '') {
                wp_send_json_error([
                    'message' => __('The card payment form could not be initialized. Please check the Easytransac API key.', 'easytransac_woocommerce'),
                ], 400);
            }

            $environment = $this->get_option('card_environment', 'production');
            $environment = in_array($environment, ['sandbox', 'production'], true) ? $environment : 'production';

            $services = \EasyTransac\Core\Services::getInstance();
            $services->provideAPIKey($api_key);
            if (method_exists($services, 'setEnvironment')) {
                $services->setEnvironment(
                    $environment === 'sandbox'
                        ? \EasyTransac\Core\Services::ENV_SANDBOX
                        : \EasyTransac\Core\Services::ENV_PRODUCTION
                );
            }

            $posted = $this->getDropinPostedCheckoutData();
            $this->debugDropin('posted checkout data received', [
                'billing_email_present' => !empty($posted['billing_email']) ? 'yes' : 'no',
                'billing_first_name_present' => !empty($posted['billing_first_name']) ? 'yes' : 'no',
                'billing_last_name_present' => !empty($posted['billing_last_name']) ? 'yes' : 'no',
                'billing_address_1_present' => !empty($posted['billing_address_1']) ? 'yes' : 'no',
                'billing_city_present' => !empty($posted['billing_city']) ? 'yes' : 'no',
                'billing_postcode_present' => !empty($posted['billing_postcode']) ? 'yes' : 'no',
                'billing_country' => $posted['billing_country'] ?? '',
            ]);

            $billing_error = $this->validateDropinBillingData($posted);
            if (is_wp_error($billing_error)) {
                $this->debugDropin('billing validation failed', [
                    'message' => $billing_error->get_error_message(),
                ]);
                wp_send_json_error([
                    'message' => $billing_error->get_error_message(),
                ], 400);
            }

            $order = $this->getOrCreateDropinOrder($posted);
            $transaction = $this->buildDropinSessionTransaction($order, $posted);
            $response = (new \EasyTransac\Requests\DropinSession())->execute($transaction);

            if (!$response || !$response->isSuccess()) {
                $message = ($response && method_exists($response, 'getErrorMessage'))
                    ? (string) $response->getErrorMessage()
                    : '';

                $this->debugDropin('DropinSession failed', [
                    'order_id' => (int) $order->get_id(),
                    'message' => $message,
                    'response' => ($response && method_exists($response, 'getRealArrayResponse')) ? $this->sanitizeEasytransacDebugData($response->getRealArrayResponse()) : '',
                ]);

                wp_send_json_error([
                    'message' => $message !== ''
                        ? sprintf(
                            __('The card payment form could not be initialized: %s', 'easytransac_woocommerce'),
                            $message
                        )
                        : __('The card payment form could not be initialized. Please check that the selected environment matches the API key.', 'easytransac_woocommerce'),
                ], 400);
            }

            $session = $response->getContent();
            $token = ($session && method_exists($session, 'getToken')) ? (string) $session->getToken() : '';
            if ($token === '') {
                $this->debugDropin('DropinSession missing token', [
                    'order_id' => (int) $order->get_id(),
                    'response' => ($response && method_exists($response, 'getRealArrayResponse')) ? $this->sanitizeEasytransacDebugData($response->getRealArrayResponse()) : '',
                ]);
                wp_send_json_error([
                    'message' => __('The card payment form could not be initialized because Easytransac did not return a session token.', 'easytransac_woocommerce'),
                ], 400);
            }

            $request_id = ($session && method_exists($session, 'getRequestId')) ? (string) $session->getRequestId() : '';
            if ($request_id !== '') {
                $order->update_meta_data('ET_RequestId', $request_id);
                $order->save();
                set_transient('et_req_' . $request_id, (int) $order->get_id(), 2 * HOUR_IN_SECONDS);
            }

            if (function_exists('WC') && WC()->session) {
                WC()->session->set('easytransac_order_id', (int) $order->get_id());
                WC()->session->set('easytransac_dropin_order_id', (int) $order->get_id());
                WC()->session->set('easytransac_dropin_cart_hash', WC()->cart->get_cart_hash());
            }

            wp_send_json_success([
                'token'       => $token,
                'requestId'   => $request_id,
                'orderId'     => (int) $order->get_id(),
                'orderKey'    => $order->get_order_key(),
                'returnUrl'   => $this->getDropinReturnUrl($order),
                'environment' => $environment,
                'scriptUrl'   => $environment === 'sandbox'
                    ? 'https://sandbox.easytransac.com/api/js/dropin.js'
                    : 'https://www.easytransac.com/api/js/dropin.js',
                'providers'   => $this->getDropinProviders(),
            ]);
        } catch (\Throwable $e) {
            $this->debugDropin('ajax_dropin_session exception', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            wp_send_json_error([
                'message' => sprintf(
                    __('The card payment form could not be initialized: %s', 'easytransac_woocommerce'),
                    $e->getMessage()
                ),
            ], 500);
        }
    }

    private function buildDropinSessionTransaction(\WC_Order $order, array $posted): \EasyTransac\Entities\DropinSessionTransaction
    {
        $this->validateDropinSubscriptionCart($order);

        $customer = $this->buildDropinCustomer($posted, $order);
        $language = get_locale() === 'fr_FR' ? 'FRE' : 'ENG';
        $return_url = $this->getDropinReturnUrl($order);
        $cancel_url = function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : home_url('/');

        $transaction = (new \EasyTransac\Entities\DropinSessionTransaction())
            ->setCustomer($customer)
            ->setOrderId((string) $order->get_id())
            ->setReturnUrl($return_url)
            ->setCancelUrl($cancel_url)
            ->setNotificationUrl($return_url)
            ->setSecure(true)
            ->setVersion(\EasyTransacWoo\Gateway\UtilsGateway::versionData())
            ->setLanguage($language)
            ->setOperationType('payment')
            ->setProviders($this->getDropinProviders());

        if (method_exists($transaction, 'setClientIp')) {
            $transaction->setClientIp($this->getRemoteIp());
        }
        if (method_exists($transaction, 'setUserAgent') && !empty($_SERVER['HTTP_USER_AGENT'])) {
            $transaction->setUserAgent(wc_clean(wp_unslash($_SERVER['HTTP_USER_AGENT'])));
        }

        $this->applyDropinOrderAmountAndRecurringFields($transaction, $order);
        $this->logDropinSessionTransaction($transaction, $order);

        return $transaction;
    }

    private function getDropinPostedCheckoutData(): array
    {
        $posted = isset($_POST['checkout']) && is_array($_POST['checkout']) ? wp_unslash($_POST['checkout']) : [];
        $posted = is_array($posted) ? array_map('wc_clean', $posted) : [];
        foreach ($this->getDropinBillingDefaults() as $key => $value) {
            if ((!isset($posted[$key]) || trim((string) $posted[$key]) === '') && trim((string) $value) !== '') {
                $posted[$key] = $value;
            }
        }
        $posted['payment_method'] = self::ID;
        return $posted;
    }

    private function getDropinBillingDefaults(): array
    {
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

    private function validateDropinBillingData(array $posted)
    {
        $required_fields = [
            'billing_email',
            'billing_first_name',
            'billing_last_name',
            'billing_address_1',
            'billing_city',
            'billing_postcode',
            'billing_country',
        ];

        if (function_exists('WC') && WC()->checkout()) {
            $billing_fields = WC()->checkout()->get_checkout_fields('billing');
            if (is_array($billing_fields) && !empty($billing_fields)) {
                $required_fields = [];
                foreach ($billing_fields as $key => $field) {
                    if (!empty($field['required'])) {
                        $required_fields[] = $key;
                    }
                }
            }
        }

        foreach ($required_fields as $field_key) {
            if (empty($posted[$field_key]) || trim((string) $posted[$field_key]) === '') {
                return new \WP_Error(
                    'easytransac_dropin_missing_billing',
                    __('Enter your billing details to load the secure payment form.', 'easytransac_woocommerce')
                );
            }
        }

        if (empty($posted['billing_email']) || !is_email((string) $posted['billing_email'])) {
            return new \WP_Error(
                'easytransac_dropin_invalid_email',
                __('Enter a valid billing email address to load the secure payment form.', 'easytransac_woocommerce')
            );
        }

        return true;
    }

    private function getOrCreateDropinOrder(array $posted): \WC_Order
    {
        $this->defineDropinCheckoutContext();

        $cart_hash = WC()->cart->get_cart_hash();
        $existing_id = function_exists('WC') && WC()->session ? (int) WC()->session->get('easytransac_dropin_order_id') : 0;

        if ($existing_id > 0) {
            $existing = wc_get_order($existing_id);
            $existing_hash = function_exists('WC') && WC()->session ? (string) WC()->session->get('easytransac_dropin_cart_hash') : '';

            if (
                $existing instanceof \WC_Order
                && $existing->has_status(['pending', 'failed'])
                && $existing_hash === $cart_hash
                && abs((float) $existing->get_total() - (float) WC()->cart->get_total('edit')) < 0.01
            ) {
                $this->updateDropinOrderAddresses($existing, $posted);
                $existing->set_payment_method(self::ID);
                $existing->set_payment_method_title($this->get_option('title_card', $this->method_title));
                $existing->update_meta_data(\EasyTransacWoo\Gateway\UnifiedGateway::META_SUBMETHOD, 'card');
                $this->markDropinOrder($existing, $cart_hash);
                $this->ensureDropinSubscriptionOrderCustomer($existing, $posted);
                $existing->save();
                $this->triggerDropinCheckoutProcessed($existing, $posted);
                return $existing;
            }

            $this->cancelStaleDropinOrder($existing);
        }

        $checkout = WC()->checkout();
        $order_id = $checkout->create_order($posted);

        if (is_wp_error($order_id)) {
            throw new \RuntimeException($order_id->get_error_message());
        }

        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            throw new \RuntimeException(__('The WooCommerce order could not be created.', 'easytransac_woocommerce'));
        }

        $order->set_payment_method(self::ID);
        $order->set_payment_method_title($this->get_option('title_card', $this->method_title));
        $order->update_meta_data(\EasyTransacWoo\Gateway\UnifiedGateway::META_SUBMETHOD, 'card');
        $this->markDropinOrder($order, $cart_hash);
        $this->ensureDropinSubscriptionOrderCustomer($order, $posted);
        $order->save();

        $this->triggerDropinCheckoutProcessed($order, $posted);

        if (function_exists('WC') && WC()->session) {
            WC()->session->set('easytransac_dropin_order_id', (int) $order->get_id());
            WC()->session->set('easytransac_dropin_cart_hash', $cart_hash);
        }

        return $order;
    }

    private function ensureDropinSubscriptionOrderCustomer(\WC_Order $order, array $posted): void
    {
        if (!$this->dropinOrderHasSubscriptionProduct($order)) {
            return;
        }

        if ((int) $order->get_customer_id() > 0) {
            return;
        }

        $email = trim((string) ($posted['billing_email'] ?? $order->get_billing_email()));
        if ($email === '' || !is_email($email)) {
            throw new \RuntimeException(__('Please enter a valid billing email address before initializing the subscription payment form.', 'easytransac_woocommerce'));
        }

        $user_id = (int) email_exists($email);
        $created_user = false;

        if ($user_id <= 0) {
            if (!function_exists('wc_create_new_customer')) {
                throw new \RuntimeException(__('A customer account is required to initialize this subscription payment.', 'easytransac_woocommerce'));
            }

            $user_id = wc_create_new_customer(
                $email,
                '',
                '',
                [
                    'first_name' => (string) ($posted['billing_first_name'] ?? $order->get_billing_first_name()),
                    'last_name'  => (string) ($posted['billing_last_name'] ?? $order->get_billing_last_name()),
                ]
            );

            if (is_wp_error($user_id)) {
                throw new \RuntimeException($user_id->get_error_message());
            }

            $user_id = (int) $user_id;
            $created_user = true;
            $this->debugDropin('created WP customer for drop-in subscription', [
                'order_id' => (int) $order->get_id(),
                'user_id' => $user_id,
            ]);
        } else {
            $this->debugDropin('attached existing WP customer to drop-in subscription', [
                'order_id' => (int) $order->get_id(),
                'user_id' => $user_id,
            ]);
        }

        if ($user_id <= 0) {
            throw new \RuntimeException(__('A valid customer account is required to initialize this subscription payment.', 'easytransac_woocommerce'));
        }

        $order->set_customer_id($user_id);
        $order->update_meta_data('_customer_user', $user_id);
        $this->maybeAuthenticateDropinSubscriptionCustomer($user_id, $order, $created_user);
    }

    private function maybeAuthenticateDropinSubscriptionCustomer(int $user_id, \WC_Order $order, bool $created_user): void
    {
        if ($user_id <= 0 || is_user_logged_in()) {
            return;
        }

        $session_user_id = function_exists('WC') && WC()->session
            ? (int) WC()->session->get('easytransac_dropin_created_customer_id')
            : 0;

        if (!$created_user && $session_user_id !== $user_id) {
            return;
        }

        if (function_exists('wc_set_customer_auth_cookie')) {
            wc_set_customer_auth_cookie($user_id);
        } else {
            wp_set_auth_cookie($user_id, false, is_ssl());
        }

        wp_set_current_user($user_id);
        $order->update_meta_data('_easytransac_dropin_authenticated_customer', 'yes');

        if (function_exists('WC') && WC()->session) {
            WC()->session->set('easytransac_dropin_created_customer_id', $user_id);
        }

        $this->debugDropin('authenticated WP customer for drop-in subscription thank-you page', [
            'order_id' => (int) $order->get_id(),
            'user_id' => $user_id,
        ]);
    }

    private function cancelStaleDropinOrder($order): void
    {
        if (!$order instanceof \WC_Order) {
            return;
        }

        if ($order->get_meta('_easytransac_dropin') !== 'yes') {
            return;
        }

        if (!$order->has_status(['pending', 'failed'])) {
            return;
        }

        if ($order->get_meta('ET_Tid', true)) {
            return;
        }

        $order->update_status(
            'cancelled',
            __('Easytransac Drop-in order cancelled because the cart changed before payment.', 'easytransac_woocommerce')
        );
        $this->cancelDropinLinkedSubscriptions($order);
    }

    private function cancelDropinLinkedSubscriptions(\WC_Order $order): void
    {
        if (!function_exists('wcs_get_subscriptions_for_order')) {
            return;
        }

        $subscriptions = wcs_get_subscriptions_for_order($order, ['order_type' => 'any']);
        if (!is_array($subscriptions)) {
            return;
        }

        foreach ($subscriptions as $subscription) {
            if (!$subscription instanceof \WC_Subscription) {
                continue;
            }

            if ($subscription->has_status(['cancelled', 'active'])) {
                continue;
            }

            $subscription->update_status(
                'cancelled',
                __('Easytransac Drop-in subscription cancelled because the cart changed before initial payment.', 'easytransac_woocommerce')
            );
        }
    }

    private function markDropinOrder(\WC_Order $order, string $cart_hash): void
    {
        $created_at = (int) $order->get_meta('_easytransac_dropin_created_at');
        if ($created_at <= 0) {
            $created_at = time();
        }

        $order->update_meta_data('_easytransac_dropin', 'yes');
        $order->update_meta_data('_easytransac_dropin_cart_hash', $cart_hash);
        $order->update_meta_data('_easytransac_dropin_created_at', $created_at);
        $order->update_meta_data('_easytransac_dropin_expires_at', $created_at + $this->getDropinPendingLifetimeSeconds());
        $this->addDropinInitializedNote($order);
    }

    private function addDropinInitializedNote(\WC_Order $order): void
    {
        if ($order->get_meta('_easytransac_dropin_initialized_note_added')) {
            return;
        }

        $order->add_order_note(__('Easytransac Drop-in session initialized.', 'easytransac_woocommerce'));
        $order->update_meta_data('_easytransac_dropin_initialized_note_added', 'yes');
    }

    private function getDropinPendingLifetimeSeconds(): int
    {
        $held_duration = absint(get_option('woocommerce_hold_stock_minutes'));
        $minutes = $held_duration > 0 ? $held_duration : 60;
        $minutes = (int) apply_filters('easytransac_dropin_pending_lifetime_minutes', $minutes);

        return max(10, $minutes) * 60;
    }

    private function defineDropinCheckoutContext(): void
    {
        if (defined('WOOCOMMERCE_CHECKOUT')) {
            return;
        }

        if (function_exists('wc_maybe_define_constant')) {
            wc_maybe_define_constant('WOOCOMMERCE_CHECKOUT', true);
            return;
        }

        define('WOOCOMMERCE_CHECKOUT', true);
    }

    private function triggerDropinCheckoutProcessed(\WC_Order $order, array $posted): void
    {
        if ($order->get_meta('_easytransac_dropin_checkout_processed')) {
            return;
        }

        $order->update_meta_data('_easytransac_dropin_checkout_processed', 'yes');
        $order->save();

        /**
         * WooCommerce Subscriptions creates subscription records from the normal
         * checkout flow on this hook. The Drop-in flow creates the order during
         * AJAX session initialization, so we fire the same hook once per order.
         */
        do_action('woocommerce_checkout_order_processed', $order->get_id(), $posted, $order);

        $this->maybeCreateDropinSubscriptionsFromOrder($order, $posted);
    }

    private function maybeCreateDropinSubscriptionsFromOrder(\WC_Order $order, array $posted): void
    {
        if (!$this->dropinOrderHasSubscriptionProduct($order)) {
            return;
        }

        if ($this->dropinOrderHasLinkedSubscription($order)) {
            return;
        }

        if (!class_exists('\WC_Subscriptions_Checkout') || !method_exists('\WC_Subscriptions_Checkout', 'process_checkout')) {
            return;
        }

        $method = new \ReflectionMethod('\WC_Subscriptions_Checkout', 'process_checkout');
        if ($method->isPublic()) {
            \WC_Subscriptions_Checkout::process_checkout($order->get_id(), $posted, $order);
        }
    }

    private function dropinOrderHasSubscriptionProduct(\WC_Order $order): bool
    {
        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            if ($product && $this->isDropinSubscriptionProduct($product)) {
                return true;
            }
        }

        return false;
    }

    private function dropinOrderHasLinkedSubscription(\WC_Order $order): bool
    {
        if (!function_exists('wcs_get_subscriptions_for_order')) {
            return false;
        }

        $subscriptions = wcs_get_subscriptions_for_order($order, ['order_type' => 'any']);
        return is_array($subscriptions) && !empty($subscriptions);
    }

    private function updateDropinOrderAddresses(\WC_Order $order, array $posted): void
    {
        $billing_map = [
            'first_name' => 'billing_first_name',
            'last_name'  => 'billing_last_name',
            'company'    => 'billing_company',
            'address_1'  => 'billing_address_1',
            'address_2'  => 'billing_address_2',
            'city'       => 'billing_city',
            'state'      => 'billing_state',
            'postcode'   => 'billing_postcode',
            'country'    => 'billing_country',
            'email'      => 'billing_email',
            'phone'      => 'billing_phone',
        ];
        $shipping_map = [
            'first_name' => 'shipping_first_name',
            'last_name'  => 'shipping_last_name',
            'company'    => 'shipping_company',
            'address_1'  => 'shipping_address_1',
            'address_2'  => 'shipping_address_2',
            'city'       => 'shipping_city',
            'state'      => 'shipping_state',
            'postcode'   => 'shipping_postcode',
            'country'    => 'shipping_country',
        ];

        foreach ($billing_map as $key => $field) {
            if (array_key_exists($field, $posted)) {
                $setter = 'set_billing_' . $key;
                if (method_exists($order, $setter)) {
                    $order->$setter($posted[$field]);
                }
            }
        }
        foreach ($shipping_map as $key => $field) {
            if (array_key_exists($field, $posted)) {
                $setter = 'set_shipping_' . $key;
                if (method_exists($order, $setter)) {
                    $order->$setter($posted[$field]);
                }
            }
        }
    }

    private function getDropinReturnUrl(\WC_Order $order): string
    {
        return add_query_arg(
            [
                'wc-api'    => 'easytransac',
                'order_id'  => (int) $order->get_id(),
                'order_key' => $order->get_order_key(),
            ],
            \EasyTransacWoo\Gateway\UtilsGateway::urlPath()
        );
    }

    private function buildDropinCustomer(array $posted, ?\WC_Order $order = null): \EasyTransac\Entities\Customer
    {
        $wc_customer = WC()->customer;
        $country = $posted['billing_country'] ?? ($wc_customer ? $wc_customer->get_billing_country() : '');
        $country = $country ? $this->iso2to3($country) : 'FRA';

        $phone = $posted['billing_phone'] ?? ($wc_customer ? $wc_customer->get_billing_phone() : '');

        $customer = (new \EasyTransac\Entities\Customer())
            ->setEmail($posted['billing_email'] ?? ($wc_customer ? $wc_customer->get_billing_email() : ''))
            ->setFirstname($posted['billing_first_name'] ?? ($wc_customer ? $wc_customer->get_billing_first_name() : ''))
            ->setLastname($posted['billing_last_name'] ?? ($wc_customer ? $wc_customer->get_billing_last_name() : ''))
            ->setAddress(trim(
                ($posted['billing_address_1'] ?? ($wc_customer ? $wc_customer->get_billing_address_1() : '')) . ' ' .
                ($posted['billing_address_2'] ?? ($wc_customer ? $wc_customer->get_billing_address_2() : ''))
            ))
            ->setZipCode($posted['billing_postcode'] ?? ($wc_customer ? $wc_customer->get_billing_postcode() : ''))
            ->setCity($posted['billing_city'] ?? ($wc_customer ? $wc_customer->get_billing_city() : ''))
            ->setCountry($country)
            ->setBirthDate('')
            ->setNationality('')
            ->setCallingCode('')
            ->setPhone($this->cleanPhone((string) $phone));

        $user_id = get_current_user_id();
        $order_user_id = $order instanceof \WC_Order ? (int) $order->get_customer_id() : 0;
        $effective_user_id = $user_id > 0 ? $user_id : $order_user_id;

        if ($effective_user_id > 0) {
            $customer->setUid((string) $effective_user_id);
        } else {
            $guest_uid = $this->buildDropinGuestUid($customer);
            if ($guest_uid !== '') {
                $customer->setUid($guest_uid);
            }
        }

        if ($order instanceof \WC_Order) {
            $order_client_id = trim((string) $order->get_meta('_easytransac_clientid', true));
            if ($order_client_id !== '') {
                $this->assignEasytransacCustomerId($customer, $order_client_id);
            }
        }

        if ($effective_user_id > 0) {
            $client_id = (string) get_user_meta($effective_user_id, 'easytransac-clientid', true);
            if ($client_id !== '') {
                $this->assignEasytransacCustomerId($customer, $client_id);
            }
        }

        if (
            $order instanceof \WC_Order
            && $this->dropinOrderHasSubscriptionProduct($order)
            && (string) $customer->getClientId() === ''
        ) {
            $this->ensureDropinCustomerClientId($customer, $posted, $order);
        }

        return $customer;
    }

    private function ensureDropinCustomerClientId(\EasyTransac\Entities\Customer $customer, array $posted, \WC_Order $order): void
    {
        $email = trim((string) $customer->getEmail());
        if ($email === '' || !is_email($email)) {
            throw new \RuntimeException(__('Please enter a valid billing email address before initializing the subscription payment form.', 'easytransac_woocommerce'));
        }

        $client_id = $this->findEasytransacClientIdByEmail($email);
        if ($client_id === '') {
            $client_id = $this->createEasytransacClientFromCheckout($customer, $posted);
        }

        if ($client_id === '') {
            $this->debugDropin('Drop-in EasyTransac customer not created, continuing with checkout customer data', [
                'order_id' => (int) $order->get_id(),
                'uid' => (string) $customer->getUid(),
            ]);
            return;
        }

        $this->assignEasytransacCustomerId($customer, $client_id);
        $order->update_meta_data('_easytransac_clientid', $client_id);
        $order->save();

        $user_id = get_current_user_id();
        $order_user_id = (int) $order->get_customer_id();
        $effective_user_id = $user_id > 0 ? $user_id : $order_user_id;
        if ($effective_user_id > 0) {
            update_user_meta($effective_user_id, 'easytransac-clientid', $client_id);
        }
    }

    private function findEasytransacClientIdByEmail(string $email): string
    {
        try {
            $this->debugDropin('Drop-in FindUser request', [
                'email_hash' => md5(strtolower(trim($email))),
            ]);

            $response = (new \EasyTransac\Requests\FindUser())->execute(
                (new \EasyTransac\Entities\FindUserBy())->setEmail($email)
            );

            if ($response && $response->isSuccess()) {
                $content = $response->getContent();
                $client_id = $this->extractEasytransacClientId($content);
                if ($client_id === '' && method_exists($response, 'getRealArrayResponse')) {
                    $client_id = $this->extractEasytransacClientId($response->getRealArrayResponse());
                }
                $this->debugDropin('Drop-in FindUser success', [
                    'client_id' => $client_id,
                    'response' => method_exists($response, 'getRealArrayResponse') ? $this->sanitizeEasytransacDebugData($response->getRealArrayResponse()) : '',
                ]);
                return $client_id;
            }

            $message = ($response && method_exists($response, 'getErrorMessage')) ? (string) $response->getErrorMessage() : '';
            if ($message !== '') {
                \EasyTransacWoo\Gateway\UtilsGateway::logger()->write('Drop-in FindUser error: ' . $message);
            }
            $this->debugDropin('Drop-in FindUser failed', [
                'message' => $message,
                'response' => ($response && method_exists($response, 'getRealArrayResponse')) ? $this->sanitizeEasytransacDebugData($response->getRealArrayResponse()) : '',
            ]);
        } catch (\Throwable $e) {
            \EasyTransacWoo\Gateway\UtilsGateway::logger()->write('Drop-in FindUser error: ' . $e->getMessage());
            $this->debugDropin('Drop-in FindUser exception', [
                'message' => $e->getMessage(),
            ]);
        }

        return '';
    }

    private function createEasytransacClientFromCheckout(\EasyTransac\Entities\Customer $customer, array $posted): string
    {
        $user = (new \EasyTransac\Entities\User())
            ->setEmail((string) $customer->getEmail())
            ->setFirstname((string) $customer->getFirstname())
            ->setLastname((string) $customer->getLastname())
            ->setAddress((string) $customer->getAddress())
            ->setZipCode((string) $customer->getZipCode())
            ->setCity((string) $customer->getCity());

        $country = trim((string) ($posted['billing_country'] ?? ''));
        if ($country !== '') {
            $user->setCountry($country);
        }

        $phone = trim((string) $customer->getPhone());
        if ($phone !== '') {
            $user->setPhone($phone);
        }

        $identifier = trim((string) $customer->getUid());
        if ($identifier !== '') {
            $user->setIdentifier($identifier);
        }

        $company = trim((string) ($posted['billing_company'] ?? ''));
        if ($company !== '') {
            $user->setCompany($company);
        }

        try {
            $this->debugDropin('Drop-in AddUser request', [
                'email_hash' => md5(strtolower(trim((string) $customer->getEmail()))),
                'has_firstname' => (string) $customer->getFirstname() !== '' ? 'yes' : 'no',
                'has_lastname' => (string) $customer->getLastname() !== '' ? 'yes' : 'no',
                'has_address' => (string) $customer->getAddress() !== '' ? 'yes' : 'no',
                'country' => $country,
                'has_phone' => $phone !== '' ? 'yes' : 'no',
                'identifier' => $identifier,
            ]);

            $response = (new \EasyTransac\Requests\AddUser())->execute($user);
            if ($response && $response->isSuccess()) {
                $content = $response->getContent();
                $client_id = $this->extractEasytransacClientId($content);
                if ($client_id === '' && method_exists($response, 'getRealArrayResponse')) {
                    $client_id = $this->extractEasytransacClientId($response->getRealArrayResponse());
                }
                $this->debugDropin('Drop-in AddUser success', [
                    'client_id' => $client_id,
                    'response' => method_exists($response, 'getRealArrayResponse') ? $this->sanitizeEasytransacDebugData($response->getRealArrayResponse()) : '',
                ]);
                return $client_id;
            }

            $message = ($response && method_exists($response, 'getErrorMessage')) ? (string) $response->getErrorMessage() : '';
            if ($message !== '') {
                \EasyTransacWoo\Gateway\UtilsGateway::logger()->write('Drop-in AddUser error: ' . $message);
            }
            $this->debugDropin('Drop-in AddUser failed', [
                'message' => $message,
                'response' => ($response && method_exists($response, 'getRealArrayResponse')) ? $this->sanitizeEasytransacDebugData($response->getRealArrayResponse()) : '',
            ]);

            $existing_client_id = $this->findEasytransacClientIdByEmail((string) $customer->getEmail());
            if ($existing_client_id !== '') {
                return $existing_client_id;
            }
        } catch (\Throwable $e) {
            \EasyTransacWoo\Gateway\UtilsGateway::logger()->write('Drop-in AddUser exception: ' . $e->getMessage());
            $this->debugDropin('Drop-in AddUser exception', [
                'message' => $e->getMessage(),
            ]);
        }

        return '';
    }

    private function buildDropinGuestUid(\EasyTransac\Entities\Customer $customer): string
    {
        $email = strtolower(trim((string) $customer->getEmail()));
        if ($email === '') {
            return '';
        }

        return 'guest-' . md5($email);
    }

    private function assignEasytransacCustomerId(\EasyTransac\Entities\Customer $customer, string $client_id): void
    {
        $client_id = trim($client_id);
        if ($client_id === '') {
            return;
        }

        $customer->setId($client_id);
        $customer->setClientId($client_id);
    }

    private function extractEasytransacClientId($content): string
    {
        if (!$content) {
            return '';
        }

        foreach (['getClientId', 'getId', 'getIdentifier'] as $method) {
            if (is_object($content) && method_exists($content, $method)) {
                $value = trim((string) $content->$method());
                if ($value !== '') {
                    return $value;
                }
            }
        }

        if (is_object($content) && method_exists($content, 'toArray')) {
            $data = $content->toArray();
            if (is_array($data)) {
                foreach (['ClientId', 'Id', 'Identifier'] as $key) {
                    if (!empty($data[$key])) {
                        return trim((string) $data[$key]);
                    }
                }
            }
        }

        if (is_array($content)) {
            foreach (['ClientId', 'Id', 'Identifier'] as $key) {
                if (!empty($content[$key])) {
                    return trim((string) $content[$key]);
                }
            }

            if (!empty($content['Result'])) {
                return $this->extractEasytransacClientId($content['Result']);
            }

            foreach ($content as $item) {
                if (is_array($item) || is_object($item)) {
                    $value = $this->extractEasytransacClientId($item);
                    if ($value !== '') {
                        return $value;
                    }
                }
            }
        }

        return '';
    }

    private function logDropinSessionTransaction(\EasyTransac\Entities\DropinSessionTransaction $transaction, \WC_Order $order): void
    {
        if (!$this->dropinOrderHasSubscriptionProduct($order)) {
            return;
        }

        try {
            $payload = $transaction->toArray();
            $safe_payload = [
                'OrderId' => $payload['OrderId'] ?? '',
                'Amount' => $payload['Amount'] ?? '',
                'Rebill' => $payload['Rebill'] ?? '',
                'MultiplePayments' => $payload['MultiplePayments'] ?? '',
                'MultiplePaymentsRepeat' => $payload['MultiplePaymentsRepeat'] ?? '',
                'Recurrence' => $payload['Recurrence'] ?? '',
                'Id' => $payload['Id'] ?? '',
                'ClientId' => $payload['ClientId'] ?? '',
                'Uid' => $payload['Uid'] ?? '',
                'HasEmail' => !empty($payload['Email']) ? 'yes' : 'no',
            ];

            \EasyTransacWoo\Gateway\UtilsGateway::logger()->write(
                'Drop-in subscription session payload: ' . wp_json_encode($safe_payload)
            );
            $this->debugDropin('Drop-in subscription session payload', $safe_payload);
        } catch (\Throwable $e) {
            \EasyTransacWoo\Gateway\UtilsGateway::logger()->write(
                'Drop-in subscription payload log error: ' . $e->getMessage()
            );
            $this->debugDropin('Drop-in subscription payload log error', [
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function debugDropin(string $message, array $context = []): void
    {
        if (!$this->isDropinDebugEnabled()) {
            return;
        }

        $line = gmdate('Y-m-d H:i:s') . ' UTC - ' . $message;
        if (!empty($context)) {
            $line .= ' - ' . wp_json_encode($context);
        }

        try {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->debug($line, ['source' => 'easytransac-dropin']);
            }
        } catch (\Throwable $e) {}

        try {
            if (function_exists('wp_upload_dir')) {
                $upload_dir = wp_upload_dir(null, false);
                $base_dir = isset($upload_dir['basedir']) ? (string) $upload_dir['basedir'] : '';
                if ($base_dir !== '' && wp_mkdir_p($base_dir)) {
                    file_put_contents(
                        trailingslashit($base_dir) . 'easytransac-dropin-debug.log',
                        $line . PHP_EOL,
                        FILE_APPEND
                    );
                }
            }
        } catch (\Throwable $e) {}

        try {
            error_log('[easytransac-dropin] ' . $line);
        } catch (\Throwable $e) {}
    }

    private function isDropinDebugEnabled(): bool
    {
        if ('yes' === $this->get_option('debug_mode', 'no')) {
            return true;
        }

        return defined('WP_DEBUG') && WP_DEBUG;
    }

    private function sanitizeEasytransacDebugData($data)
    {
        if (is_object($data)) {
            $data = json_decode(wp_json_encode($data), true);
        }

        if (!is_array($data)) {
            return $data;
        }

        foreach ($data as $key => $value) {
            $normalized_key = strtolower((string) $key);
            if (in_array($normalized_key, ['email', 'firstname', 'lastname', 'address', 'phone', 'zipcode', 'city', 'signature'], true)) {
                $data[$key] = $value === '' || $value === null ? '' : '[redacted]';
                continue;
            }

            if (is_array($value) || is_object($value)) {
                $data[$key] = $this->sanitizeEasytransacDebugData($value);
            }
        }

        return $data;
    }

    private function validateDropinSubscriptionCart(\WC_Order $order): void
    {
        $subscription_line_items = 0;
        $normal_item_count = 0;
        $subscription_qty_gt1 = false;

        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            if (!$product) {
                continue;
            }

            if ($this->isDropinSubscriptionProduct($product)) {
                $subscription_line_items++;

                if ((int) $item->get_quantity() > 1) {
                    $subscription_qty_gt1 = true;
                }

                if (
                    class_exists('\WC_Subscriptions_Product')
                    && \WC_Subscriptions_Product::get_trial_length($product) > 0
                ) {
                    throw new \RuntimeException(__('free trial not handled', 'easytransac_woocommerce'));
                }
            } else {
                $normal_item_count++;
            }
        }

        if ($subscription_line_items > 0 && $normal_item_count > 0) {
            throw new \RuntimeException(__('Subscriptions must be purchased on their own, without any other items.', 'easytransac_woocommerce'));
        }

        if ($subscription_line_items > 1) {
            throw new \RuntimeException(__('Only one subscription can be purchased per order.', 'easytransac_woocommerce'));
        }

        if ($subscription_qty_gt1) {
            throw new \RuntimeException(__('The quantity of a subscription must be equal to 1.', 'easytransac_woocommerce'));
        }
    }

    private function applyDropinOrderAmountAndRecurringFields(\EasyTransac\Entities\DropinSessionTransaction $transaction, \WC_Order $order): void
    {
        $subscription_item = null;
        $subscription_product = null;
        $subscription_period = null;
        $subscription_qty_gt1 = false;
        $subscription_line_items = 0;
        $normal_item_count = 0;

        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            if (!$product) {
                continue;
            }

            if ($this->isDropinSubscriptionProduct($product)) {
                $subscription_item = $item;
                $subscription_product = $product;
                $subscription_period = class_exists('\WC_Subscriptions_Product')
                    ? \WC_Subscriptions_Product::get_period($product)
                    : null;
                $subscription_line_items++;

                if ((int) $item->get_quantity() > 1) {
                    $subscription_qty_gt1 = true;
                }

                if (
                    class_exists('\WC_Subscriptions_Product')
                    && \WC_Subscriptions_Product::get_trial_length($product) > 0
                ) {
                    throw new \RuntimeException(__('free trial not handled', 'easytransac_woocommerce'));
                }

                $subscription_item = $item;
            } else {
                $normal_item_count++;
            }
        }

        if ($subscription_line_items > 0 && $normal_item_count > 0) {
            throw new \RuntimeException(__('Subscriptions must be purchased on their own, without any other items.', 'easytransac_woocommerce'));
        }

        if ($subscription_line_items > 1) {
            throw new \RuntimeException(__('Only one subscription can be purchased per order.', 'easytransac_woocommerce'));
        }

        if ($subscription_qty_gt1) {
            throw new \RuntimeException(__('The quantity of a subscription must be equal to 1.', 'easytransac_woocommerce'));
        }

        if (!$subscription_item || !$subscription_product || !class_exists('\WC_Subscriptions_Product')) {
            $transaction->setAmount((int) round((float) $order->get_total() * 100));
            return;
        }

        $product = $subscription_product;
        $period = $subscription_period;
        $length = (int) \WC_Subscriptions_Product::get_length($product);
        $signup_fee = (float) \WC_Subscriptions_Product::get_sign_up_fee($product);
        $recurring_discount_amount = 0.0;

        if (!in_array($period, ['day', 'week', 'month'], true)) {
            throw new \RuntimeException(__('Easytransac only accepts billing periods of months, weeks or days.', 'easytransac_woocommerce'));
        }

        $has_vat_number = !empty($order->get_meta('vat_number', true));
        $product_price = $has_vat_number
            ? (float) wc_get_price_excluding_tax($product)
            : (float) wc_get_price_including_tax($product);
        $signup_total = $has_vat_number
            ? (float) wc_get_price_excluding_tax($product, ['price' => $signup_fee])
            : (float) wc_get_price_including_tax($product, ['price' => $signup_fee]);

        if ($length > 0) {
            if ($length > 12) {
                throw new \RuntimeException(__('Billing periods over 12 times are not supported by Easytransac.', 'easytransac_woocommerce'));
            }

            $transaction->setRebill('no')
                ->setMultiplePayments('yes')
                ->setAmount((int) round(100 * ($product_price - $recurring_discount_amount) * $length + (100 * $signup_total)))
                ->setMultiplePaymentsRepeat($length);
        } else {
            $transaction->setRebill('yes')
                ->setAmount((int) round(100 * ($product_price - $recurring_discount_amount)));

            if ($signup_fee > 0) {
                $transaction->setDownPayment((int) round(100 * ($product_price - $recurring_discount_amount + $signup_total)));
            }
        }

        switch ($period) {
            case 'day':
                $transaction->setRecurrence('daily');
                break;
            case 'week':
                $transaction->setRecurrence('weekly');
                break;
            case 'month':
                $transaction->setRecurrence('monthly');
                break;
        }
    }

    private function isDropinSubscriptionProduct($product): bool
    {
        if (!$product) {
            return false;
        }

        if (function_exists('wcs_is_product_subscription') && wcs_is_product_subscription($product)) {
            return true;
        }

        if (class_exists('\WC_Subscriptions_Product') && method_exists('\WC_Subscriptions_Product', 'is_subscription')) {
            try {
                if (\WC_Subscriptions_Product::is_subscription($product)) {
                    return true;
                }
            } catch (\Throwable $e) {}
        }

        if (method_exists($product, 'get_type')) {
            $type = (string) $product->get_type();
            return in_array($type, ['subscription', 'variable-subscription', 'subscription_variation'], true);
        }

        return false;
    }

    private function getDropinProviders(): array
    {
        $providers = ['card'];
        if ('yes' === $this->get_option('apple_pay', 'no')) {
            $providers[] = 'applepay';
        }
        if ('yes' === $this->get_option('google_pay', 'no')) {
            $providers[] = 'googlepay';
        }
        return array_values(array_unique($providers));
    }

}
