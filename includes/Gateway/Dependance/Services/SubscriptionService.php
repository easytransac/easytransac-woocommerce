<?php
namespace EasyTransacWoo\Gateway\Dependance\Services;

use EasyTransacWoo\Gateway\UtilsGateway;
use EasyTransacWoo\Gateway\UnifiedGateway;

/**
 * Service de gestion des abonnements/renouvellements (WooCommerce Subscriptions) pour EasyTransac.
 *
 * @package EasyTransacWoo
 */
class SubscriptionService
{
    /** =======================================================================
     *  Utilitaires communs
     *  ======================================================================= */

    /**
     * Récupère une valeur dans une réponse (objet/array) :
     * - getter get{$key}, propriété publique, index de tableau
     * - alias connus (MultiplePaymentsStatus → RebillStatus)
     */
    private function resp_get($response, string $key, $default = '')
    {
        if (is_object($response)) {
            $m = 'get' . $key;
            if (method_exists($response, $m)) {
                try { $v = $response->$m(); } catch (\Throwable $e) { $v = null; }
                return $v !== null ? $v : $default;
            }
            if (isset($response->$key)) {
                return $response->$key;
            }
        } elseif (is_array($response) && array_key_exists($key, $response)) {
            return $response[$key];
        }

        // Aliases
        $aliases = ['MultiplePaymentsStatus' => ['RebillStatus']];
        if (isset($aliases[$key])) {
            foreach ($aliases[$key] as $alt) {
                $v = $this->resp_get($response, $alt, null);
                if ($v !== null) return $v;
            }
        }
        return $default;
    }

    /**
     * Met à jour de façon sûre le statut d’un abonnement.
     */
    private function safe_update_subscription_status(\WC_Subscription $subscription, string $target, string $note = ''): bool
    {
        try {
            if (method_exists($subscription, 'can_be_updated_to')) {
                try {
                    if (!$subscription->can_be_updated_to($target)) {
                        $subscription->add_order_note(sprintf(
                            /* translators: 1: target status, 2: current status */
                            __('Transition to "%1$s" not allowed from "%2$s".', 'easytransac_woocommerce'),
                            $target,
                            $subscription->get_status()
                        ));
                        return false;
                    }
                } catch (\Throwable $e) {
                    return false;
                }
            }

            $subscription->update_status($target, $note);
            return true;
        } catch (\Throwable $e) {
            $subscription->add_order_note(sprintf(
                /* translators: 1: target status, 2: error message */
                __('Error when changing status to "%1$s": %2$s', 'easytransac_woocommerce'),
                $target,
                $e->getMessage()
            ));
            return false;
        }
    }

    /** =======================================================================
     *  Mapping sous-méthode / titres gateway
     *  ======================================================================= */

    /**
     * Applique la gateway concrète (id + titre) sur une commande de renouvellement
     * en se basant sur la sous-méthode enregistrée côté abonnement/parent.
     */
    private function applyConcreteGatewayFromSubscription(\WC_Subscription $subscription, \WC_Order $renewal): void
    {
        // Sous-méthode depuis l’abonnement (puis fallback parent → gateway id)
        $sub = method_exists($subscription, 'get_meta')
            ? $subscription->get_meta(UnifiedGateway::META_SUBMETHOD)
            : null;

        if (!$sub && method_exists($subscription, 'get_parent_id')) {
            $parent_id = (int) $subscription->get_parent_id();
            if ($parent_id) {
                $sub = get_post_meta($parent_id, UnifiedGateway::META_SUBMETHOD, true);
            }
        }

        if (!$sub && method_exists($subscription, 'get_payment_method')) {
            $mapRev = [
                'easytransac'           => 'card',
                'easytransac-sdd'       => 'sepa',
                'easytransac-paybybank' => 'pbb',
            ];
            $sub = $mapRev[$subscription->get_payment_method()] ?? 'card';
        }

        // Map sous-méthode → id de gateway
        $map = [
            'card' => 'easytransac',
            'sepa' => 'easytransac-sdd',
            'pbb'  => 'easytransac-paybybank',
        ];
        $gid = $map[$sub] ?? 'easytransac';

        // Applique l'id de gateway
        $renewal->set_payment_method($gid);

        // Titre affiché (fallback options gateways → libellé par défaut)
        $titles = [
            'card' => get_option('woocommerce_easytransac_settings')['title_card'] ?? __('Credit card', 'easytransac_woocommerce'),
            'sepa' => get_option('woocommerce_easytransac-sdd_settings')['title'] ?? __('SEPA Direct Debit', 'easytransac_woocommerce'),
            'pbb'  => get_option('woocommerce_easytransac-paybybank_settings')['title'] ?? __('Pay by Bank', 'easytransac_woocommerce'),
        ];

        $title = (method_exists($subscription, 'get_payment_method_title') ? $subscription->get_payment_method_title() : '')
            ?: ($titles[$sub] ?? __('Easytransac', 'easytransac_woocommerce'));

        $renewal->set_payment_method_title($title);
        $renewal->update_meta_data(UnifiedGateway::META_SUBMETHOD, $sub);
    }

