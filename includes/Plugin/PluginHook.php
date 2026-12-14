<?php

namespace EasyTransacWoo\Plugin;

use EasyTransacWoo\Gateway\Dependance\DependanceGateway;
use EasyTransacWoo\Gateway\Submethod\CardGateway;
use EasyTransacWoo\Gateway\UnifiedGateway;
use EasyTransacWoo\Gateway\UtilsGateway;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

/**
 * Regroupe les hooks "globaux" du plugin EasyTransac pour WooCommerce.
 *
 * Responsabilités :
 * - Déclaration des endpoints `wc-api` pour recevoir les callbacks PSP.
 * - Redirections des anciens endpoints vers un handler unique.
 * - Restauration du panier lors d'un cancel et synchronisation des statuts.
 * - Sanitation des paramètres sensibles (`OrderId`) sur les endpoints.
 * - Synchronisation WP -> EasyTransac lors des annulations d'abonnements/commandes.
 * - Désactivation de certains hooks Subscriptions conflictuels.
 * - Enregistrement des méthodes de paiement pour WooCommerce Blocks.
 *
 * @package EasyTransacWoo
 */
class PluginHook
{
    /**
     * Déclare tous les hooks de bootstrap du plugin.
     *
     * - Enregistre le handler unique `woocommerce_api_easytransac`.
     * - Redirige les endpoints historiques (sdd, paybybank) vers le handler unique.
     * - Ajoute la restauration de panier en cas de cancel.
     * - Sanitize `OrderId` sur les callbacks wc-api EasyTransac.
     * - Synchronise les annulations (abonnements et commandes).
     * - Déclenche l'initialisation tardive des compatibilités/plugins associés.
     *
     * @return void
     */
    public static function hooksPlugin(): void
    {
        // Endpoints wc-api pour les retours PSP
        add_action('woocommerce_api_easytransac', [ self::class, 'easytransacApiWc' ] );
        add_action('wp_ajax_easytransac_dropin_session', [ self::class, 'easytransacDropinSession' ]);
        add_action('wp_ajax_nopriv_easytransac_dropin_session', [ self::class, 'easytransacDropinSession' ]);

        // Compat ascendante : anciens endpoints redirigés vers l’unique handler.
        // IMPORTANT : ne PAS appeler DependanceGateway ici pour éviter un double-traitement.
        add_action('woocommerce_api_easytransac-sdd', function () {
            do_action('woocommerce_api_easytransac');
        });
        add_action('woocommerce_api_easytransac-paybybank', function () {
            do_action('woocommerce_api_easytransac');
        });

        // Restauration panier si cancel
        add_action( 'template_redirect',  [ self::class, 'cancelOrder' ], 2);
        add_action( 'woocommerce_cart_emptied', [ self::class, 'cancelDropinOrderWhenCartEmptied' ] );

        // Sanitize OrderId sur wc-api=easytransac
        add_action('init', [self::class, 'sanitizeWcApiOrderid'], 0);

        // Synchroniser l'annulation WP -> EasyTransac
        add_action('woocommerce_subscription_status_cancelled',  [self::class, 'subscriptionStatusCancel'], 10, 1);
        add_action('woocommerce_order_status_changed', [self::class, 'orderStatusChanged'] , 10, 4);

        // Initialisations tardives (désactive hooks Subscriptions conflictuels, etc.)
        add_action('plugins_loaded', [self::class, 'loadingPlugins'], 100);
    }

    /**
     * Handler unique des callbacks EasyTransac (wc-api=easytransac).
     *
     * Récupère le payload POST, détecte `OperationType` pour router vers l’ID
     * de passerelle historique (card/sepa/pbb), logge, puis délègue le traitement
     * à la couche métier via {@see DependanceGateway::checkCallbackResponse()}.
     *
     * @internal Utilisé via l'action `woocommerce_api_easytransac`.
     * @return void
     */
    public static function easytransacApiWc()
    {
        // Récupération du payload tel qu'envoyé par EasyTransac
        $payload = isset($_POST) ? array_map('stripslashes_deep', $_POST) : [];
        $op      = isset($payload['OperationType']) ? strtolower($payload['OperationType']) : '';

        // Mapping OperationType -> id passerelle historique
        switch ($op) {
            case 'sdd':
            case 'debit':
                $gw = 'easytransac-sdd';
                break;
            case 'paybybank':
                $gw = 'easytransac-paybybank';
                break;
            case 'payment':
            default:
                $gw = 'easytransac';
                break;
        }
        UtilsGateway::logger()->write('PAYLOAD OPERATION TYPE #' . $gw);

        // Délégation à la logique existante
        (new DependanceGateway($gw))->checkCallbackResponse();
    }

