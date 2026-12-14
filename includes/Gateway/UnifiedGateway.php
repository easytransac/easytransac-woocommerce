<?php
namespace EasyTransacWoo\Gateway;

use EasyTransacWoo\CommonTrait;
use EasyTransacWoo\Gateway\UtilsGateway;
use EasyTransacWoo\Gateway\Dependance\DependanceGateway;

use EasyTransacWoo\Gateway\Unified\Services\FrontAssets;
use EasyTransacWoo\Gateway\Unified\Services\AdminUi;
use EasyTransacWoo\Gateway\Unified\Services\SubmethodFlow;
use EasyTransacWoo\Gateway\Unified\Services\RouterService;
use EasyTransacWoo\Gateway\Unified\Services\Scheduler;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Classe UnifiedGateway
 *
 * Façade unifiée pour le module EasyTransac : exposition d’un seul moyen de paiement
 * côté checkout, avec délégation vers des services spécialisés (UI admin, assets,
 * routage, planification, flux par sous-méthode).
 *
 * - Centralise les options/labels.
 * - Route les actions (paiement, remboursement, callbacks).
 * - Gère l’intégration Subscriptions (renouvellements, méta).
 *
 * @package EasyTransacWoo\Gateway
 */
class UnifiedGateway extends \WC_Payment_Gateway {
    use CommonTrait;

    /** @var string Identifiant du gateway unifié. */
    public const ID = 'easytransac-unified';

    /** @var string Clé meta stockant la sous-méthode choisie sur la commande. */
    public const META_SUBMETHOD = '_easytransac_unified_submethod';

    /** @var string|null URL API (endpoint wc-api) spécifique à ce gateway. */
    private $api_url;

    /** @var string|null Chemin du dossier de logs. */
    private $log_folder;

    /** @var string|null Chemin du fichier de logs. */
    private $log_file;

    /** @var bool Activation de la sous-méthode carte. */
    private $enable_card;

    /** @var bool Activation de la sous-méthode SEPA. */
    private $enable_sepa;

    /** @var bool Activation de la sous-méthode Pay by Bank. */
    private $enable_pbb;

    /** @var string Libellé affiché pour la sous-méthode carte. */
    public $label_card;

    /** @var string Libellé affiché pour la sous-méthode SEPA. */
    public $label_sepa;

    /** @var string Libellé affiché pour la sous-méthode Pay by Bank. */
    public $label_pbb;

    /** @var array Ordre de préférence d’affichage des sous-méthodes. */
    private $order_pref = [];

    /** @var bool Affichage d’options avancées pour la CB. */
    private $show_advanced_cc;

    /** @var bool Désactivation de la réservation de stock WooCommerce. */
    private $disable_stock;

    /** @var bool Mode debug. */
    private $debug_mode;

    /**
     * @var array<string,string> Table de correspondance sous-méthode → gateway concret.
     *                            Ex. 'card' => 'easytransac', 'sepa' => 'easytransac-sdd'.
     */
    public $method_map = [
        'card' => 'easytransac',
        'sepa' => 'easytransac-sdd',
        'pbb'  => 'easytransac-paybybank',
    ];

    /** @var FrontAssets Service de gestion des assets front. */
    private FrontAssets $assets;

    /** @var AdminUi Service d’UI et champs d’options côté admin. */
    private AdminUi $adminUi;

    /** @var SubmethodFlow Service de flux par sous-méthode (checkout/renewal). */
    private SubmethodFlow $flow;

    /** @var RouterService Service de routage (callbacks, résolution d’IDs). */
    private RouterService $router;

    /** @var Scheduler Service de planification (cron d’annulation commandes). */
    private Scheduler $scheduler;

