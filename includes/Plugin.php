<?php

namespace EasyTransacWoo;

use EasyTransacWoo\Gateway\UnifiedGateway;
use EasyTransacWoo\Hooks\StockCancelHook;
// === NEW: proxys (front Classic) ===
use EasyTransacWoo\Gateway\Submethod\CardGateway;
use EasyTransacWoo\Gateway\Submethod\SepaGateway;
use EasyTransacWoo\Gateway\Submethod\PbbGateway;

use EasyTransacWoo\Helpers\HelpersElements;

use EasyTransacWoo\Plugin\PluginHook;
use EasyTransacWoo\Plugin\PluginDependance;

// === NEW: Blocks (front Checkout block) ===
use EasyTransacWoo\Blocks\BlockCheckoutCard;
use EasyTransacWoo\Blocks\BlockCheckoutSepa;
use EasyTransacWoo\Blocks\BlockCheckoutPbb;

/**
 * Bootstrap principal du plugin EasyTransac pour WooCommerce.
 *
 * Responsabilités :
 * - Enregistrement de la passerelle unifiée + proxys côté WooCommerce.
 * - Chargement des traductions et déclaration de compatibilités WooCommerce.
 * - Définition des endpoints wc-api pour les retours PSP (callbacks).
 * - Enqueue des assets front (CSS du checkout Blocks).
 * - Initialisation des hooks métier (ex. annulation de stock).
 * - Intégration WooCommerce Blocks (méthodes de paiement au checkout).
 *
 * @package EasyTransacWoo
 */
class Plugin
{
    /**
     * Point d’entrée d’initialisation.
     *
     * Enregistre les passerelles de paiement, prépare les hooks Subscriptions
     * (noop sur paiements planifiés), initialise les hooks métier, et démarre
     * les helpers UI.
     *
     * @return void
     */
    public static function init(): void
    {
        if (!class_exists('WC_Payment_Gateway')) return;

        // Enregistre la gateway unifiée (page de réglages unique) + 3 proxys (affichage front)
        add_filter('woocommerce_payment_gateways', function($methods) {
            // Settings page = UnifiedGateway (conserve)
            $methods[] = UnifiedGateway::class;

            // NEW: proxys visibles en front si activés dans les réglages de l’unifiée
            $methods[] = CardGateway::class;
            $methods[] = SepaGateway::class;
            $methods[] = PbbGateway::class;
            return $methods;
        });

        // === NO-OP pour les paiements récurrents planifiés (cron) ===
        // On s'assure que les hooks existent même si DependanceGateway n'est pas instanciée.
        add_action('init', function() {
            $ids = [
                'easytransac',          // CB (CardGateway)
                'easytransac-sdd',      // SEPA (SepaGateway)
                'easytransac-paybybank',// PBB (PbbGateway)
                'easytransac-unified',  // identifiant de la gateway unifiée
            ];

            foreach ($ids as $gid) {
                add_action(
                    "woocommerce_scheduled_subscription_payment_{$gid}",
                    [ \EasyTransacWoo\Plugin::class, 'scheduled_subscription_payment_noop' ],
                    10,
                    2
                );
            }

            // Filet de sécurité: si Subscriptions appelle le hook générique
            add_action(
                'woocommerce_scheduled_subscription_payment',
                [ \EasyTransacWoo\Plugin::class, 'scheduled_subscription_payment_noop' ],
                10,
                1
            );
        });

        PluginHook::hooksPlugin();

        PluginDependance::hooksPluginAssets();
        // Hook d’annulation de stock si commande non payée
        StockCancelHook::init();

        HelpersElements::boot();

        self::registerBlocks();

    }

