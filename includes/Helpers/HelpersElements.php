<?php

namespace EasyTransacWoo\Helpers;

class HelpersElements
{
    /* ==========================
     *  PUBLIC: BOOT DES HOOKS
     * ========================== */
    public static function boot(): void
    {
        // 👉 Nouveau : masquer les boutons sur /order-pay/
        add_action('wp', [self::class, 'hiderPayBtnViewOrder']);
        add_action('wp', [self::class, 'hiderPayBtnAccountOrder']);
        add_action('wp', [self::class, 'hiderPayBtnOrderReceved']);


    }

    /* ==========================
     *  DETECTION CHECKOUT
     * ========================== */
    /**
    * Masque les boutons "Payer" et "Annuler" sur la page /checkout/order-pay/.
    */
    public static function hiderPayBtnViewOrder(): void
    {
        
        if ( function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('view-order') ) {
            $order_id = absint( get_query_var('view-order') );
            if ( ! $order_id ) return;

            $order = wc_get_order( $order_id );
            if ( ! $order || ! in_array( $order->get_payment_method(), [ 'easytransac', 'easytransac-sdd', 'easytransac-paybybank' ], true ) ) return;
             $url = plugins_url('assets/js/hidden.js', EASYTRANSAC_MAIN_FILE);
             wp_enqueue_script( 'hidden-script', $url , array( 'jquery' ));
        }

    }

    public static function hiderPayBtnAccountOrder()
    {
        if ( function_exists('is_account_page') && is_account_page() && is_wc_endpoint_url('orders') ) {
            if ( ! is_user_logged_in() ) {
                return;
            }

            $customer_id = get_current_user_id();

            // Même logique que Woo pour le per-page (modifiable par filtre)
            $per_page = (int) apply_filters('woocommerce_my_account_my_orders_per_page', 15);

            // Récupère les commandes récentes de l’utilisateur
            $orders = wc_get_orders([
                'type'     => 'shop_order',
                'customer' => $customer_id,
                'limit'    => $per_page,      // évite de charger trop
                'orderby'  => 'date',
                'order'    => 'DESC',
                'return'   => 'objects',
                // 'status' => array('pending','processing','completed','failed','cancelled','refunded','on-hold'),
            ]);

            // Exemple : afficher une liste compacte (ou utilise ces données comme tu veux)
            if ( $orders ) {
                foreach ( $orders as $order ) {
                    /** @var WC_Order $order */
                    $order_id      = $order->get_id();
                    $method_id     = $order->get_payment_method();         // ex: easytransac-sdd
                    $method_title  = $order->get_payment_method_title();   // ex: SEPA Direct Debit
                    $status_slug   = $order->get_status();                 // ex: pending
                    $status_label  = wc_get_order_status_name( $status_slug ); // ex: En attente
                    // Exemple si tu veux filtrer uniquement EasyTransac :
                    if ( in_array( $method_id, ['easytransac','easytransac-unified','easytransac-sdd','easytransac-paybybank'], true ) ) { 
                        if ($status_slug != 'processing' || $status_slug != 'completed') {
                            $url = plugins_url('assets/js/hidden.js', EASYTRANSAC_MAIN_FILE);
                            wp_enqueue_script( 'hidden-script', $url , array( 'jquery' ));
                        }
                    }
                }
            }
        }

    }

    public static function hiderPayBtnOrderReceved()
    {
        if ( function_exists('is_order_received_page') && is_order_received_page() ) {
            $order_id = absint( get_query_var('order-received') );

            if ( ! $order_id && isset($_GET['key']) ) {
                // Fallback au cas où Woo utilise une clé d’ordre
                $maybe_id = wc_get_order_id_by_order_key( sanitize_text_field( $_GET['key'] ) );
                if ( $maybe_id ) {
                    $order_id = (int) $maybe_id;
                }
            }

            if ( $order_id ) {
                $order = wc_get_order( $order_id );
                if ( $order ) {
                    $status_slug =  $order->get_status();
                    $method_id = $order->get_payment_method();
                    if ( in_array( $method_id, ['easytransac','easytransac-unified','easytransac-sdd','easytransac-paybybank'], true ) ) { 
                        if ($status_slug != 'processing' || $status_slug != 'completed') {
                            $url = plugins_url('assets/js/hidden.js', EASYTRANSAC_MAIN_FILE);
                            wp_enqueue_script( 'hidden-script', $url , array( 'jquery' ));
                        }
                    }
                }
            }
        }

    }

    /**
     * Vrai si on est sur l’endpoint "order-pay".
     */
    public static function is_order_pay_endpoint(): bool
    {
        return function_exists('is_wc_endpoint_url')
            && is_checkout()
            && is_wc_endpoint_url('order-pay');
    }