    /**
     * Constructeur : initialise services, options, hooks et intégrations.
     *
     * @return void
     */
    public function __construct() 
    {

        // Identité & supports (inchangé)
        $this->id                 = self::ID;
        $this->method_title       = __( 'Easytransac', 'easytransac_woocommerce' );
        $this->method_description = __( 'A single payment method with CB / SEPA / Pay by Bank choice at checkout.', 'easytransac_woocommerce' );
        $this->has_fields         = true;
        $this->icon               = plugins_url('assets/admin/icons/icon-logo.svg', EASYTRANSAC_MAIN_FILE);
        $this->supports           = [
            'products',
            'subscriptions',
            'subscription_cancellation',
            'refunds',
            'subscription_amount_changes',
            'subscription_suspension',
            'subscription_reactivation',
            'subscription_date_changes',
            'multiple_subscriptions',
        ];

        // Services
        $this->assets   = new FrontAssets();
        $this->adminUi  = new AdminUi();
        $this->flow     = new SubmethodFlow();
        $this->router   = new RouterService();
        $this->scheduler= new Scheduler();

        // Settings
        $this->init_form_fields();
        $this->init_settings();

        $this->enabled     = $this->get_option( 'enabled', 'yes' );
        $this->title       = $this->get_option( 'title', __( 'Easytransac', 'easytransac_woocommerce' ) );
        $this->description = $this->get_option( 'description', '' );

        $this->enable_card = 'yes' === $this->get_option( 'enable_card', 'yes' );
        $this->enable_sepa = 'yes' === $this->get_option( 'enable_sepa', 'yes' );
        $this->enable_pbb  = 'yes' === $this->get_option( 'enable_pbb',  'yes' );

        $this->label_card = $this->get_option( 'label_card', __( 'Credit card', 'easytransac_woocommerce' ) );
        $this->label_sepa = $this->get_option( 'label_sepa', __( 'SEPA Direct Debit', 'easytransac_woocommerce' ) );
        $this->label_pbb  = $this->get_option( 'label_pbb',  __( 'Pay by Bank', 'easytransac_woocommerce' ) );

        $this->order_pref = $this->sanitize_order_pref( $this->get_option( 'order_pref', 'card,pbb,sepa' ) );

        $this->show_advanced_cc = 'yes' === $this->get_option( 'show_advanced_cc', 'no' );
        $this->disable_stock    = 'yes' === $this->get_option( 'disable_stock', 'no' );
        $this->debug_mode       = 'yes' === $this->get_option( 'debug_mode', 'no' );

        add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, [ $this, 'process_admin_options' ] );

        $opensslVersionSupported = OPENSSL_VERSION_NUMBER >= 0x10001000;
        $curlActivated = function_exists('curl_version');
        if ( ! $opensslVersionSupported ) { add_action('admin_notices', 'easytransac__openssl_error'); }
        if ( ! $curlActivated ) { add_action('admin_notices', 'easytransac__curl_error'); }

        add_action('woocommerce_subscription_status_pending-cancel', [ $this, 'easytransacSubscriptionCancelled' ]);

        // Scheduling (identique)
        $this->setupCancelUnpaidScheduling();

        // API URL & logs
        $this->api_url = add_query_arg( 'wc-api', $this->id, UtilsGateway::urlPath() );
        $utils = new UtilsGateway();
        $logPaths = $utils->logPath($this->id);
        $this->log_folder = $logPaths['folder'];
        $this->log_file   = $logPaths['file'];

        add_action('woocommerce_checkout_subscription_created', [ $this, 'on_subscription_created' ], 10, 2);

        add_filter('wcs_set_payment_method_for_subscription', [ $this, 'filter_payment_method_for_subscription' ], 10, 2);
        add_action('wcs_renewal_order_created', [ $this, 'on_renewal_order_created' ], 10, 3);
        add_filter('wc_subscriptions_renewal_order_data', [ $this, 'filter_renewal_order_data' ], 10, 3);

