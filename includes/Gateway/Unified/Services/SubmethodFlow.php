<?php
namespace EasyTransacWoo\Gateway\Unified\Services;

use EasyTransacWoo\Gateway\Dependance\DependanceGateway;

/**
 * Class SubmethodFlow
 *
 * Orchestration du flux de paiement par "sous-méthode" (carte, SEPA, PayByBank).
 * Cette classe :
 * - traduit un identifiant technique en libellé humain,
 * - récupère la sous-méthode postée depuis le checkout,
 * - applique le gateway concret (ID + titre) sur commandes et abonnements,
 * - route le traitement du paiement / renouvellement selon la sous-méthode,
 * - propage la métadonnée de sous-méthode sur les commandes de renouvellement.
 *
 * @package EasyTransacWoo\Gateway\Unified\Services
 */
class SubmethodFlow
{
    /**
     * Retourne un libellé humain pour une sous-méthode donnée.
     *
     * @param string $sub Identifiant de sous-méthode (ex. 'card', 'sepa', 'pbb').
     *
     * @return string Libellé localisé (ex. "Credit card").
     */
    public function humanSub(string $sub): string {
        switch ($sub) {
            case 'card': return __('Credit card', 'easytransac_woocommerce');
            case 'sepa': return __('SEPA Direct Debit', 'easytransac_woocommerce');
            case 'pbb':  return __('Instant transfer', 'easytransac_woocommerce');
            default:     return ucfirst($sub);
        }
    }

    /**
     * Récupère la sous-méthode postée depuis le formulaire de paiement.
     *
     * Recherche successivement dans plusieurs payloads possibles puis
     * valide que la valeur fait partie des choix activés. Si une seule
     * sous-méthode est activée, elle est retournée par défaut.
     *
     * @param \WC_Payment_Gateway $gateway Instance du module principal.
     *
     * @return string|\WP_Error Sous-méthode choisie, ou erreur s’il faut choisir.
     */
    public function getPostedSubmethod($gateway) {
        $enabled    = array_keys( $gateway->getEnabledChoices() );
        $candidates = [
            $_POST['easytransac_unified_method'] ?? null,
            $_POST['payment_method_data']['easytransac_unified_method'] ?? null,
            $_POST['payment_data']['easytransac_unified_method'] ?? null,
        ];
        foreach ($candidates as $raw) {
            if ($raw) {
                $val = wc_clean( wp_unslash($raw) );
                if (in_array($val, $enabled, true)) return $val;
            }
        }
        if (count($enabled) === 1) return $enabled[0];

        return new \WP_Error(
            'easytransac_missing_submethod',
            __( 'Please choose a payment method.', 'easytransac_woocommerce' )
        );
    }

    /**
     * Traite le paiement en fonction de la sous-méthode choisie.
     *
     * - Valide la sous-méthode postée (ajoute un avis si erreur).
     * - Applique le gateway concret à la commande (ID + titre).
     * - Persiste la sous-méthode en meta de la commande.
     * - Délègue le traitement à la dépendance adaptée.
     *
     * @param \WC_Payment_Gateway $gateway  Instance du module principal.
     * @param int                 $order_id ID de la commande WooCommerce.
     *
     * @return mixed Peut retourner la structure attendue par WC (ex. array ['result' => 'success', ...])
     *               selon l’implémentation de processPaymentByOperationType, ou null en cas d’erreur.
     */
    public function process_payment($gateway, int $order_id)
    {
        $sub = $this->getPostedSubmethod($gateway);
        if ( is_wp_error($sub) ) {
            wc_add_notice( $sub->get_error_message(), 'error' );
            return;
        }
        if ( $order = wc_get_order( $order_id ) ) {
            $gateway->applyConcreteGatewayToOrder( $order, $sub );
        }
        update_post_meta( $order_id, $gateway::META_SUBMETHOD, $sub );

        switch ($sub) {
            case 'card': return $gateway->dep('card')->processPaymentByOperationType( $order_id, 'payment' );
            case 'sepa': return $gateway->dep('sepa')->processPaymentByOperationType( $order_id, 'debit' );
            case 'pbb' : return $gateway->dep('pbb' )->processPaymentByOperationType( $order_id, 'paybybank' );
        }
        wc_add_notice( __( 'Invalid payment method.', 'easytransac_woocommerce' ), 'error' );
        return;
    }

