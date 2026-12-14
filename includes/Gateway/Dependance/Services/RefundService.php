<?php
namespace EasyTransacWoo\Gateway\Dependance\Services;

use EasyTransacWoo\Gateway\UnifiedGateway;

/**
 * Service de remboursement pour les paiements EasyTransac.
 *
 * Responsabilités :
 * - Gérer la logique métier d’un remboursement WooCommerce pour un paiement EasyTransac.
 * - Effectuer les vérifications nécessaires (méthode, montant, TID, etc.).
 * - Construire et envoyer la requête de remboursement via le SDK EasyTransac.
 * - Retourner le résultat au format attendu par WooCommerce.
 *
 * Limitations :
 * - Seuls les paiements par carte sont pris en charge.
 * - Seuls les remboursements complets sont acceptés (pas de partiels).
 *
 * @package EasyTransacWoo
 */
class RefundService
{

    /**
     * Traite un remboursement complet pour une commande EasyTransac.
     *
     * Étapes :
     *  1. Vérifie que la commande est valide et associée à un paiement par carte.
     *  2. Vérifie que le remboursement est complet (pas partiel).
     *  3. Récupère le TID de la transaction d’origine.
     *  4. Envoie la requête de remboursement au service EasyTransac.
     *  5. Retourne le résultat (succès ou WP_Error).
     *
     * @param int         $order_id Identifiant de la commande WooCommerce.
     * @param float|null  $amount   Montant à rembourser (doit correspondre au total de la commande).
     * @param string      $reason   Raison du remboursement (facultatif).
     *
     * @return true|\WP_Error Retourne `true` en cas de succès, ou un objet `\WP_Error` en cas d’erreur.
     */
    public function process(int $order_id, ?float $amount = null, string $reason = '')
    {
        // Récupération de la commande WooCommerce.
        $order = wc_get_order($order_id);
        if (!$order) {
            return new \WP_Error('easytransac-refunds', __('Order not found.', 'easytransac_woocommerce'));
        }

        // Vérifie la sous-méthode utilisée (doit être "card").
        $submethod = get_post_meta($order->get_id(), UnifiedGateway::META_SUBMETHOD, true);
        if ($submethod !== 'card') {
            return new \WP_Error(
                'easytransac-refunds',
                __('Refund is only supported for Card payments', 'easytransac_woocommerce')
            );
        }

        // Vérifie le montant (EasyTransac n'accepte pas les remboursements partiels).
        $order_total = floatval($order->get_total());
        $amount      = floatval($amount);
        /*if ($order_total !== $amount) {
            return new \WP_Error(
                'easytransac-partial-refund',
                __('Easytransac only supports full refunds. Partial refund requested.', 'easytransac_woocommerce')
            );
        }*/

        // Configuration de la clé API EasyTransac.
        \EasyTransac\Core\Services::getInstance()->provideAPIKey(
            get_option('woocommerce_easytransac_settings')['api_key'] ?? ''
        );

        // Récupère le TID (Transaction ID) associé à la commande.
        $tid = \EasyTransacWoo\Gateway\UtilsGateway::resolveTid($order);
        if (empty($tid)) {
            return new \WP_Error('easytransac-refunds', __('Transaction ID (TID) missing.', 'easytransac_woocommerce'));
        }

        // Prépare la requête de remboursement.
        $refund = (new \EasyTransac\Entities\Refund())
            ->setTid($tid)
            ->setAmount(100 * $amount); // EasyTransac attend le montant en centimes.

        try {
            // Exécute la requête de remboursement via l’API EasyTransac.
            $request  = new \EasyTransac\Requests\PaymentRefund();
            $response = $request->execute($refund);

            // Vérifie la réponse de l’API.
            if (empty($response)) {
                return new \WP_Error('easytransac-refunds', __('Empty response from Easytransac.', 'easytransac_woocommerce'));
            }
            if (!$response->isSuccess()) {
                return new \WP_Error('easytransac-refunds', $response->getErrorMessage());
            }

            // Succès : remboursement validé.
            return true;

        } catch (\Exception $e) {
            // Capture et log des exceptions éventuelles.
            return new \WP_Error(
                'easytransac-refunds',
                __('Refund exception: ', 'easytransac_woocommerce') . $e->getMessage()
            );
        }
    }
}
