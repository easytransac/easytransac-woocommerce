<?php

/**
 * Plugin Name: Easytransac for WooCommerce
 * Plugin URI: https://www.easytransac.com
 * Description:Easytransac payment gateway for WooCommerce. Create an account at <a href="https://www.easytransac.com">www.easytransac.com</a> to get your API key. Follow <a href="https://fr.wordpress.org/plugins/easytransac/installation/">the installation guide</a> to configure your settings. <strong>The EasyTransac plugin requires WooCommerce.</strong>
 * Version: 3.1.0
 * Author: Easytransac
 * Author URI: https://www.easytransac.com
 * Text Domain: easytransac_woocommerce
 * Domain Path: /i18n/languages/
 * WC requires at least: 5.6.0
 * WC tested up to: 10.6.1
 */

defined('ABSPATH') || exit;

/**
 * Constante pointant vers le fichier principal du plugin.
 *
 * @var string EASYTRANSAC_MAIN_FILE
 */
define('EASYTRANSAC_MAIN_FILE', __FILE__);

/**
 * Charge les fonctions de gestion des plugins si nécessaire.
 *
 * @return void
 */
if (!function_exists('is_plugin_active')) {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
}

/**
 * Bloque l’activation si WooCommerce n’est pas actif.
 *
 * Affiche un message d’erreur, désactive le plugin et propose un lien de retour.
 *
 * @return void
 */
register_activation_hook(__FILE__, function (): void {
    if (!is_plugin_active('woocommerce/woocommerce.php')) {
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die(
            __('The Easytransac plugin requires WooCommerce to work. Please install and activate WooCommerce.', 'easytransac_woocommerce'),
            __('Activation failed', 'easytransac_woocommerce'),
            ['back_link' => true]
        );
    }
});

/**
 * Affiche une notice d’erreur dans l’administration si WooCommerce est désactivé.
 *
 * @return void
 */
add_action('admin_notices', function (): void {
    if (!class_exists('WooCommerce')) {
        echo '<div class="notice notice-error"><p>' .
            esc_html__('The Easytransac plugin requires WooCommerce to work. Please install and activate WooCommerce.', 'easytransac_woocommerce') .
            '</p></div>';
    }
});

/**
 * Déclare la compatibilité avec HPOS (High-Performance Order Storage).
 *
 * @return void
 */
add_action('before_woocommerce_init', function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables', // HPOS
            __FILE__,
            true // compatible
        );
    }
});

/**
 * Enqueue des assets d’administration (CSS/JS) sur les écrans de réglages WooCommerce.
 *
 * @param string $hook Suffixe de la page courante dans l’admin (fourni par WordPress).
 * @return void
 */
add_action('admin_enqueue_scripts', function ($hook): void {
    $screen = get_current_screen();

    // CSS admin sur l'écran des réglages WooCommerce.
    if (strpos($screen->id, 'woocommerce_page_wc-settings') !== false) {
        wp_enqueue_style(
            'easytransac-admin-css',
            plugins_url('assets/admin/css/custom-admin.css', EASYTRANSAC_MAIN_FILE)
        );
    }

    // JS admin sur l'écran des réglages WooCommerce (sections gateway).
    if ($screen->id === 'woocommerce_page_wc-settings' || strpos($screen->id, 'woocommerce_page_wc-settings') !== false) {
        wp_enqueue_script(
            'easytransac-gateway-js',
            plugins_url('assets/admin/js/setting-gateway.js', EASYTRANSAC_MAIN_FILE),
            ['jquery'],
            null,
            true
        );
        wp_enqueue_script(
            'easytransac-admin-js',
            plugins_url('assets/admin/js/admin-unified.js', EASYTRANSAC_MAIN_FILE),
            ['jquery'],
            null,
            true
        );

        // Données partagées côté JS (logos).
        wp_localize_script('easytransac-gateway-js', 'EasytransacGateways', [
            'logoEasy'       => '', //plugins_url('assets/admin/icons/easytransac.png', EASYTRANSAC_MAIN_FILE),
            'logoSepa'       => plugins_url('assets/admin/icons/sepa.svg', EASYTRANSAC_MAIN_FILE),
            'logoPayBank'    => plugins_url('assets/admin/icons/paybybank.svg', EASYTRANSAC_MAIN_FILE),
            'logoCb'         => plugins_url('assets/admin/icons/cbs_all.svg', EASYTRANSAC_MAIN_FILE),
        ]);
    }
});

/**
 * Charge l’autoloader de Composer si disponible.
 *
 * @return void
 */
if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require __DIR__ . '/vendor/autoload.php';
}

/**
 * Initialise le plugin une fois que WooCommerce est entièrement chargé.
 *
 * Démarre la séquence d’initialisation principale (enregistrement des gateways,
 * hooks, intégrations Blocks, etc.) via \EasyTransacWoo\Plugin::init().
 *
 * @return void
 */
add_action('plugins_loaded', function (): void {
    if (class_exists('WooCommerce')) {
        \EasyTransacWoo\Plugin::init();
    }
});