    /**
     * Global AJAX entrypoint for EasyTransac Drop-in session creation.
     *
     * The payment gateway instance is not guaranteed to be constructed during
     * admin-ajax requests, so the action must be registered from the plugin
     * bootstrap and then delegated to the card gateway.
     *
     * @return void
     */
    public static function easytransacDropinSession(): void
    {
        (new CardGateway())->ajax_dropin_session();
    }

    public static function cancelDropinOrderWhenCartEmptied(): void
    {
        if (!function_exists('WC') || !WC()->session) {
            return;
        }

        $order_id = (int) WC()->session->get('easytransac_dropin_order_id');
        if ($order_id <= 0) {
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            WC()->session->__unset('easytransac_dropin_order_id');
            WC()->session->__unset('easytransac_dropin_cart_hash');
            return;
        }

        if (
            $order->get_meta('_easytransac_dropin') === 'yes'
            && $order->has_status(['pending', 'failed'])
            && !$order->get_meta('ET_Tid', true)
        ) {
            $order->update_status(
                'cancelled',
                __('Easytransac Drop-in order cancelled because the cart was emptied before payment.', 'easytransac_woocommerce')
            );
            self::cancelDropinLinkedSubscriptions($order);
        }

        WC()->session->__unset('easytransac_dropin_order_id');
        WC()->session->__unset('easytransac_dropin_cart_hash');
    }

