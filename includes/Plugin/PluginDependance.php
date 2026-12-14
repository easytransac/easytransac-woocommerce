<?php

namespace EasyTransacWoo\Plugin;

use EasyTransacWoo\Gateway\UnifiedGateway;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

/**
 * Déclarations et dépendances "transverses" du plugin (assets, compat Woo, colonnes admin, liens d'action).
 *
 * Responsabilités :
 * - Chargement des traductions.
 * - Déclaration des compatibilités WooCommerce (COT/HPOS, Blocks).
 * - Enregistrement des colonnes d'admin (commandes/abonnements en Legacy et HPOS).
 * - Ajout du lien "Réglages" sur la page Extensions.
 * - Messages front de remerciement/erreur liés au paiement.
 * - Enqueue des assets (admin et front).
 *
 * @package EasyTransacWoo
 */
class PluginDependance
{
    /**
     * Enregistre tous les hooks nécessaires aux assets, compat Woo, colonnes admin et liens d'actions.
     *
     * - `plugins_loaded` : charge le textdomain.
     * - `before_woocommerce_init` : déclare la compatibilité COT/Blocks.
     * - `admin_init` : enregistre les colonnes admin Legacy/HPOS.
     * - `plugin_action_links_{plugin}` : ajoute le lien "Réglages".
     * - `woocommerce_before_thankyou` : affiche un message d'échec si nécessaire.
     * - `admin_enqueue_scripts` : charge les scripts d'alerte en admin.
     * - `wp_enqueue_scripts` : charge le CSS du checkout unifié.
     *
     * @return void
     */
    public static function hooksPluginAssets(): void
    {
        // Traductions
        add_action('plugins_loaded', [self::class, 'loadTextdomain']);

        // Compat WooCommerce (COT, Blocks)
        add_action('before_woocommerce_init', [ self::class, 'registerCompatibility' ]);

        // Colonnes admin (commandes + abonnements / legacy + HPOS)
        add_action('admin_init', [ self::class, 'registerAdminColumns' ]);

        // Lien "Réglages" dans la page des extensions
        add_filter('plugin_action_links_' . plugin_basename(EASYTRANSAC_MAIN_FILE), [self::class, 'pluginLinks']);

        // Messages front
        add_action('woocommerce_before_thankyou', [ self::class, 'customMessageSdd' ], 20);

        // Assets admin
        add_action('admin_enqueue_scripts', [ self::class, 'checkoutAdminAlert' ]);

        // Assets front (CSS checkout unifié)
        add_action('wp_enqueue_scripts', [ self::class, 'checkoutAssets' ]);
    }

    /**
     * Charge les traductions du plugin.
     *
     * @return void
     */
    public static function loadTextdomain(): void
    {
        load_plugin_textdomain(
            'easytransac_woocommerce',
            false,
            dirname(plugin_basename(EASYTRANSAC_MAIN_FILE)) . '/i18n/languages/'
        );
    }

    /**
     * Déclare la compatibilité WooCommerce (Custom Order Tables / HPOS et Cart/Checkout Blocks).
     *
     * @return void
     */
    public static function registerCompatibility(): void
    {
        if (class_exists(FeaturesUtil::class)) {
            FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
            FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
        }
    }

    // ===== Colonnes admin =====

    /**
     * Enregistre les colonnes "Paiement" pour commandes et abonnements
     * en Legacy (posts) et HPOS (tables personnalisées).
     *
     * @return void
     */
    public static function registerAdminColumns(): void
    {
        // Legacy: commandes
        add_filter('manage_edit-shop_order_columns', [ self::class, 'addPaymentColumnOrdersLegacy' ], 20);
        add_action('manage_shop_order_posts_custom_column', [ self::class, 'renderPaymentColumnOrdersLegacy' ], 20, 2);

        // Legacy: abonnements
        add_filter('manage_edit-shop_subscription_columns', [ self::class, 'addPaymentColumnSubsLegacy' ], 20);
        add_action('manage_shop_subscription_posts_custom_column', [ self::class, 'renderPaymentColumnSubsLegacy' ], 20, 2);

        // HPOS: commandes
        add_filter('manage_woocommerce_page_wc-orders_columns', [ self::class, 'addPaymentColumnOrdersHpos' ], 20);
        add_action('manage_woocommerce_page_wc-orders_custom_column', [ self::class, 'renderPaymentColumnOrdersHpos' ], 20, 2);

        // HPOS: abonnements
        add_filter('manage_woocommerce_page_wc-orders--shop_subscription_columns', [ self::class, 'addPaymentColumnSubsHpos' ], 20);
        add_action('manage_woocommerce_page_wc-orders--shop_subscription_custom_column', [ self::class, 'renderPaymentColumnSubsHpos' ], 20, 2);
    }