    /**
     * Met à jour le statut d’une commande WooCommerce selon un message PSP standardisé.
     */
    private function applyStatusFromResponse(\WC_Order $order, $response, string $tidCurrent = '', string $tidOriginal = ''): void
    {
        $status  = strtolower((string) $this->resp_get($response, 'Status', ''));
        $message = (string) $this->resp_get($response, 'Message', '');

        switch ($status) {
            case 'captured':
                $transaction_id = $tidCurrent ?: $tidOriginal;

                $order->payment_complete($transaction_id);

                if (isset($GLOBALS['woocommerce']->cart)) {
                    $GLOBALS['woocommerce']->cart->empty_cart();
                }

                // Order note
                $order->add_order_note(
                    sprintf(
                        __('Payment captured by Easytransac. TID: %s', 'easytransac_woocommerce'),
                        $transaction_id ?: '-'
                    )
                );

                UtilsGateway::logger()->write("✅ Order #{$order->get_id()} : payment captured");
                break;

            case 'failed':
                $msg = $message !== '' ? $message : __('Payment failed', 'easytransac_woocommerce');

                $order->update_status('failed', $msg);

                // Order note
                $order->add_order_note(
                    sprintf(
                        __('Payment failed via Easytransac: %s', 'easytransac_woocommerce'),
                        $msg
                    )
                );

                UtilsGateway::logger()->write("❌ Order #{$order->get_id()} : failed - $msg");
                break;

            case 'pending':
                $pending_msg = __('Payment pending', 'easytransac_woocommerce');

                $order->update_status('pending', $pending_msg);

                // Order note
                $order->add_order_note(
                    __('Payment pending confirmation from Easytransac.', 'easytransac_woocommerce')
                );

                UtilsGateway::logger()->write("⏳ Order #{$order->get_id()} : pending");
                break;

            case 'refunded':
                $refund_msg = __('Payment refunded', 'easytransac_woocommerce');

                $order->update_status('refunded', $refund_msg);

                // Order note
                $order->add_order_note(
                    __('Payment refunded via Easytransac.', 'easytransac_woocommerce')
                );

                UtilsGateway::logger()->write("↩️ Order #{$order->get_id()} : refunded");
                break;

            default:
                // Order note for unknown status
                $order->add_order_note(
                    sprintf(
                        __('Unknown Easytransac status received: %s', 'easytransac_woocommerce'),
                        $status !== '' ? $status : 'N/A'
                    )
                );

                UtilsGateway::logger()->write("⚠️ Order #{$order->get_id()} : unknown status ({$status})");
                break;
        }
    }


    /** =======================================================================
     *  Cœur renewal
     *  ======================================================================= */

    /**
     * API publique : traite un callback de renouvellement.
     * - Abonnement requis et valide
     * - Plus tolérant: sub ∈ {active, on-hold, pending}
     * - Délègue à traitementRenewal() (idempotent)
     *
     * @return bool|int false si aucun renewal créé/traité, ou l’ID (int) du renewal
     */
    public function processRenewalOrder($response, \WC_Subscription $subscription, \WC_Order $order)
    {
        if (!$subscription instanceof \WC_Subscription) {
            UtilsGateway::logger()->write('❌ processRenewalOrder: $subscription invalide');
            return false;
        }
        if (!$order instanceof \WC_Order) {
            UtilsGateway::logger()->write('❌ processRenewalOrder: $order invalide');
            return false;
        }

        // Tolérant : on traite si l’abonnement est éligible (idempotence fera le reste)
        $sub_status = $subscription->get_status();
        if (in_array($sub_status, ['active', 'on-hold', 'pending'], true)) {
            UtilsGateway::logger()->write('IS SUBSCRIPTION VALIDATED');
            return $this->traitementRenewal($response, (int) $order->get_id(), (int) $subscription->get_id());
        }

        UtilsGateway::logger()->write(sprintf(
            '⏭️ processRenewalOrder: skip (sub#%d status=%s / order#%d status=%s)',
            $subscription->get_id(),
            $subscription->get_status(),
            $order->get_id(),
            $order->get_status()
        ));
        return false;
    }

