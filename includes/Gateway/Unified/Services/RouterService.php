<?php
namespace EasyTransacWoo\Gateway\Unified\Services;

use EasyTransacWoo\Gateway\Dependance\DependanceGateway;

/**
 * Class RouterService
 *
 * Fournit des méthodes utilitaires pour router les opérations entre
 * les différents sous-modules de paiement EasyTransac (carte, SEPA, PayByBank).
 * Elle agit comme une couche d’abstraction entre WooCommerce et les dépendances EasyTransac.
 *
 * @package EasyTransacWoo\Gateway\Unified\Services
 */
class RouterService
{
    /**
     * Vérifie et traite la réponse de callback de l'API EasyTransac.
     *
     * Cette méthode identifie le bon endpoint (wc-api) et
     * délègue le traitement à la classe correspondante `DependanceGateway`.
     *
     * @return void
     */
    public function check_callback_response(): void
    {
        $ep  = isset($_GET['wc-api']) ? sanitize_key($_GET['wc-api']) : '';
        $map = [
            'easytransac'           => 'easytransac',
            'easytransac-sdd'       => 'easytransac-sdd',
            'easytransac-paybybank' => 'easytransac-paybybank',
        ];

        $gid = $map[$ep] ?? 'easytransac';
        ( new DependanceGateway($gid) )->checkCallbackResponse();
    }

    /**
     * Retourne une instance de `DependanceGateway` selon le sous-type de paiement.
     *
     * Par exemple :
     * - `card` → `easytransac`
     * - `sepa` → `easytransac-sdd`
     * - `pbb`  → `easytransac-paybybank`
     *
     * @param string $sub Le sous-type de paiement (card, sepa, pbb, etc.).
     *
     * @return DependanceGateway Instance correspondant au sous-module de paiement.
     */
    public function dep(string $sub): DependanceGateway
    {
        $map = [
            'card' => 'easytransac',
            'sepa' => 'easytransac-sdd',
            'pbb'  => 'easytransac-paybybank',
        ];

        $gid = $map[$sub] ?? 'easytransac';
        return new DependanceGateway($gid);
    }

    /**
     * Résout l’identifiant du module de paiement à partir d’une commande WooCommerce.
     *
     * @param \WC_Payment_Gateway $gateway  Instance du module principal de paiement.
     * @param int                 $order_id Identifiant de la commande WooCommerce.
     *
     * @return string Identifiant du module EasyTransac à utiliser (ex. `easytransac-sdd`).
     */
    public function resolveGatewayIdForOrder($gateway, int $order_id): string
    {
        $sub = get_post_meta($order_id, $gateway::META_SUBMETHOD, true);
        return $gateway->method_map[$sub] ?? 'easytransac';
    }

    /**
     * Retourne l'ID de la commande parente à partir d’un abonnement WooCommerce.
     *
     * Compatible avec les différentes versions du plugin WooCommerce Subscriptions.
     *
     * @param mixed $subscription Instance de `WC_Subscription` ou équivalent.
     *
     * @return int Identifiant de la commande parente, ou 0 si non trouvée.
     */
    public function resolveParentOrderIdFromSubscription($subscription): int
    {
        if ($subscription instanceof \WC_Subscription) {
            if (method_exists($subscription, 'get_parent_id')) {
                return (int) $subscription->get_parent_id();
            }

            if (method_exists($subscription, 'get_parent')) {
                $parent = $subscription->get_parent();
                return ($parent instanceof \WC_Order) ? (int) $parent->get_id() : 0;
            }
        }

        return 0;
    }

    /**
     * Traite une demande de remboursement pour une commande donnée.
     *
     * Cette méthode résout automatiquement le module EasyTransac
     * approprié avant d’appeler `processRefund()` sur la dépendance correspondante.
     *
     * @param \WC_Payment_Gateway $gateway  Instance du module principal.
     * @param int                 $order_id Identifiant de la commande WooCommerce.
     * @param float|null          $amount   Montant à rembourser (optionnel).
     * @param string              $reason   Motif du remboursement (optionnel).
     *
     * @return mixed Résultat du traitement du remboursement (selon la dépendance).
     */
    public function process_refund($gateway, int $order_id, $amount = null, string $reason = '')
    {
        $gid = $this->resolveGatewayIdForOrder($gateway, $order_id);
        return ( new DependanceGateway($gid) )->processRefund($order_id, $amount, $reason);
    }

    /**
     * Traite une réponse reçue depuis l’API EasyTransac.
     *
     * Résout le bon module (`DependanceGateway`) selon l’ID de la commande
     * incluse dans les données reçues, puis exécute `processResponse()`.
     *
     * @param \WC_Payment_Gateway $gateway       Instance du module principal.
     * @param object|array        $received_data Données reçues depuis EasyTransac.
     *
     * @return void
     */
    public function process_response($gateway, $received_data): void
    {
        $order_id = (is_object($received_data) && method_exists($received_data, 'getOrderId'))
            ? (int) $received_data->getOrderId()
            : 0;

        $gid = $order_id
            ? $this->resolveGatewayIdForOrder($gateway, $order_id)
            : 'easytransac';

        ( new DependanceGateway($gid) )->processResponse($received_data);
    }
}