    /**
     * Vrai si le checkout est le bloc Gutenberg (Woo Blocks / React).
     */
    public static function is_block_checkout(): bool
    {
        if (!is_checkout() || is_admin()) {
            return false;
        }

        // 1) Détection du bloc sur la page
        if (function_exists('has_block') && is_singular()) {
            $post = get_post();
            if ($post && has_block('woocommerce/checkout', $post)) {
                return true;
            }
        }

        // 2) Scripts/Actions des Blocks déjà présents
        if (function_exists('wp_script_is')) {
            if (wp_script_is('wc-blocks-checkout', 'enqueued')
                || wp_script_is('wc-checkout-block', 'enqueued')) {
                return true;
            }
        }
        if (function_exists('did_action')) {
            if (did_action('woocommerce_blocks_enqueue_checkout_block_scripts')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Vrai si le checkout est classique (shortcode) ou l’endpoint order-pay.
     */
    public static function is_classic_checkout(): bool
    {
        if (!is_checkout()) {
            return false;
        }

        if (self::is_order_pay_endpoint()) {
            return true;
        }

        if (function_exists('has_shortcode') && is_singular()) {
            $post = get_post();
            if ($post && has_shortcode($post->post_content, 'woocommerce_checkout')) {
                return true;
            }
        }

        return !self::is_block_checkout();
    }

    /* ==========================
     *  CIBLAGE COMMANDES ET STATUTS
     * ========================== */

    /**
     * Vrai si la commande utilise une des méthodes EasyTransac.
     */
    public static function isEasytransacMethod($order): bool
    {
        return in_array($order->get_payment_method(), [
            'easytransac',
            'easytransac-unified',
            'easytransac-sdd',
            'easytransac-paybybank',
        ], true);
    }

    /**
     * Vrai si statut à bloquer (failed/pending).
     */
    public static function isBlockedStatus($order): bool
    {
        return $order->has_status(['failed', 'pending']);
    }

    /* ==========================
     *  1) MON COMPTE > COMMANDES
     * ========================== */

    /**
     * Retire l’action "pay" dans la liste des commandes (Mon compte)
     * pour EasyTransac + failed/pending.
     */
    public static function filterMyAccountActions(array $actions, $order): array
    {
        if (self::isEasytransacMethod($order) && self::isBlockedStatus($order)) {
            unset($actions['pay']);
        }
        return $actions;
    }

    /**
     * Empêche WooCommerce de considérer la commande "payable"
     * -> pas de génération de lien/bouton "Payer".
     */
    public static function filterValidStatusesForPayment(array $statuses, $order): array
    {
        if (self::isEasytransacMethod($order) && self::isBlockedStatus($order)) {
            return []; // aucun statut payable
        }
        return $statuses;
    }

    /* ==========================
     *  2) BLOCAGE order-pay
     * ========================== */

    /**
     * Bloque /checkout/order-pay/{id}/ pour EasyTransac + failed/pending
     * et redirige vers "Voir la commande".
     */
    public static function maybeBlockOrderPay(): void
    {
        if (!function_exists('is_wc_endpoint_url') || !is_wc_endpoint_url('order-pay')) {
            return;
        }

        $order_id = absint(get_query_var('order-pay'));
        if (!$order_id && isset($_GET['key'])) { // fallback par clé
            $maybe_id = wc_get_order_id_by_order_key(sanitize_text_field($_GET['key']));
            if ($maybe_id) {
                $order_id = (int) $maybe_id;
            }
        }
        if (!$order_id) {
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order || !self::isEasytransacMethod($order) || !self::isBlockedStatus($order)) {
            return;
        }

        if (function_exists('wc_add_notice')) {
            wc_add_notice(__('Payment retry is disabled for this order.', 'easytransac_woocommerce'), 'notice');
        }

        $my_account     = wc_get_page_permalink('myaccount');
        $view_order_url = wc_get_endpoint_url('view-order', $order_id, $my_account);

        wp_safe_redirect($view_order_url ?: $my_account);
        exit;
    }

    /* ==========================
     *  3) PAGE order-received
     * ========================== */

    /**
     * Supprime les actions (Payer / Annuler / Commander à nouveau) sur order-received
     * pour EasyTransac + failed/pending.
     */
    public static function maybeStripOrderReceivedActions(): void
    {
        if (!function_exists('is_order_received_page') || !is_order_received_page()) {
            return;
        }

        // Récupération robuste de l’order_id (ID direct ou via order key)
        $order_id = absint(get_query_var('order-received'));
        if (!$order_id && isset($_GET['key'])) {
            $maybe_id = wc_get_order_id_by_order_key(sanitize_text_field($_GET['key']));
            if ($maybe_id) {
                $order_id = (int) $maybe_id;
            }
        }
        if (!$order_id) {
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order || !self::isEasytransacMethod($order) || !self::isBlockedStatus($order)) {
            return;
        }

        // Retirer les sorties standard WooCommerce
        remove_action('woocommerce_order_details_after_order_table', 'woocommerce_order_again_button');
        remove_action('woocommerce_order_details_after_order_table', 'woocommerce_payment_again', 10);
        remove_action('woocommerce_order_details_after_order_table', 'woocommerce_view_order_again_button', 10);

        // Masque CSS de sécurité pour thèmes qui ajouteraient des actions custom
        add_action('wp_head', function () {
            echo '<style>
                .woocommerce-order .order_actions,
                .woocommerce .order-actions,
                .woocommerce-order-overview + .order_actions,
                .woocommerce-order .button.pay,
                .woocommerce-order .button.cancel,
                .woocommerce-order .button.order-again {
                    display: none !important;
                }
            </style>';
        });
    }
}