    /**
     * Flux principal de traitement de renouvellement (idempotent).
     *
     * @return bool|int false si rien à faire, ou l’ID du renewal créé.
     */
   public function traitementRenewal($response, $orderId, $subscriptionId)
    {
        $order        = wc_get_order($orderId);
        $subscription = wcs_get_subscription($subscriptionId);

        // Extraction réponse
        $mTid       = \EasyTransacWoo\Gateway\UtilsGateway::resolveTid($order);
        $tidResp    = (string) $this->resp_get($response, 'Tid', '');
        $originTid  = (string) $this->resp_get($response, 'OriginalPaymentTid', '');
        $status     = strtolower((string) $this->resp_get($response, 'Status', ''));
        $mp         = strtolower((string) $this->resp_get($response, 'MultiplePayments', 'no'));
        $mpStatus   = strtolower((string) $this->resp_get($response, 'MultiplePaymentsStatus', ''));
        $rebillStat = strtolower((string) $this->resp_get($response, 'RebillStatus', ''));
        $rebillRec  = (string) $this->resp_get($response, 'RebillRecurrence', '');
        $rebillCnt  = (int) $this->resp_get($response, 'RebillCount', 0);
        $mpCount    = (int) $this->resp_get($response, 'MultiplePaymentsCount', 0);

        UtilsGateway::logger()->write(sprintf(
            '🔔 notif: status=%s mp=%s mpStatus=%s rebill=%s rec=%s rebillCnt=%d mpCnt=%d tid=%s origin=%s',
            $status,
            $mp,
            $mpStatus,
            $rebillStat,
            $rebillRec,
            $rebillCnt,
            $mpCount,
            $tidResp,
            $originTid
        ));

        /**
        * 1) Annulation plan récurrent (Rebill/MultiplePayments)
        */
        if ($rebillStat === 'cancelled' || $mpStatus === 'cancelled') {
            $note = sprintf(
                __('Recurring plan cancelled by PSP (%1$s%2$s). Recurrence=%3$s, RebillCount=%4$d, MPCount=%5$d, OriginalTid=%6$s', 'easytransac_woocommerce'),
                $rebillStat ? "RebillStatus={$rebillStat}" : '',
                $mpStatus ? " MultiplePaymentsStatus={$mpStatus}" : '',
                $rebillRec ?: __('n/a', 'easytransac_woocommerce'),
                $rebillCnt,
                $mpCount,
                $originTid ?: __('n/a', 'easytransac_woocommerce')
            );

            if ($subscription instanceof \WC_Subscription) {
                $target = apply_filters('easytransac/subscription_cancel_target_status', 'on-hold', $subscription, $response);
                $ok = $this->safe_update_subscription_status($subscription, $target, $note);
                if (!$ok) {
                    $this->safe_update_subscription_status(
                        $subscription,
                        'cancelled',
                        $note . ' ' . __('(fallback)', 'easytransac_woocommerce')
                    );
                }
            }
            UtilsGateway::logger()->write('🚫 Abonnement mis à jour suite à annulation PSP. ' . $note);
            return false;
        }

        /**
        * 2) Fin de plan MultiplePayments (toutes les échéances payées)
        */
        if ($mp === 'yes' && $mpStatus === 'done') {
            $note = __('MultiplePayments plan completed (status=done).', 'easytransac_woocommerce');

            if ($subscription instanceof \WC_Subscription) {
                // Expire l’abonnement et force une date de fin si absente
                try {
                    if (!$subscription->get_date('end')) {
                        $subscription->set_date('end', gmdate('Y-m-d H:i:s'));
                        $subscription->save();
                    }
                } catch (\Throwable $e) {
                    UtilsGateway::logger()->write('⚠️ set end date error: ' . $e->getMessage());
                }

                $this->safe_update_subscription_status($subscription, 'expired', $note);

                // S’assurer que la dernière commande de renouvellement est en "processing"
                try {
                    if (method_exists($subscription, 'get_last_order')) {
                        $last_renewal = $subscription->get_last_order('renewal');
                        if ($last_renewal instanceof \WC_Order && !$last_renewal->has_status('processing')) {
                            $last_renewal->update_status(
                                'processing',
                                __('Plan completed (MP done): set to processing', 'easytransac_woocommerce')
                            );
                        }
                    }
                } catch (\Throwable $e) {
                    UtilsGateway::logger()->write('⚠️ last renewal processing set error: ' . $e->getMessage());
                }
            }

            if ($order instanceof \WC_Order) {
                $order->add_order_note($note);
                $order->update_meta_data('ET_MultiplePayments', 'yes');
                $order->update_meta_data('ET_MultiplePaymentsStatus', 'done');
                $order->save();
            }

            UtilsGateway::logger()->write('🟪 MultiplePayments done: subscription expired; latest renewal forced to processing.');
            return false;
        }

        UtilsGateway::logger()->write('mtid: ' . $mTid);
        UtilsGateway::logger()->write('originTid: ' . $originTid);

        /**
        * 3) Paiement réellement récurrent (2e, 3e, ...) → renouvellement
        * On exclut volontairement le premier paiement :
        *  - sur le 1er paiement : Tid == OriginalPaymentTid, Count = 1
        *  - sur les suivants : Tid != OriginalPaymentTid et Count > 1
        */
        $is_recurrent_payment =
            $status === 'captured'
            && !empty($originTid)
            && !empty($tidResp)
            && $tidResp !== $originTid             // NE PAS traiter le 1er paiement
            && $mTid === $originTid               // correspond bien à la commande d'origine
            && (
                ($mp === 'yes' && $mpCount > 1)   // MultiplePayments à partir de la 2e échéance
                || (!empty($rebillStat) && $rebillCnt > 1) // Rebill à partir du 2e rebill
            );

        if ($is_recurrent_payment) {

            $subscriptions = function_exists('wcs_get_subscriptions_for_order')
                ? wcs_get_subscriptions_for_order($orderId, ['order_type' => 'any'])
                : [];

            if (empty($subscriptions)) {
                UtilsGateway::logger()->write("⚠️ Aucun abonnement trouvé pour la commande #{$orderId}");
                return false;
            }

            // Abonnement principal
            $subForRenewal = $subscription instanceof \WC_Subscription ? $subscription : reset($subscriptions);

            // 3.a Idempotence via TID (parent + renewals)
            $tidExistsAny = false;
            foreach ($subscriptions as $sub) {
                if (!($sub instanceof \WC_Subscription)) {
                    continue;
                }

                $related_orders = $sub->get_related_orders('ids', ['renewal']);
                $related_orders[] = (int) $sub->get_parent_id();
                $related_orders   = array_filter(array_unique(array_map('intval', $related_orders)));

                UtilsGateway::logger()->write('🔗 related_orders: ' . implode(',', $related_orders));

                foreach ($related_orders as $rid) {
                    $existing_tid = (string) get_post_meta($rid, 'ET_Tid', true);
                    if ($existing_tid === $tidResp) {
                        $tidExistsAny = true;
                        UtilsGateway::logger()->write("✅ TID déjà présent sur order #{$rid}, pas de nouveau traitement.");
                        break 2;
                    }
                }
            }

            if ($tidExistsAny) {
                return false;
            }

            // 3.b Chercher une commande de renouvellement "pending" EXISTANTE à mettre à jour
            $existingRenewal = null;
            if ($subForRenewal instanceof \WC_Subscription) {
                $renewal_ids = $subForRenewal->get_related_orders('ids', ['renewal']);
                $renewal_ids = array_filter(array_unique(array_map('intval', (array) $renewal_ids)));

                foreach ($renewal_ids as $rid) {
                    $renewal_order = wc_get_order($rid);
                    if (!$renewal_order instanceof \WC_Order) {
                        continue;
                    }

                    // On cible une commande de renouvellement non encore liée à un TID
                    // et en attente de paiement
                    if (
                        $renewal_order->has_status('pending')
                        && ! (string) get_post_meta($rid, 'ET_Tid', true)
                    ) {
                        $existingRenewal = $renewal_order;
                        break;
                    }
                }
            }

            if ($existingRenewal instanceof \WC_Order) {
                UtilsGateway::logger()->write(
                    '♻️ Renewal existant trouvé (#' . $existingRenewal->get_id() . ') — mise à jour au lieu de créer.'
                );

                // Métadonnées ET_* sur la commande de renouvellement existante
                $existingRenewal->update_meta_data('ET_Tid', $tidResp);
                $existingRenewal->update_meta_data('ET_OriginalTid', $originTid);

                if ($mp === 'yes') {
                    $existingRenewal->update_meta_data('ET_MultiplePayments', 'yes');
                    $existingRenewal->update_meta_data('ET_MultiplePaymentsStatus', $mpStatus ?: 'n/a');
                }

                $existingRenewal->save();

                // Appliquer le statut en fonction de la réponse PSP
                $this->applyStatusFromResponse($existingRenewal, $response, $tidResp, $originTid);
                // ➕ NOTE sur la commande de renouvellement (SEPA, Rebill, CB, tout confondu)
                $note = sprintf(
                    __('Easytransac renewal: status=%1$s, mode=%2$s, RebillCount=%3$d, MPCount=%4$d, Tid=%5$s, OriginalTid=%6$s.', 'easytransac_woocommerce'),
                    $status,
                    ($mp === 'yes' ? 'MultiplePayments' : (!empty($rebillStat) ? 'Rebill' : 'standard')),
                    $rebillCnt,
                    $mpCount,
                    $tidResp ?: __('n/a', 'easytransac_woocommerce'),
                    $originTid ?: __('n/a', 'easytransac_woocommerce')
                );
                $existingRenewal->add_order_note($note);
                $existingRenewal->save();

                UtilsGateway::logger()->write('✅ Renewal existant #' . $existingRenewal->get_id() . ' mis à jour.');
                return (int) $existingRenewal->get_id();
            }

            // 3.c Pas de renewal existant "pending" → on crée un nouveau renewal
            UtilsGateway::logger()->write("🆕 Paiement récurrent détecté (TID={$tidResp}) — création d’un nouveau renewal...");

            $renewal = wcs_create_renewal_order($subForRenewal);
            if (is_wp_error($renewal) || !$renewal instanceof \WC_Order) {
                UtilsGateway::logger()->write(
                    '❌ Erreur wcs_create_renewal_order: ' .
                    (is_wp_error($renewal) ? $renewal->get_error_message() : 'null')
                );
                return false;
            }

            // Applique la gateway concrète + titre cohérent
            $this->applyConcreteGatewayFromSubscription($subForRenewal, $renewal);

            // Métadonnées ET_*
            $renewal->update_meta_data('ET_Tid', $tidResp);
            $renewal->update_meta_data('ET_OriginalTid', $originTid);

            if ($mp === 'yes') {
                $renewal->update_meta_data('ET_MultiplePayments', 'yes');
                $renewal->update_meta_data('ET_MultiplePaymentsStatus', $mpStatus ?: 'n/a');
            }

            $renewal->save();

            // Statut du renewal selon la réponse
            $this->applyStatusFromResponse($renewal, $response, $tidResp, $originTid);
            // ➕ NOTE sur la commande de renouvellement
            $note = sprintf(
                __('Easytransac renewal created: status=%1$s, mode=%2$s, RebillCount=%3$d, MPCount=%4$d, Tid=%5$s, OriginalTid=%6$s.', 'easytransac_woocommerce'),
                $status,
                ($mp === 'yes' ? 'MultiplePayments' : (!empty($rebillStat) ? 'Rebill' : 'standard')),
                $rebillCnt,
                $mpCount,
                $tidResp ?: __('n/a', 'easytransac_woocommerce'),
                $originTid ?: __('n/a', 'easytransac_woocommerce')
            );
            $renewal->add_order_note($note);
            $renewal->save();
            
            UtilsGateway::logger()->write('✅ Renewal order créé #' . $renewal->get_id());
            return (int) $renewal->get_id();
        }

        /**
        * 4) Messages MultiplePayments non-captured → simple note sur la commande d’origine
        */
        if ($mp === 'yes' && $mpStatus) {
            $note = sprintf(
                __('MultiplePayments plan: status=%1$s. Count=%2$d. OriginalTid=%3$s.', 'easytransac_woocommerce'),
                $mpStatus,
                $mpCount,
                $originTid ?: __('n/a', 'easytransac_woocommerce')
            );

            if ($order instanceof \WC_Order) {
                $order->add_order_note($note);
                $order->update_meta_data('ET_MultiplePayments', 'yes');
                $order->update_meta_data('ET_MultiplePaymentsStatus', $mpStatus);
                $order->save();
            }

            UtilsGateway::logger()->write($note . ' (noté sur la commande d’origine)');
            return false;
        }

        /**
        * 5) Par défaut : notification non actionnable
        */
        UtilsGateway::logger()->write(sprintf(
            'ℹ️ Notification ignorée (status=%s, originTid=%s, mTid=%s).',
            $status,
            $originTid,
            $mTid
        ));

        return false;
    }