    /**
     * Ajoute un lien "Réglages" sur la ligne du plugin dans la page des extensions.
     *
     * @param array<int,string> $links Liens existants.
     * @return array<int,string> Liens complétés.
     */
    public static function pluginLinks($links): array
    {
        $mylinks = [
            '<a href="' . admin_url('admin.php?page=wc-settings&tab=checkout&section=' . UnifiedGateway::ID) . '">' . __('Settings') . '</a>',
        ];
        return array_merge($links, $mylinks);
    }

    /**
     * Affiche un message d'erreur sur la page de remerciement si le paiement a échoué
     * pour les méthodes EasyTransac (CB/SEPA/PBB).
     *
     * @param int|string $order_id ID de la commande affichée sur la page "thank you".
     * @return void
     */
    public static function customMessageSdd($order_id)
    {
        if (!$order_id) return;
        $order = wc_get_order($order_id);
        if (!$order) return;

        if (
            $order->has_status('failed')
            && (
                $order->get_payment_method() === 'easytransac-sdd'
                || $order->get_payment_method() === 'easytransac-paybybank'
                || $order->get_payment_method() === 'easytransac'
            )
        ) {
            wc_print_notice(
                __('Your payment was declined. Please try again with another payment method or contact your bank.', 'easytransac_woocommerce'),
                'error'
            );
        }
    }

    /**
     * Charge les scripts/styles d'alerte en back-office sur les écrans de commandes WooCommerce.
     *
     * - Ajoute SweetAlert2,
     * - Ajoute le style et le script personnalisés,
     * - Localise des chaînes traduisibles pour JS,
     * - Masque certaines notices WooCommerce par CSS (inline).
     *
     * @return void
     */
    public static function checkoutAdminAlert()
    {
        // On ne charge que dans l’admin WooCommerce (page de commande)
        $screen = get_current_screen();

        if (empty($screen) || ($screen->id !== 'woocommerce_page_wc-orders' && $screen->post_type !== 'shop_order')) {
            return;
        }

        // Charge SweetAlert2 depuis le plugin (packagé)
        // wp_enqueue_script(
        //     'sweetalert2',
        //     plugin_dir_url(EASYTRANSAC_MAIN_FILE) . 'assets/admin/js/sweetalert2@11.js',
        //     [],
        //     '11.10.0',
        //     true
        // );

        // wp_enqueue_style(
        //     'custom_alert_style',
        //     plugin_dir_url(EASYTRANSAC_MAIN_FILE) . 'assets/admin/js/checkout-admin-alert.css',
        //     false,
        //     '1.0.0'
        // );

        // // Script personnalisé d’alerte
        // wp_enqueue_script(
        //     'custom_alert_script',
        //     plugin_dir_url(EASYTRANSAC_MAIN_FILE) . 'assets/admin/js/checkout-admin-alert.js',
        //     ['jquery', 'sweetalert2'],
        //     '1.0.1',
        //     true
        // );

        // // Variables JS traduisibles et pratiques
        // wp_localize_script('custom_alert_script', 'ETAdminAlert', [
        //     'successTitle' => __('Refund processed', 'easytransac_woocommerce'),
        //     'successText'  => __('The refund was successfully completed.', 'easytransac_woocommerce'),
        //     'errorTitle'   => __('Refund failed', 'easytransac_woocommerce'),
        //     'unknownError' => __('An unknown error occurred.', 'easytransac_woocommerce'),
        // ]);

        // Masque certaines notices Woo standard
        wp_add_inline_style(
            'woocommerce_admin_styles',
            '.woocommerce-error,.notice-error,.error,.updated,.notice-success{display:none!important;}'
        );
    }

    /**
     * Enqueue le style front du checkout unifié (Blocks).
     *
     * @return void
     */
    public static function checkoutAssets()
    {
        wp_enqueue_style(
            'wc-easytransac-unified-blocks-style',
            plugin_dir_url(EASYTRANSAC_MAIN_FILE) . 'assets/css/checkout-unified.css',
            [],
            defined('EASYTRANSAC_VERSION') ? EASYTRANSAC_VERSION : null
        );
    }