        add_action('wp_enqueue_scripts', [ $this, 'enqueue_front_assets' ]);
        add_filter('woocommerce_available_payment_gateways', function ($gateways) {
            if (is_admin()) { return $gateways; }
            if (\EasyTransacWoo\Helpers\HelpersElements::is_classic_checkout()) {
                unset($gateways['easytransac-unified']);
            }
            $is_checkout = function_exists('is_checkout') && is_checkout();
            $is_order_pay = function_exists('is_checkout_pay_page') && is_checkout_pay_page();

            $is_blocks = false;
            if (class_exists('\Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils')) {
                $is_blocks = \Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils::is_checkout_block_default();
            }
            if ($is_checkout && !$is_order_pay) {
                if ($is_blocks) {
                    unset($gateways['easytransac-unified']);
                }
            }
            return $gateways;
        }, 50);

        add_action('wp_enqueue_scripts', function () 
        {

            if (\EasyTransacWoo\Helpers\HelpersElements::is_classic_checkout()) {
                wp_enqueue_style(
                    'et-classic-checkout-css',
                    plugin_dir_url(EASYTRANSAC_MAIN_FILE) . 'assets/css/classic-checkout/easytransac.css',
                    [],
                    '1.0.1'
                );
                wp_enqueue_script(
                    'et-classic-checkout-js',
                    plugin_dir_url(EASYTRANSAC_MAIN_FILE) . 'assets/js/classic-checkout/custom-js-checkout.js',
                    ['jquery'],
                    '1.0.0',
                    true
                );
                wp_enqueue_script(
                    'et-classic-skin',
                    plugins_url('assets/js/classic-checkout/et-classic-skin.js', EASYTRANSAC_MAIN_FILE),
                    ['jquery'],
                    '1.0.0',
                    true
                );
            }
        }, 20);
    }

    /* =================== Délégations publiques (signatures inchangées) =================== */

    /**
     * Enfile les assets front (order-pay) via le service FrontAssets.
     *
     * @return void
     */
    public function enqueue_front_assets() 
    { 
        $this->assets->enqueue_front_assets($this); 
    }

    /**
     * Enfile les assets checkout / one-click via le service FrontAssets.
     *
     * @return void
     */
    public function enqueue_checkout_assets() 
    { 
        $this->assets->enqueue_checkout_assets($this); 
    }

    /**
     * Hook : création d’une commande de renouvellement — délégation au SubmethodFlow.
     *
     * @param mixed $renewal_order Commande de renouvellement (attendue \WC_Order).
     * @param mixed $subscription  Abonnement source (attendu \WC_Subscription).
     * @param array $args          Contexte additionnel.
     *
     * @return void
     */
    public function on_renewal_order_created( $renewal_order = null, $subscription = null, $args = [] )
    { 
        $this->flow->on_renewal_order_created($this, $renewal_order, $subscription, $args); 
    }

    /**
     * Filtre les données de création de la commande de renouvellement — délégation.
     *
     * @param array                  $data         Données de la commande.
     * @param \WC_Subscription|mixed $subscription Abonnement.
     * @param array                  $args         Contexte additionnel.
     *
     * @return array Données possiblement enrichies.
     */
    public function filter_renewal_order_data( $data, $subscription, $args )
    { 
        return $this->flow->filter_renewal_order_data($this, $data, $subscription, $args); 
    }

    /**
     * Initialise les champs d’options (admin) — délégation à AdminUi.
     *
     * @return void
     */
    public function init_form_fields() 
    { 
        $this->adminUi->init_form_fields($this); 
    }

    /**
     * Rendu des options admin — délégation à AdminUi.
     *
     * @return void
     */
    public function admin_options()    
    { 
        $this->adminUi->admin_options($this); 
    }

    /**
     * Traite le paiement d’une commande — délégation SubmethodFlow.
     *
     * @param int $order_id Identifiant de la commande.
     *
     * @return mixed Structure de résultat attendue par WooCommerce (ou null).
     */
    public function process_payment( $order_id ) 
    { 
        return $this->flow->process_payment($this, (int)$order_id); 
    }

    /**
     * Applique l’ID + titre du gateway concret sur une commande.
     *
     * @param \WC_Order $order Commande WooCommerce.
     * @param string    $sub   Sous-méthode (card|sepa|pbb).
     *
     * @return void
     */
    public function applyConcreteGatewayToOrder( \WC_Order $order, string $sub ): void
    { 
        $this->flow->applyConcreteGatewayToOrder($this, $order, $sub); 
    }

    /**
     * Lors de la création d’un abonnement, applique gateway et méta sous-méthode.
     *
     * @param mixed $subscription Abonnement (\WC_Subscription attendu).
     * @param mixed $order        Commande d’origine (\WC_Order attendu).
     *
     * @return void
     */
    public function on_subscription_created( $subscription, $order )
    { 
        $this->flow->on_subscription_created($this, $subscription, $order); 
    }

    /**
     * Détermine le gateway concret à utiliser pour un abonnement.
     *
     * @param string $gateway_id   ID courant (peut être l’unifié).
     * @param mixed  $subscription Abonnement.
     *
     * @return string ID du gateway concret.
     */
    public function filter_payment_method_for_subscription( $gateway_id, $subscription )
    { 
        return $this->flow->filter_payment_method_for_subscription($this, $gateway_id, $subscription); 
    }

    /**
     * Traite la réponse callback (wc-api) — délégation RouterService.
     *
     * @return void
     */
    public function check_callback_response() 
    { 
        $this->router->check_callback_response(); 
    }

    /**
     * Retourne un DependanceGateway spécifique à une sous-méthode.
     *
     * @param string $sub Sous-méthode (card|sepa|pbb).
     *
     * @return DependanceGateway
     */
    public function dep( $sub ) 
    { 
        return $this->router->dep($sub); 
    }

    /**
     * Hook: abonnement pending-cancel — notifie la dépendance concernée.
     *
     * @param mixed $subscription Abonnement (\WC_Subscription attendu).
     *
     * @return void
     */
    public function easytransacSubscriptionCancelled( $subscription )
    {
        $order_id = $this->router->resolveParentOrderIdFromSubscription($subscription);
        if ( ! $order_id ) { return; }
        $gid = $this->router->resolveGatewayIdForOrder($this, $order_id);
        ( new DependanceGateway( $gid ) )->easytransacSubscriptionCancelled( $subscription );
    }

    /**
     * Demande de remboursement d’une commande — délégation RouterService.
     *
     * @param int        $order_id ID de la commande.
     * @param float|null $amount   Montant (optionnel).
     * @param string     $reason   Motif (optionnel).
     *
     * @return mixed Résultat dépendant de l’implémentation de la dépendance.
     */
    public function process_refund( $order_id, $amount = null, $reason = '' )
    { 
        return $this->router->process_refund($this, (int)$order_id, $amount, (string)$reason); 
    }

    /**
     * Traite une réponse de l’API EasyTransac — délégation RouterService.
     *
     * @param mixed $received_data Charge utile reçue.
     *
     * @return void
     */
    public function process_response( $received_data )
    { 
        $this->router->process_response($this, $received_data); 
    }

    /**
     * Sauvegarde des options admin :
     * - Merge et propage certaines options vers les gateways concrets (CB/SEPA/PBB).
     * - Retourne le résultat de la sauvegarde parent.
     *
     * @return bool Vrai si la sauvegarde parent réussit.
     */
    public function process_admin_options()
    {
        $saved   = parent::process_admin_options();
        $unified = get_option( 'woocommerce_' . self::ID . '_settings', [] );

        $glob = [
            'show_advanced_cc' => $unified['show_advanced_cc'] ?? 'no',
            'disable_stock'    => $unified['disable_stock']    ?? 'no',
            'debug_mode'       => $unified['debug_mode']       ?? 'no',
            'notifemail'       => $unified['notifemail']       ?? 'no',
        ];

        $cc_key = 'woocommerce_easytransac_settings';
        $cc     = get_option( $cc_key, [] );
        $cc['api_key']          = $unified['api_key_card']    ?? ( $cc['api_key']    ?? '' );
        $cc['notifemail']       = $unified['notifemail_card'] ?? ( $cc['notifemail'] ?? '' );
        $cc['oneclick_card']    = $unified['oneclick_card'] ?? ( $cc['oneclick_card'] ?? 'no' );
        $cc['card_environment'] = $unified['card_environment'] ?? ( $cc['card_environment'] ?? 'production' );
        $cc['card_integration'] = $unified['card_integration'] ?? ( $cc['card_integration'] ?? 'redirect' );
        $cc['apple_pay']        = $unified['apple_pay'] ?? ( $cc['apple_pay'] ?? 'no' );
        $cc['google_pay']       = $unified['google_pay'] ?? ( $cc['google_pay'] ?? 'no' );
        $cc = array_merge( $cc, $glob );
        update_option( $cc_key, $cc );

        $sepa_key = 'woocommerce_easytransac-sdd_settings';
        $sepa     = get_option( $sepa_key, [] );
        $sepa['api_key'] = $unified['api_key_sepa'] ?? ( $sepa['api_key'] ?? '' );
        $sepa = array_merge( $sepa, $glob );
        update_option( $sepa_key, $sepa );

        $pbb_key = 'woocommerce_easytransac-paybybank_settings';
        $pbb     = get_option( $pbb_key, [] );
        $pbb['api_key'] = $unified['api_key_pbb'] ?? ( $pbb['api_key'] ?? '' );
        $pbb = array_merge( $pbb, $glob );
        update_option( $pbb_key, $pbb );

        return $saved;
    }

    /**
     * Sélectionne un sous-ensemble de champs de formulaire d’options.
     *
     * @param array<int,string> $keys Liste de clés à extraire.
     *
     * @return array Tableau des champs conservés.
     */
    public function pickFields( array $keys ): array
    { 
        return array_intersect_key( $this->form_fields, array_flip( $keys ) ); 
    }

    /* =================== Helpers (inchangés) =================== */

    /**
     * Retourne les sous-méthodes activées, ordonnées selon la préférence.
     *
     * @return array<string,string> Map sous-méthode => libellé.
     */
    protected function getEnabledChoices()
    {
        $choices = [];
        if ( $this->enable_card ) $choices['card'] = $this->label_card;
        if ( $this->enable_sepa ) $choices['sepa'] = $this->label_sepa;
        if ( $this->enable_pbb )  $choices['pbb']  = $this->label_pbb;

        $ordered = [];
        foreach ( $this->order_pref as $key ) {
            if ( isset( $choices[ $key ] ) ) {
                $ordered[ $key ] = $choices[ $key ];
            }
        }
        foreach ( $choices as $k => $v ) {
            if ( ! isset( $ordered[ $k ] ) ) $ordered[ $k ] = $v;
        }
        return $ordered;
    }

    /**
     * Assainit la chaîne d’ordre de préférence en liste sécurisée (card|sepa|pbb).
     *
     * @param mixed $value Valeur brute (ex. "card,pbb,sepa").
     *
     * @return array<int,string> Liste ordonnée et dédupliquée.
     */
    protected function sanitize_order_pref( $value )
    {
        $keys = array_map( 'trim', explode( ',', (string) $value ) );
        $allowed = [ 'card', 'sepa', 'pbb' ];
        $out = [];
        foreach ( $keys as $k ) {
            if ( in_array( $k, $allowed, true ) && ! in_array( $k, $out, true ) ) {
                $out[] = $k;
            }
        }
        return $out ?: [ 'card', 'pbb', 'sepa' ];
    }

    /**
     * Configure/Met à jour la planification d’annulation des commandes non payées.
     *
     * @return void
     */
    private function setupCancelUnpaidScheduling(): void
    { 
        $this->scheduler->setupCancelUnpaidScheduling($this); 
    }

    /**
     * Calcule le delta (en secondes) avant l’annulation des commandes non payées.
     *
     * @return int Delta en secondes.
     */
    private function computeCancelDeltaSeconds(): int
    { 
        return $this->scheduler->computeCancelDeltaSeconds(); 
    }
}