    private static function cancelDropinLinkedSubscriptions(\WC_Order $order): void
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
                __('Easytransac Drop-in subscription cancelled because the cart was emptied before initial payment.', 'easytransac_woocommerce')
            );
        }
    }

    /**
     * Restaure le panier si l'utilisateur revient avec ?cancel_order=true.
     *
     * - Vide le panier, réinjecte les lignes de la commande annulée,
     * - Met à jour le statut de la commande en `cancelled` si nécessaire,
     * - Redirige vers la page panier.
     *
     * @internal Utilisé via l'action `template_redirect`.
     * @return void
     */
    public static function cancelOrder()
    {
        if ( empty($_GET['cancel_order']) || 'true' !== $_GET['cancel_order'] ) return;

        $order_id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
        $nonce    = isset($_GET['_wpnonce']) ? wp_unslash($_GET['_wpnonce']) : '';
        if ( ! $order_id ) return;

        $order = wc_get_order( $order_id );
        if ( ! $order ) return;

        if ( WC()->cart && ! WC()->cart->is_empty() ) return;

        if ( WC()->cart ) {
            WC()->cart->empty_cart();
            foreach ( $order->get_items( 'line_item' ) as $item ) {
                $product_id    = $item->get_product_id();
                $variation_id  = $item->get_variation_id();
                $qty           = max( 1, (int) $item->get_quantity() );
                $variation     = method_exists( $item, 'get_variation_attributes' ) ? $item->get_variation_attributes() : [];

                if ( $product_id ) {
                    WC()->cart->add_to_cart( $product_id, $qty, $variation_id, $variation, [] );
                }
            }
        }

        if ( ! $order->has_status( [ 'cancelled', 'refunded' ] ) ) {
            // Note de statut traduisible
            $order->update_status( 'cancelled', __( 'Payment cancelled at gateway', 'easytransac_woocommerce' ) );
        }

        wp_safe_redirect( wc_get_cart_url() );
        exit;
    }

    /**
     * Sanitize du paramètre `OrderId` lorsque l’on est sur un endpoint wc-api EasyTransac.
     *
     * Évite toute injection ou valeur non numérique pour l’ID de commande passé
     * par le PSP.
     *
     * @internal Utilisé via l'action `init` avec priorité 0.
     * @return void
     */
    public static function sanitizeWcApiOrderid() {
        if ( isset($_GET['wc-api']) && stripos($_GET['wc-api'], 'easytransac') !== false ) {
            if ( isset($_POST['OrderId']) ) {
                $_POST['OrderId'] = absint((string) $_POST['OrderId']);
            }
        }
    }

    /**
     * Synchronise l'annulation d'un abonnement WP -> EasyTransac.
     *
     * - Idempotent via le méta `_et_cancel_sent`.
     * - Déduit la sous-méthode de paiement (card|sepa|pbb) depuis la subscription
     *   ou sa commande parente ou son gateway.
     * - Appelle {@see DependanceGateway::easytransacSubscriptionCancelled()}.
     * - Pose le flag `_et_cancel_sent` et ajoute une note.
     *
     * @param \WC_Subscription|\WC_Order|mixed $subscription Instance d'abonnement.
     * @return void
     */
    public static function subscriptionStatusCancel( $subscription )
    {
        error_log( print_r( 'subscriptionStatusCancel', true ) );

        // Sécurité supplémentaire si WooCommerce Subscriptions n'est pas présent
        if ( ! class_exists( '\WC_Subscription' ) ) {
            \EasyTransacWoo\Gateway\UtilsGateway::logger()->write(
                'subscriptionStatusCancel: WooCommerce Subscriptions absent, skip.'
            );
            return;
        }

        if ( ! $subscription instanceof \WC_Subscription ) {
            return;
        }

        // Idempotence : on ne pousse qu'une seule fois vers EasyTransac
        if ( $subscription->get_meta('_et_cancel_sent') ) {
            return;
        }

        /**
         * 1) Récupération de la commande parente
         */
        $parent_id = (int) $subscription->get_parent_id();
        error_log( print_r( 'parent_id : ' . $parent_id, true ) );
        if ( ! $parent_id ) {
            return; // impossible d'annuler sans commande parent
        }

        $parent_order = wc_get_order( $parent_id );
        if ( ! $parent_order instanceof \WC_Order ) {
            return;
        }

        /**
         * 2) Récupération du TID de la commande parent
         */
        $tid = \EasyTransacWoo\Gateway\UtilsGateway::resolveTid( $parent_order );
        error_log( print_r( 'tid : ' . $tid, true ) );
        if ( ! $tid ) {
            $subscription->add_order_note(
                __( 'Easytransac: cancellation failed — no parent TID found.', 'easytransac_woocommerce' )
            );
            return;
        }

        /**
         * 3) Résolution du sous-mode (card|sepa|pbb)
         */
        $submethod = \EasyTransacWoo\Plugin::resolve_submethod_from_subscription( $subscription );
        error_log( print_r( 'submethod : ' . $submethod, true ) );
        $map = [
            'card' => 'easytransac',
            'sepa' => 'easytransac-sdd',
            'pbb'  => 'easytransac-paybybank',
        ];
        $gid = $map[ $submethod ] ?? 'easytransac';

        $common_note = __(
            'Easytransac: parent TID cancelled at PSP; subscription, parent order and all renewal orders set to cancelled.',
            'easytransac_woocommerce'
        );
        error_log( print_r( 'try : ' . $submethod, true ) );

        try {
            /**
             * 4) Annulation PAR TID (transaction de la commande parent)
             */
            ( new \EasyTransacWoo\Gateway\Dependance\DependanceGateway( $gid ) )
                ->easytransacCancelByTid( $tid, $parent_order );

            /**
             * 5) Annuler tout l’arbre (subscription + parent + renewals) avec la même note
             */
            self::cancelSubscriptionTree( $subscription, $common_note );

            /**
             * 6) Flag idempotent
             */
            $subscription->update_meta_data('_et_cancel_sent', 1);
            $subscription->save_meta_data();

        } catch ( \Throwable $e ) {
            error_log( print_r( 'submethod : ' . $submethod, true ) );
            \EasyTransacWoo\Gateway\UtilsGateway::logger()->write(
                'easytransacCancelByTid (subscription) error: ' . $e->getMessage()
            );

            $subscription->add_order_note( sprintf(
                __( 'Easytransac: cancel TID API error — %s', 'easytransac_woocommerce' ),
                $e->getMessage()
            ) );
        }
    }




    /**
     * Propagation d'une annulation de commande vers EasyTransac.
     *
     * Cas gérés :
     * - Si la commande est un renewal lié à une subscription : on annule la subscription côté PSP,
     *   idempotent si déjà effectué.
     * - Sinon : fallback via le TID stocké sur la commande.
     *
     * @param int             $order_id   ID de la commande.
     * @param string          $old_status Ancien statut.
     * @param string          $new_status Nouveau statut.
     * @param \WC_Order|mixed $order      Instance de commande.
     * @return void
     */
    public static function orderStatusChanged( $order_id, $old_status, $new_status, $order ) {

    error_log( print_r( 'orderStatusChanged', true ) );

    // On ne traite que les annulations
    if ( 'cancelled' !== $new_status ) {
        return;
    }

    if ( ! $order instanceof \WC_Order ) {
        return;
    }

    // Par sécurité : si jamais on reçoit directement une subscription ici,
    // on laisse le hook "woocommerce_subscription_status_cancelled" faire son boulot.
    if ( class_exists( '\WC_Subscription' ) && $order instanceof \WC_Subscription ) {
        return;
    }

    $subscriptions = [];

    error_log( print_r( 'orderid : ' . $order_id, true ) );

    /**
     * Compatibilité :
     * WooCommerce Subscriptions n'est pas forcément installé.
     * Dans ce cas, on ne tente pas de récupérer des abonnements.
     */
    if ( function_exists( 'wcs_get_subscriptions_for_order' ) && class_exists( '\WC_Subscription' ) ) {
        $subscriptions = wcs_get_subscriptions_for_order( $order_id, array( 'order_type' => 'any' ) );

        if ( ! is_array( $subscriptions ) ) {
            $subscriptions = [];
        }
    } else {
        \EasyTransacWoo\Gateway\UtilsGateway::logger()->write(
            'orderStatusChanged: WooCommerce Subscriptions absent, skip subscription cancel sync for order #' . $order_id
        );
    }

    if ( ! empty( $subscriptions ) ) {
        foreach ( $subscriptions as $subscription_obj ) {
                if ( $subscription_obj instanceof \WC_Subscription ) {
                    error_log( print_r( 'subscription id for order id  : ' . $subscription_obj->get_id(), true ) );
                    self::subscriptionStatusCancel( $subscription_obj );
                }
            }
        } else {
            error_log( print_r( 'note subscription id for order id  : ' . $order_id, true ) );
        }
    }

    /**
    * Annule la subscription, la commande parent et toutes les commandes de renouvellement
    * en appliquant le même statut et la même note partout.
    *
    * @param \WC_Subscription $subscription
    * @param string           $note
    * @return void
    */
    private static function cancelSubscriptionTree( \WC_Subscription $subscription, string $note ): void
    {
        error_log( print_r( 'cancelSubscriptionTree', true ) );

        if ( ! class_exists( '\WC_Subscription' ) ) {
            \EasyTransacWoo\Gateway\UtilsGateway::logger()->write(
                'cancelSubscriptionTree: WooCommerce Subscriptions absent, skip.'
            );
            return;
        }

        // 1) Abonnement
        if ( ! $subscription->has_status( 'cancelled' ) ) {
            // on ne passe PLUS le $note ici pour éviter de dupliquer le texte
            $subscription->update_status( 'cancelled' );
        }
        self::add_unique_note( $subscription, $note );

        // 2) Commande parent
        $parent_id    = (int) $subscription->get_parent_id();
        error_log( print_r( 'parent_id' . $parent_id, true ) );
        $parent_order = $parent_id ? wc_get_order( $parent_id ) : null;

        if ( $parent_order instanceof \WC_Order ) {
            if ( $parent_order->get_status() !== 'cancelled' ) {
                $parent_order->update_status( 'cancelled' );
            }
            self::add_unique_note( $parent_order, $note );
        }

        // 3) Commandes de renouvellement
        if ( method_exists( $subscription, 'get_related_orders' ) ) {
            $renewal_order_ids = $subscription->get_related_orders( 'ids', 'renewal' );

            if ( ! empty( $renewal_order_ids ) && is_array( $renewal_order_ids ) ) {
                foreach ( $renewal_order_ids as $renewal_id ) {
                    $renewal_order = wc_get_order( $renewal_id );

                    if ( $renewal_order instanceof \WC_Order ) {
                        if ( $renewal_order->get_status() !== 'cancelled' ) {
                            $renewal_order->update_status( 'cancelled' );
                        }
                        self::add_unique_note( $renewal_order, $note );
                    }
                }
            }
        }
    }


    /**
     * Initialisations tardives côté plugins.
     *
     * Actuellement :
     * - Désactive les hooks de Subscriptions qui annulent automatiquement
     *   les abonnements lors d'un changement de statut de commande, afin
     *   d'éviter les doubles annulations avec la couche EasyTransac.
     *
     * @return void
     */
    public static function loadingPlugins()
    {
        if ( function_exists('wcs_cancel_subscriptions_for_order') ) {
            remove_action('woocommerce_order_status_cancelled', 'wcs_cancel_subscriptions_for_order', 10);
            remove_action('woocommerce_order_status_refunded',  'wcs_cancel_subscriptions_for_order', 10);
        }
    }

    /**
    * Ajoute une note unique sur une commande / subscription.
    *
    * On utilise un méta pour être sûr de ne l'ajouter qu'une fois,
    * même si cancelSubscriptionTree est appelé plusieurs fois.
    *
    * @param \WC_Order|\WC_Subscription $order_like
    * @param string                     $note
    * @param string                     $meta_key
    * @return void
    */
    private static function add_unique_note( $order_like, string $note, string $meta_key = '_et_cancel_note_added' ): void
    {
        if ( ! ( $order_like instanceof \WC_Order ) && ! ( $order_like instanceof \WC_Subscription ) ) {
            return;
        }

        if ( $order_like->get_meta( $meta_key ) ) {
            return; // note déjà posée
        }

        $order_like->add_order_note( $note );
        $order_like->update_meta_data( $meta_key, 1 );
        $order_like->save_meta_data();
    }

}