    /**
    * Handler neutre pour les paiements récurrents planifiés (Action Scheduler).
    *
    * Deux signatures possibles selon le hook:
    * - woocommerce_scheduled_subscription_payment_{gateway} -> ($amount_to_charge, \WC_Order $renewal_order)
    * - woocommerce_scheduled_subscription_payment          -> ($subscription_id)
    *
    * @param mixed $amount_or_subscription_id Montant prévu (float) OU ID de subscription (int) selon le hook.
    * @param mixed $renewal_order             \WC_Order de renouvellement (ou null si hook générique).
    * @return void
    */
    public static function scheduled_subscription_payment_noop( $amount_or_subscription_id = null, $renewal_order = null ) : void
    {
        try {
            // Cas 1 : hooks spécifiques aux gateways -> on a un WC_Order de renouvellement
            if ( $renewal_order instanceof \WC_Order ) {
                $amount_to_charge = $amount_or_subscription_id;
                $amount_label     = is_numeric($amount_to_charge)
                    ? ( function_exists('wc_price') ? wc_price((float) $amount_to_charge) : (string) $amount_to_charge )
                    : (string) $amount_to_charge;

                $renewal_order->add_order_note(
                    sprintf(
                        /* translators: %s: amount to charge */
                        __('Scheduled recurring payment (%s) ignored on site. Charge handled by Easytransac; the webhook will update the order.', 'easytransac_woocommerce'),
                        $amount_label
                    )
                );
                // ⛔ Ne pas toucher au statut ici
                return;
            }

            // Cas 2 : hook générique -> on reçoit un subscription_id (int|string)
            if ( is_scalar($amount_or_subscription_id) && function_exists('wcs_get_subscription') ) {
                $subscription_id = (int) $amount_or_subscription_id;
                $subscription    = wcs_get_subscription( $subscription_id );

                if ( $subscription instanceof \WC_Subscription ) {
                    // On essaie d’annoter la dernière commande de renouvellement si dispo,
                    // sinon, à défaut, la dernière commande liée.
                    $order = null;
                    if ( method_exists($subscription, 'get_last_order') ) {
                        $order = $subscription->get_last_order('renewal');
                        if ( ! $order ) {
                            $order = $subscription->get_last_order('any');
                        }
                    }

                    if ( $order instanceof \WC_Order ) {
                        $order->add_order_note(
                            __('Scheduled recurring payment (generic hook) ignored on site. Charge handled by Easytransac; the webhook will update the order.', 'easytransac_woocommerce')
                        );
                        // ⛔ Ne pas toucher au statut ici
                    } else {
                        // Pas d’ordre accessible : on annote la subscription.
                        $subscription->add_order_note(
                            __('Scheduled recurring payment (generic hook) ignored on site. Waiting for Easytransac webhook.', 'easytransac_woocommerce')
                        );
                        // ⛔ Ne pas changer le statut de la subscription non plus
                    }
                }
                return;
            }

            // Sinon : rien à faire (sécurité)
        } catch (\Throwable $e) {
            // Ne surtout pas lever d’exception (Action Scheduler marquerait l’action en "failed")
            if ( $renewal_order instanceof \WC_Order ) {
                $renewal_order->add_order_note(sprintf(
                    /* translators: %s: error message */
                    __('scheduled_subscription_payment_noop error: %s', 'easytransac_woocommerce'),
                    $e->getMessage()
                ));
            } elseif ( isset($subscription) && $subscription instanceof \WC_Subscription ) {
                $subscription->add_order_note(sprintf(
                    __('scheduled_subscription_payment_noop error: %s', 'easytransac_woocommerce'),
                    $e->getMessage()
                ));
            }
        }
    }


    /** ---------- Legacy commandes ---------- */

    /**
     * Ajoute la colonne "Paiement" (legacy orders – post types classiques).
     *
     * @param array<string,string> $columns Tableau des colonnes existantes (slug => label).
     * @return array<string,string> Tableau des colonnes enrichi.
     */
    public static function add_payment_column_orders_legacy(array $columns): array {
        $columns['payment_method_readable'] = __('Payment', 'easytransac_woocommerce');
        return $columns;
    }

    /**
     * Rendu de la colonne "Paiement" (legacy orders).
     *
     * @param string $column  Slug de la colonne en cours de rendu.
     * @param int    $post_id ID de la commande (post ID).
     * @return void
     */
    public static function render_payment_column_orders_legacy(string $column, int $post_id): void {
        if ($column !== 'payment_method_readable') return;
        $order = wc_get_order($post_id);
        if (!$order) return;
        echo esc_html($order->get_payment_method_title());
        echo '<br><code>' . esc_html($order->get_payment_method()) . '</code>';
    }

    /** ---------- Legacy abonnements ---------- */

