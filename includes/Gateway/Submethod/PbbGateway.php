<?php
namespace EasyTransacWoo\Gateway\Submethod;

use EasyTransacWoo\Gateway\UnifiedGateway;

/**
 * Passerelle proxy "Pay by Bank" (PBB) pour WooCommerce.
 *
 * Cette classe :
 * - Étend la passerelle unifiée {@see UnifiedGateway} pour réutiliser la configuration commune.
 * - Force la sous-méthode "pbb" (Pay by Bank).
 * - Gère la redirection du traitement vers la dépendance concrète correspondante.
 * - Fournit une icône dédiée et redirige l'administration vers les réglages unifiés.
 *
 * @package EasyTransacWoo
 */
class PbbGateway extends UnifiedGateway
{
    /**
     * Constructeur de la passerelle Pay by Bank.
     *
     * Initialise les propriétés principales :
     * - ID WooCommerce `easytransac-paybybank`
     * - Titre, description, support pour `/order-pay`
     * - Paramètres hérités de la passerelle unifiée
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();

        $this->id           = 'easytransac-paybybank';
        $this->method_title = __( 'Pay by Bank', 'easytransac_woocommerce' );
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
     * @return string 'pbb'
     */
    protected function get_forced_submethod()
    {
        return 'pbb';
    }

    /**
     * Traite le paiement via Pay by Bank.
     *
     * Étapes :
     * - Sauvegarde la sous-méthode sur la commande.
     * - Applique la passerelle concrète correspondante.
     * - Délègue la logique à la dépendance "pbb".
     *
     * @param int|string $order_id ID de la commande WooCommerce.
     * @return array<string,mixed> Tableau de résultat attendu par WooCommerce
     *                             (ex. ['result' => 'success', 'redirect' => '...']).
     */
    public function process_payment($order_id)
    {
        update_post_meta($order_id, \EasyTransacWoo\Gateway\UnifiedGateway::META_SUBMETHOD, 'pbb');

        if ($order = wc_get_order($order_id)) {
            $this->applyConcreteGatewayToOrder($order, 'pbb');
        }

        return $this->dep('pbb')->processPaymentByOperationType($order_id, 'paybybank');
    }

    /**
     * Retourne l’icône affichée pour la passerelle Pay by Bank.
     *
     * @return string HTML de l’icône (balise <img>).
     */
    public function get_icon()
    {
        $url = plugins_url('assets/admin/icons/paybybank.svg', EASYTRANSAC_MAIN_FILE);
        return '<img src="' . esc_url($url) . '" alt="Pay by Bank" />';
    }

    /**
     * Redirige l’administrateur vers la page de configuration unifiée (section PBB).
     *
     * @return void
     */
    public function admin_options()
    {
        wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=checkout&section=easytransac-unified#pbb'));
        exit;
    }

    /**
     * Renvoie une description vide (blindage contre les filtres WooCommerce).
     *
     * @return string Chaîne vide.
     */
    public function get_description()
    {
        return '';
    }

    /**
     * Détermine si la méthode Pay by Bank est disponible côté front.
     *
     * Vérifie :
     * - Si la passerelle unifiée est activée.
     * - Si la sous-méthode PBB est activée dans les réglages.
     * - Utilise le check WooCommerce natif (pas celui de UnifiedGateway).
     *
     * @return bool True si disponible, sinon false.
     */
    public function is_available()
    {
        $settings = get_option('woocommerce_easytransac-unified_settings', []);
        if ('yes' !== ($settings['enabled'] ?? 'no')) return false;
        if ('yes' !== ($settings['enable_pbb'] ?? 'no')) return false;

        // IMPORTANT : ne pas appeler parent::is_available()
        // (UnifiedGateway contient une logique spécifique aux UI Blocks)
        return \WC_Payment_Gateway::is_available();
    }
}