    // ===== Méthodes de rendu/colonnes (signatures attendues par WP) =====

    /**
     * Ajoute la colonne "Paiement" (Legacy orders – post types classiques).
     *
     * @param array<string,string> $columns Colonnes existantes.
     * @return array<string,string>
     */
    public static function addPaymentColumnOrdersLegacy(array $columns): array
    {
        $columns['payment_method_readable'] = __('Paiement', 'woocommerce');
        return $columns;
    }

    /**
     * Rendu de la colonne "Paiement" (Legacy orders).
     *
     * @param string $column  Slug de la colonne.
     * @param int    $post_id ID de la commande (post ID).
     * @return void
     */
    public static function renderPaymentColumnOrdersLegacy(string $column, int $post_id): void
    {
        if ($column !== 'payment_method_readable') return;
        $order = wc_get_order($post_id);
        if (!$order) return;
        echo esc_html($order->get_payment_method_title());
        echo '<br><code>' . esc_html($order->get_payment_method()) . '</code>';
    }

    /**
     * Ajoute la colonne "Paiement" (Legacy subscriptions – post types classiques).
     *
     * @param array<string,string> $columns Colonnes existantes.
     * @return array<string,string>
     */
    public static function addPaymentColumnSubsLegacy(array $columns): array
    {
        $columns['payment_method_readable'] = __('Paiement', 'woocommerce');
        return $columns;
    }

    /**
     * Rendu de la colonne "Paiement" (Legacy subscriptions).
     *
     * @param string $column  Slug de la colonne.
     * @param int    $post_id ID de l’abonnement (post ID).
     * @return void
     */
    public static function renderPaymentColumnSubsLegacy(string $column, int $post_id): void
    {
        if ($column !== 'payment_method_readable') return;
        if (!function_exists('wcs_get_subscription')) return;
        $sub = wcs_get_subscription($post_id);
        if (!$sub) return;
        echo esc_html($sub->get_payment_method_title());
        echo '<br><code>' . esc_html($sub->get_payment_method()) . '</code>';
    }

    /**
     * Ajoute la colonne "Paiement" (HPOS orders – tables personnalisées).
     *
     * @param array<string,string> $columns Colonnes existantes.
     * @return array<string,string>
     */
    public static function addPaymentColumnOrdersHpos(array $columns): array
    {
        $columns['payment_method_readable'] = __('Paiement', 'woocommerce');
        return $columns;
    }

    /**
     * Rendu de la colonne "Paiement" (HPOS orders).
     *
     * @param string     $column   Slug de la colonne.
     * @param int|string $order_id ID de la commande (HPOS peut fournir une string).
     * @return void
     */
    public static function renderPaymentColumnOrdersHpos(string $column, $order_id): void
    {
        if ($column !== 'payment_method_readable') return;
        $order = wc_get_order($order_id);
        if (!$order) return;
        echo esc_html($order->get_payment_method_title());
        echo '<br><code>' . esc_html($order->get_payment_method()) . '</code>';
    }

    /**
     * Ajoute la colonne "Paiement" (HPOS subscriptions – tables personnalisées).
     *
     * @param array<string,string> $columns Colonnes existantes.
     * @return array<string,string>
     */
    public static function addPaymentColumnSubsHpos(array $columns): array
    {
        $columns['payment_method_readable'] = __('Paiement', 'woocommerce');
        return $columns;
    }

    /**
     * Rendu de la colonne "Paiement" (HPOS subscriptions).
     *
     * @param string     $column          Slug de la colonne.
     * @param int|string $subscription_id ID de l’abonnement (HPOS peut fournir une string).
     * @return void
     */
    public static function renderPaymentColumnSubsHpos(string $column, $subscription_id): void
    {
        if ($column !== 'payment_method_readable') return;
        if (function_exists('wcs_get_subscription')) {
            $sub = wcs_get_subscription($subscription_id);
        } else {
            $sub = wc_get_order($subscription_id);
        }
        if (!$sub) return;
        echo esc_html($sub->get_payment_method_title());
        echo '<br><code>' . esc_html($sub->get_payment_method()) . '</code>';
    }
}
