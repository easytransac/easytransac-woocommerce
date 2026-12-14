<?php
namespace EasyTransacWoo\Gateway\Submethod;

use EasyTransacWoo\Gateway\UnifiedGateway;

/**
 * Passerelle proxy "SEPA Direct Debit" pour WooCommerce.
 *
 * Cette classe :
 * - Étend la passerelle unifiée {@see UnifiedGateway} pour réutiliser les réglages communs.
 * - Force la sous-méthode "sepa" (prélèvement bancaire SEPA).
 * - Délègue le traitement du paiement à la dépendance correspondante.
 * - Fournit une icône SEPA dédiée et redirige l’administration vers la section SEPA des réglages unifiés.
 *
 * @package EasyTransacWoo
 */
class SepaGateway extends UnifiedGateway
{
    /**
     * Constructeur de la passerelle SEPA.
     *
     * Initialise les propriétés spécifiques :
     * - ID WooCommerce (`easytransac-sdd`)
     * - Titre et paramètres communs à la passerelle unifiée
     * - Support pour `/order-pay`
     * - Aucune description ni champ spécifique au checkout
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();

        $this->id           = 'easytransac-sdd';
        $this->method_title = __( 'SEPA Direct Debit', 'easytransac_woocommerce' );
        $this->settings     = get_option('woocommerce_easytransac-unified_settings', []);
        $this->form_fields  = [];

        // Titre affiché côté front
        $this->title = $this->method_title;

        // Support pour les paiements /order-pay
        $this->supports = array_unique(array_merge(
            (array) ($this->supports ?? []),
            ['pay_for_order']
        ));

        // Pas de champs de formulaire additionnels
        $this->has_fields = false;

        // Description désactivée
        $this->description = '';
    }

    /**
     * Retourne la sous-méthode forcée associée à cette passerelle.
     *
     * @return string 'sepa'
     */
    protected function get_forced_submethod()
    {
        return 'sepa';
    }

    /**
     * Blindage : empêche toute réinjection de description par un filtre WooCommerce.
     *
     * @return string Chaîne vide.
     */
    public function get_description()
    {
        return '';
    }

    /**
     * Traite le paiement via SEPA Direct Debit.
     *
     * Étapes :
     * - Sauvegarde la sous-méthode (`sepa`) sur la commande.
     * - Applique la gateway concrète correspondante.
     * - Délègue la logique métier à la dépendance SEPA.
     *
     * @param int|string $order_id ID de la commande WooCommerce.
     * @return array<string,mixed> Tableau attendu par WooCommerce (ex. ['result' => 'success', 'redirect' => '...']).
     */
    public function process_payment($order_id)
    {
        update_post_meta($order_id, \EasyTransacWoo\Gateway\UnifiedGateway::META_SUBMETHOD, 'sepa');

        if ($order = wc_get_order($order_id)) {
            $this->applyConcreteGatewayToOrder($order, 'sepa');
        }

        return $this->dep('sepa')->processPaymentByOperationType($order_id, 'debit');
    }

    /**
     * Retourne l’icône affichée pour la passerelle SEPA.
     *
     * @return string HTML de l’icône (balise <img>).
     */
    public function get_icon()
    {
        $url = plugins_url('assets/admin/icons/sepa.svg', EASYTRANSAC_MAIN_FILE);
        return '<img src="' . esc_url($url) . '" alt="SEPA" />';
    }

    /**
     * Redirige la page d’administration vers la configuration unifiée (section SEPA).
     *
     * @return void
     */
    public function admin_options()
    {
        wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=checkout&section=easytransac-unified#sepa'));
        exit;
    }

    /**
     * Vérifie si la méthode SEPA est disponible côté front.
     *
     * Conditions :
     * - Le module EasyTransac est activé globalement.
     * - L’option `enable_sepa` est activée dans les réglages unifiés.
     * - On appelle directement la vérification WooCommerce, sans passer
     *   par la méthode parent (UnifiedGateway::is_available) pour éviter
     *   les surcharges liées aux UI Blocks.
     *
     * @return bool True si disponible, sinon false.
     */
    public function is_available()
    {
        $settings = get_option('woocommerce_easytransac-unified_settings', []);
        if ('yes' !== ($settings['enabled'] ?? 'no')) return false;
        if ('yes' !== ($settings['enable_sepa'] ?? 'no')) return false;

        // IMPORTANT : ne pas appeler parent::is_available() (UnifiedGateway)
        // car elle contient de la logique spécifique aux Blocks.
        return \WC_Payment_Gateway::is_available();
    }
}