    /**
     * Ajoute la colonne "Paiement" (legacy subscriptions – post types classiques).
     *
     * @param array<string,string> $columns Tableau des colonnes existantes (slug => label).
     * @return array<string,string> Tableau des colonnes enrichi.
     */
    public static function add_payment_column_subs_legacy(array $columns): array {
        $columns['payment_method_readable'] = __('Payment', 'easytransac_woocommerce');
        return $columns;
    }

    /**
     * Rendu de la colonne "Paiement" (legacy subscriptions).
     *
     * @param string $column  Slug de la colonne en cours de rendu.
     * @param int    $post_id ID de l’abonnement (post ID).
     * @return void
     */
    public static function render_payment_column_subs_legacy(string $column, int $post_id): void {
        if ($column !== 'payment_method_readable') return;
        if (!function_exists('wcs_get_subscription')) return;
        $sub = wcs_get_subscription($post_id);
        if (!$sub) return;
        echo esc_html($sub->get_payment_method_title());
        echo '<br><code>' . esc_html($sub->get_payment_method()) . '</code>';
    }

    /** ---------- HPOS commandes ---------- */

    /**
     * Ajoute la colonne "Paiement" (HPOS orders – tables personnalisées).
     *
     * @param array<string,string> $columns Tableau des colonnes existantes (slug => label).
     * @return array<string,string> Tableau des colonnes enrichi.
     */
    public static function add_payment_column_orders_hpos(array $columns): array {
        $columns['payment_method_readable'] = __('Payment', 'easytransac_woocommerce');
        return $columns;
    }

    /**
     * Rendu de la colonne "Paiement" (HPOS orders).
     *
     * @param string     $column   Slug de la colonne en cours de rendu.
     * @param int|string $order_id Identifiant de la commande (selon HPOS peut être string).
     * @return void
     */
    public static function render_payment_column_orders_hpos(string $column, $order_id): void {
        if ($column !== 'payment_method_readable') return;
        $order = wc_get_order($order_id);
        if (!$order) return;
        echo esc_html($order->get_payment_method_title());
        echo '<br><code>' . esc_html($order->get_payment_method()) . '</code>';
    }

    /** ---------- HPOS abonnements ---------- */

    /**
     * Ajoute la colonne "Paiement" (HPOS subscriptions – tables personnalisées).
     *
     * @param array<string,string> $columns Tableau des colonnes existantes (slug => label).
     * @return array<string,string> Tableau des colonnes enrichi.
     */
    public static function add_payment_column_subs_hpos(array $columns): array {
        $columns['payment_method_readable'] = __('Payment', 'easytransac_woocommerce');
        return $columns;
    }

    /**
     * Rendu de la colonne "Paiement" (HPOS subscriptions).
     *
     * @param string     $column          Slug de la colonne en cours de rendu.
     * @param int|string $subscription_id Identifiant de l’abonnement (selon HPOS peut être string).
     * @return void
     */
    public static function render_payment_column_subs_hpos(string $column, $subscription_id): void {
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

    /**
     * Enregistre les 3 méthodes de paiement pour WooCommerce Blocks (Checkout).
     *
     * - Card, SEPA, PayByBank via classes d'intégration Blocks dédiées.
     * - Remplace l’ancienne BlockCheckoutUnified.
     *
     * @return void
     */
    public static function registerBlocks(): void
    {
        if (!class_exists('\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
            return;
        }

        add_action('woocommerce_blocks_payment_method_type_registration', function($registry) {
            $registry->register(new BlockCheckoutCard());
            $registry->register(new BlockCheckoutSepa());
            $registry->register(new BlockCheckoutPbb());
        });
    }

    public static function resolve_submethod_from_subscription( $subscription ) {

        if ( ! $subscription instanceof \WC_Subscription ) {
            return 'card';
        }

        // On récupère la commande parent (plus fiable)
        $parent_id = $subscription->get_parent_id();
        $parent_order = $parent_id ? wc_get_order($parent_id) : null;

        if ( $parent_order instanceof \WC_Order ) {
            $pm = $parent_order->get_payment_method();
        } else {
            $pm = $subscription->get_payment_method();
        }

        $map = [
            'easytransac'           => 'card',
            'easytransac-sdd'       => 'sepa',
            'easytransac-paybybank' => 'pbb',
        ];

        return $map[$pm] ?? 'card';
    }
}