    /**
     * Applique le gateway concret (ID + titre) sur une commande donnée.
     *
     * @param \WC_Payment_Gateway $gateway Instance du module principal.
     * @param \WC_Order           $order   Commande WooCommerce.
     * @param string              $sub     Sous-méthode (card|sepa|pbb).
     *
     * @return void
     */
    public function applyConcreteGatewayToOrder($gateway, \WC_Order $order, string $sub): void
    {
        $gid = $gateway->method_map[$sub] ?? $gateway::ID;
        $titles = [
            'card' => $gateway->get_option('title_card', $gateway->label_card),
            'sepa' => $gateway->get_option('title_sepa', $gateway->label_sepa),
            'pbb'  => $gateway->get_option('title_pbb',  $gateway->label_pbb),
        ];
        $order->set_payment_method( $gid );
        $order->set_payment_method_title( $titles[$sub] ?? $gateway->title );
        $order->save();
    }

    /**
     * Lors de la création d’un abonnement, applique le gateway concret et la sous-méthode.
     *
     * @param \WC_Payment_Gateway $gateway      Instance du module principal.
     * @param mixed               $subscription Instance (attendue) de \WC_Subscription.
     * @param mixed               $order        Commande d’origine (attendue \WC_Order).
     *
     * @return void
     */
    public function on_subscription_created($gateway, $subscription, $order): void
    {
        if ( ! $order instanceof \WC_Order ) return;
        $sub = $order->get_meta( $gateway::META_SUBMETHOD );
        if ( ! $sub ) return;

        $gid = $gateway->method_map[$sub] ?? $gateway::ID;
        $titles = [
            'card' => $gateway->get_option('title_card', $gateway->label_card),
            'sepa' => $gateway->get_option('title_sepa', $gateway->label_sepa),
            'pbb'  => $gateway->get_option('title_pbb',  $gateway->label_pbb),
        ];

        $subscription->set_payment_method( $gid );
        $subscription->set_payment_method_title( $titles[$sub] ?? $gateway->title );
        $subscription->update_meta_data( $gateway::META_SUBMETHOD, $sub );
        $subscription->save();
    }

    /**
     * Filtre l’ID du gateway pour un abonnement (utilisé lors des renouvellements).
     *
     * @param \WC_Payment_Gateway $gateway      Instance du module principal.
     * @param string              $gateway_id   ID du gateway courant (peut être le parent unifié).
     * @param mixed               $subscription Abonnement (attendu \WC_Subscription).
     *
     * @return string ID du gateway concret à utiliser.
     */
    public function filter_payment_method_for_subscription($gateway, $gateway_id, $subscription)
    {
        if ( $gateway_id !== $gateway::ID ) return $gateway_id;

        $sub = is_object($subscription) && method_exists($subscription, 'get_meta')
            ? $subscription->get_meta( $gateway::META_SUBMETHOD )
            : null;

        if ( ! $sub && is_object($subscription) && method_exists($subscription, 'get_parent_id') ) {
            $parent_id = (int) $subscription->get_parent_id();
            if ( $parent_id ) {
                $sub = get_post_meta( $parent_id, $gateway::META_SUBMETHOD, true );
            }
        }
        return $gateway->method_map[$sub] ?? $gateway_id;
    }