    /** =======================================================================
     *  Callbacks d’annulation côté PSP
     *  ======================================================================= */

    public function easytransacCancelByTid(string $easytransac_tid, ?\WC_Order $context_order = null): void
    {
        if (empty($easytransac_tid)) {
            UtilsGateway::logger()->write('CancelByTid skipped: missing TID.');
            if ($context_order instanceof \WC_Order) {
                $context_order->add_order_note(__('Easytransac: PSP cancellation not sent — TID not found.', 'easytransac_woocommerce'));
            }
            return;
        }

        try {
            $apiKey = get_option('woocommerce_easytransac_settings')['api_key'] ?? '';
            \EasyTransac\Core\Services::getInstance()->provideAPIKey($apiKey);

            $cancel_entity  = (new \EasyTransac\Entities\Cancellation())->setTid($easytransac_tid);
            $cancel_request = new \EasyTransac\Requests\Cancellation();
            $response       = $cancel_request->execute($cancel_entity);

            UtilsGateway::logger()->write('Cancellation response: ' . json_encode($response));
            if ($context_order instanceof \WC_Order) {
                $context_order->add_order_note(__('Easytransac: PSP cancellation sent (by TID).', 'easytransac_woocommerce'));
            }
        } catch (\Exception $exc) {
            UtilsGateway::logger()->write('Cancellation Exception: ' . $exc->getMessage());
            if ($context_order instanceof \WC_Order) {
                $context_order->add_order_note(sprintf(
                    __('Easytransac: API Cancellation error — %s', 'easytransac_woocommerce'),
                    $exc->getMessage()
                ));
            }
        }
    }

    /**
     * Callback quand un abonnement est annulé côté WooCommerce → tentative d’annulation PSP par TID.
     */
    public function easytransacSubscriptionCancelled($subscription): void
    {
        // Récupère l’ID de commande parent depuis l’abonnement (fallback legacy)
        $order_id = method_exists($subscription, 'get_parent_id')
            ? (int) $subscription->get_parent_id()
            : (int) ($subscription->order->id ?? 0);

        $easytransac_tid = $order_id ? (string) get_post_meta($order_id, 'ET_Tid', true) : '';

        // Fallback : TID sur la dernière commande liée
        if (empty($easytransac_tid)) {
            try {
                if (method_exists($subscription, 'get_last_order')) {
                    $last_order = $subscription->get_last_order('any');
                    if ($last_order instanceof \WC_Order) {
                        $candidate = (string) get_post_meta($last_order->get_id(), 'ET_Tid', true);
                        if (!empty($candidate)) {
                            $easytransac_tid = $candidate;
                        }
                    }
                }
            } catch (\Throwable $e) {
                UtilsGateway::logger()->write('Fallback TID error: ' . $e->getMessage());
            }
        }

        if (empty($easytransac_tid)) {
            UtilsGateway::logger()->write('Cancellation skipped: missing ET_Tid.');
            if (method_exists($subscription, 'add_order_note')) {
                $subscription->add_order_note(__('Easytransac: PSP cancellation not sent — TID not found.', 'easytransac_woocommerce'));
            }
            return;
        }

        // Exécute l’annulation PSP par TID
        try {
            $apiKey = get_option('woocommerce_easytransac_settings')['api_key'] ?? '';
            \EasyTransac\Core\Services::getInstance()->provideAPIKey($apiKey);

            $cancel_entity  = (new \EasyTransac\Entities\Cancellation())->setTid($easytransac_tid);
            $cancel_request = new \EasyTransac\Requests\Cancellation();
            $response       = $cancel_request->execute($cancel_entity);

            UtilsGateway::logger()->write('Cancellation response: ' . json_encode($response));
        } catch (\Exception $exc) {
            UtilsGateway::logger()->write('Cancellation Exception: ' . $exc->getMessage());
            if (method_exists($subscription, 'add_order_note')) {
                $subscription->add_order_note(sprintf(
                    __('Easytransac: API Cancellation error — %s', 'easytransac_woocommerce'),
                    $exc->getMessage()
                ));
            }
        }
    }

}