    /**
     * Alimente la commande de renouvellement depuis l’abonnement (gateway, titre, meta).
     *
     * Pose l’ID du gateway concret, le titre, la meta de sous-méthode, et logge l’opération.
     *
     * @param \WC_Payment_Gateway $gateway        Instance du module principal.
     * @param mixed               $renewal_order  Commande de renouvellement (attendue \WC_Order).
     * @param mixed               $subscription   Abonnement source (attendu \WC_Subscription).
     * @param array               $args           Contexte additionnel.
     *
     * @return void
     */
    public function on_renewal_order_created($gateway, $renewal_order = null, $subscription = null, $args = []): void
    {
        if ( ! $renewal_order instanceof \WC_Order ) {
            \EasyTransacWoo\Gateway\UtilsGateway::logger()->write('⛔ Skip on_renewal_order_created: $renewal_order is null or invalid');
            return;
        }
        if ( ! $subscription instanceof \WC_Subscription ) {
            \EasyTransacWoo\Gateway\UtilsGateway::logger()->write('⚠️ on_renewal_order_created: $subscription is null or not a WC_Subscription');
            return;
        }

        $sub = method_exists($subscription, 'get_meta')
            ? $subscription->get_meta( $gateway::META_SUBMETHOD )
            : null;

        if ( ! $sub && method_exists($subscription, 'get_parent_id') ) {
            $parent_id = (int) $subscription->get_parent_id();
            if ( $parent_id > 0 ) {
                $sub = get_post_meta( $parent_id, $gateway::META_SUBMETHOD, true );
            }
        }
        if ( ! $sub && method_exists($subscription, 'get_payment_method') ) {
            $mapRev = [
                'easytransac'           => 'card',
                'easytransac-sdd'       => 'sepa',
                'easytransac-paybybank' => 'pbb',
            ];
            $sub = $mapRev[ $subscription->get_payment_method() ] ?? 'card';
        }

        $map = [
            'card' => 'easytransac',
            'sepa' => 'easytransac-sdd',
            'pbb'  => 'easytransac-paybybank',
        ];
        $gid = $map[$sub] ?? 'easytransac';
        $renewal_order->set_payment_method( $gid );

        $title = method_exists($subscription, 'get_payment_method_title')
            ? $subscription->get_payment_method_title()
            : '';

        if ( ! $title ) {
            $titles = [
                'card' => $gateway->get_option('title_card', $gateway->label_card),
                'sepa' => $gateway->get_option('title_sepa', $gateway->label_sepa),
                'pbb'  => $gateway->get_option('title_pbb',  $gateway->label_pbb),
            ];
            $title = $titles[$sub] ?? $gateway->title;
        }

        $renewal_order->set_payment_method_title( $title );
        $renewal_order->update_meta_data( $gateway::META_SUBMETHOD, $sub );
        $renewal_order->save();

        \EasyTransacWoo\Gateway\UtilsGateway::logger()->write(
            sprintf(
                '✅ Renewal order #%d created from subscription #%d (submethod=%s, gateway=%s)',
                $renewal_order->get_id(),
                $subscription->get_id(),
                $sub,
                $gid
            )
        );
    }

    /**
     * Propage la méta de sous-méthode dans les données de création de commande de renouvellement.
     *
     * Si la méta n’est pas déjà définie dans $data['order_meta'], on tente de la récupérer
     * depuis l’abonnement (ou sa commande parente).
     *
     * @param \WC_Payment_Gateway    $gateway      Instance du module principal.
     * @param array                  $data         Données de la commande de renouvellement.
     * @param \WC_Subscription|mixed $subscription Abonnement source.
     * @param array                  $args         Contexte additionnel.
     *
     * @return array Données éventuellement enrichies avec la méta de sous-méthode.
     */
    public function filter_renewal_order_data($gateway, $data, $subscription, $args)
    {
        if ( ! is_array($data) ) $data = [];
        if ( empty($data['order_meta']) || ! is_array($data['order_meta']) ) $data['order_meta'] = [];

        if ( ! array_key_exists($gateway::META_SUBMETHOD, $data['order_meta']) ) {
            $submethod = null;
            if ( $subscription instanceof \WC_Subscription && method_exists($subscription, 'get_meta') ) {
                $submethod = $subscription->get_meta( $gateway::META_SUBMETHOD );
            }
            if ( ! $submethod && $subscription instanceof \WC_Subscription && method_exists($subscription, 'get_parent_id') ) {
                $parent_id = (int) $subscription->get_parent_id();
                if ( $parent_id > 0 ) {
                    $submethod = get_post_meta( $parent_id, $gateway::META_SUBMETHOD, true );
                }
            }
            if ( $submethod ) {
                $data['order_meta'][ $gateway::META_SUBMETHOD ] = $submethod;
            }
        }

        return $data;
    }
}
