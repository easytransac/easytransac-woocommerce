<?php
namespace EasyTransacWoo\Gateway\Dependance\Callbacks;

use EasyTransacWoo\Gateway\UtilsGateway;
use EasyTransacWoo\Gateway\UnifiedGateway;
use EasyTransacWoo\Gateway\Dependance\Services\SubscriptionService;

/**
 * Gère les notifications/callbacks EasyTransac côté serveur.
 *
 * @package EasyTransacWoo
 */
class NotificationHandler
{
    private SubscriptionService $subs;

    public function __construct(SubscriptionService $subs)
    {
        $this->subs = $subs;
    }

    /**
     * Point d'entrée principal : traite une réponse de callback EasyTransac.
     */
    public function checkCallbackResponse($gateway): void
    {
        $gateway->initLogger($gateway->getOption('debug_mode'));
        UtilsGateway::logger()->write('CALLBACK RESPONSE');

        if (isset($_GET['listcards'])) {
            $gateway->listcards();
            return;
        }

        $received_data = array_map('stripslashes_deep', $_POST);

        $get_order_id  = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
        $get_order_key = isset($_GET['order_key']) ? wc_clean($_GET['order_key']) : '';

        /**
         * CAS 0 : appel "GET" direct sur ?wc-api=easytransac&order_id=...&order_key=...
         * (aucun POST, donc aucune vraie notif EasyTransac)
         */
        if (empty($received_data) && $get_order_id && $get_order_key) {
            $maybe = wc_get_order($get_order_id);
            if ($maybe && $maybe->get_order_key() === $get_order_key) {
                UtilsGateway::logger()->write('Direct GET on wc-api=easytransac for order #' . $get_order_id);

                // Si déjà payée -> page de retour standard du gateway
                if ($maybe->has_status(['processing', 'completed'])) {
                    if (function_exists('WC') && WC()->cart) {
                        WC()->cart->empty_cart();
                    }
                    $this->redirectTo($gateway->get_return_url($maybe));
                    return;
                }

                // Sinon -> page "commande reçue" WooCommerce
                $this->redirectTo($maybe->get_checkout_order_received_url());
                return;
            }
        }

        try {
            UtilsGateway::logger()->write('CALLBACK OperationType : ' . ($received_data['OperationType'] ?? ''));
        } catch (\Throwable $e) {}

        $api_key = $gateway->getOption('api_key');
        UtilsGateway::logger()->write('CALLBACK PAIEMENT METHODE : ' . print_r($gateway->getGatewayId(), true));
        if (empty($api_key)) {
            $this->redirectTo(UtilsGateway::urlPath());
            return;
        }

        $is_https = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on';
        $response = $this->parseNotificationResponse($received_data, $api_key, $is_https);
        if (!$response) {
            return;
        }

        // --- Notifications "page" ---
        $notifType = $received_data['NotificationType'] ?? '';
        $requestId = $received_data['RequestId'] ?? '';

        if ($notifType === 'page') {

            $oid = null;

            // 1) Via transient créé à la demande de paiement
            if ($requestId !== '') {
                $transient_oid = get_transient('et_req_' . $requestId);
                if ($transient_oid) {
                    $oid = (int) $transient_oid;
                    UtilsGateway::logger()->write('Page callback: found order via transient for RequestId=' . $requestId . ' (order #' . $oid . ')');
                }

                // 2) Fallback via meta ET_RequestId
                if (!$oid) {
                    $oid = $this->findOrderIdByMeta('ET_RequestId', $requestId);
                    if ($oid) {
                        UtilsGateway::logger()->write('Page callback: found order via meta ET_RequestId for RequestId=' . $requestId . ' (order #' . $oid . ')');
                    }
                }
            }

            // 3) Dernier fallback via order_id/order_key
            if (!$oid && $get_order_id && $get_order_key) {
                $maybe = wc_get_order($get_order_id);
                if ($maybe && $maybe->get_order_key() === $get_order_key) {
                    $oid = $get_order_id;
                    UtilsGateway::logger()->write('Page callback: fallback using order_id/order_key for order #' . $oid);
                }
            }

            if ($oid) {
                $order = wc_get_order($oid);
                if ($order) {
                    $this->addUniqueOrderNote(
                        $order,
                        sprintf(
                            __('Easytransac: page callback received (RequestId: %s).', 'easytransac_woocommerce'),
                            $requestId
                        ),
                        '_easytransac_page_callback_note_' . md5((string) $requestId)
                    );
                    UtilsGateway::logger()->write('Page callback matched order #' . $oid);

                    if (method_exists($response, 'setOrderId')) {
                        try {
                            $response->setOrderId($oid);
                        } catch (\Throwable $e) {}
                    }

                    $status = '';
                    try {
                        $status = strtolower((string)$response->getStatus());
                    } catch (\Throwable $e) {}

                    if (in_array($status, ['canceled','cancelled','aborted','abort','denied'], true)) {
                        $order->update_status('failed', __('Payment abandoned by user (page callback)', 'easytransac_woocommerce'));
                        wc_add_notice(__('Payment canceled by the user.', 'easytransac_woocommerce'), 'error');
                        UtilsGateway::logger()->write('Page callback -> treated as cancel (status=' . $status . ')');
                        $this->respondJson(['status' => 'canceled', 'context' => 'page']);
                        $this->redirectTo(wc_get_checkout_url());
                        return;
                    }

                    if ($order->has_status(['processing','completed'])) {
                        if (function_exists('WC') && WC()->cart) {
                            WC()->cart->empty_cart();
                        }
                        $this->respondJson(['status' => 'ok', 'message' => 'Order already paid']);
                        $this->redirectTo($gateway->get_return_url($order));
                        return;
                    }

                    $this->respondJson(['status' => 'received', 'context' => 'page']);
                    $this->redirectTo($order->get_checkout_order_received_url());
                    return;
                }
            }

            // 4) Rien trouvé -> on log et on renvoie vers la home
            UtilsGateway::logger()->write('Page callback avec RequestId inconnu: ' . $requestId);
            $this->respondJson(['status' => 'received', 'context' => 'page-unknown']);
            $this->redirectTo(UtilsGateway::urlPath());
            return;
        }

        // --- Flux “serveur” (transaction) ---
        if (empty($received_data) && !$is_https) {
            $this->redirectTo($gateway->get_return_url());
            return;
        }
        if (empty($received_data)) {
            $this->redirectTo(UtilsGateway::urlPath());
            return;
        }

        $order = $this->getOrderFromResponse($response, $received_data);
        if (!$order) {
            return;
        }

        if ($this->isDropinOrder($order) && $this->isDuplicateDropinNotification($order, $response, $received_data)) {
            UtilsGateway::logger()->write('Drop-in duplicate notification skipped for order #' . $order->get_id());
            if ($order->has_status(['processing','completed']) && function_exists('WC') && WC()->cart) {
                WC()->cart->empty_cart();
            }
            $this->redirectTo($gateway->get_return_url($order));
            return;
        }

        if ($this->isDropinOrder($order) && $this->handleCancelledDropinOrderNotification($order, $response, $received_data)) {
            $this->redirectTo($gateway->get_return_url($order));
            return;
        }

        // Lors d'un premier paiement classique, le client EasyTransac est renvoyé
        // via la notification. On le persiste pour permettre le One-Click ensuite.
        try {
            $user_id   = (int) $order->get_user_id();
            $client    = method_exists($response, 'getClient') ? $response->getClient() : null;
            $client_id = ($client && method_exists($client, 'getId')) ? (string) $client->getId() : '';

            if ($user_id > 0 && $client_id !== '') {
                update_user_meta($user_id, 'easytransac-clientid', $client_id);
                UtilsGateway::logger()->write(
                    'Saved easytransac-clientid=' . $client_id . ' for user #' . $user_id . ' from notification'
                );
            }
        } catch (\Throwable $e) {
            UtilsGateway::logger()->write('Unable to save easytransac-clientid from notification: ' . $e->getMessage());
        }

        // Sauvegarder ET_Tid / ET_RequestId dès qu'on a l'order et la réponse
        try {
            $tid       = method_exists($response, 'getTid') ? (string) $response->getTid() : '';
            $requestId = $received_data['RequestId'] ?? '';

            $dirty = false;

            if ($tid !== '') {
                //$order->update_meta_data('ET_Tid', $tid);
                $dirty = true;
                UtilsGateway::logger()->write('Saved ET_Tid=' . $tid . ' for order #' . $order->get_id());
            }

            if ($requestId !== '') {
                $order->update_meta_data('ET_RequestId', $requestId);
                $dirty = true;
                UtilsGateway::logger()->write('Updated ET_RequestId=' . $requestId . ' for order #' . $order->get_id());
            }

            if ($dirty) {
                $order->save();
            }
        } catch (\Throwable $e) {
            UtilsGateway::logger()->write('Erreur lors de la sauvegarde ET_Tid/ET_RequestId: ' . $e->getMessage());
        }

        // --- Abonnement ---
        if (
        function_exists('wcs_order_contains_subscription')
            && function_exists('wcs_get_subscriptions_for_order')
            && class_exists('\WC_Subscription')
            && wcs_order_contains_subscription($order)
        ) {
            UtilsGateway::logger()->write('Subscription payment notification for Order: ' . $order->get_id());

            $subscriptions = wcs_get_subscriptions_for_order($order, ['order_type' => 'any']);
            if (!is_array($subscriptions)) {
                $subscriptions = [];
            }

            $subscription = $this->findMatchingSubscription($subscriptions, $order);

            if ($subscription instanceof \WC_Subscription) {
                UtilsGateway::logger()->write('Subscription payment notification for subscription ID: ' . $subscription->get_id());
                UtilsGateway::logger()->write('Subscription payment notification for subscription statut: ' . $subscription->get_status());

                $sub_status = $subscription->get_status();
                if (in_array($sub_status, ['active', 'on-hold', 'pending'], true)) {
                    $this->subs->processRenewalOrder($response, $subscription, $order);
                }
            } else {
                UtilsGateway::logger()->write('❌ Invalid subscription for order #' . $order->get_id());
            }
        } else {
            UtilsGateway::logger()->write(
                'Subscription handling skipped: WooCommerce Subscriptions absent or order has no subscription. Order #' . $order->get_id()
            );
        }

        // Vérification montants et statuts
        $this->verifyOrderAmounts($response, $order);
        $this->handleNotificationMessages($response, $order);
        $this->finalizeOrderStatus($response, $order);

        if ($this->isDropinOrder($order)) {
            $this->markDropinNotificationProcessed($order, $response, $received_data);
        }

        // Vider panier si déjà payé
        if ($order->has_status(['processing','completed'])) {
            if (function_exists('WC') && WC()->cart) {
                WC()->cart->empty_cart();
            }
        }

        $this->redirectTo($gateway->get_return_url($order));
    }

    private function respondJson(array $payload): void
    {
        if (!isset($_GET['wc-api'])) {
            if (function_exists('wp_send_json')) {
                wp_send_json($payload);
            } else {
                header('Content-Type: application/json');
                echo json_encode($payload);
            }
            exit;
        }
    }

    private function redirectTo($url): void
    {
        wp_safe_redirect(esc_url_raw($url));
        exit;
    }

    private function parseNotificationResponse($data, $api_key, $is_https)
    {
        if (!$is_https && empty($data)) {
            return null;
        }
        try {
            $response = \EasyTransac\Core\PaymentNotification::getContent($data, $api_key);
            if (!$response) {
                throw new \Exception('empty response');
            }
            return $response;
        } catch (\Exception $exc) {
            UtilsGateway::logger()->write('Payment error: ' . $exc->getCode() . ' (' . $exc->getMessage() . ')');
            $this->redirectTo(UtilsGateway::urlPath());
            return null;
        }
    }

    private function findOrderIdByMeta(string $meta_key, string $meta_value): ?int
    {
        if (function_exists('wc_get_orders')) {
            $orders = wc_get_orders([
                'limit'      => 1,
                'return'     => 'ids',
                'meta_key'   => $meta_key,
                'meta_value' => $meta_value,
            ]);

            if (!empty($orders)) {
                return (int) reset($orders);
            }
        }

        $q = new \WP_Query([
            'post_type'      => 'shop_order',
            'meta_key'       => $meta_key,
            'meta_value'     => $meta_value,
            'fields'         => 'ids',
            'posts_per_page' => 1,
            'no_found_rows'  => true,
        ]);
        return !empty($q->posts) ? (int)$q->posts[0] : null;
    }

    private function getOrderFromResponse($response, $data)
    {
        $rawOrderId = $_POST['OrderId'] ?? $response->getOrderId() ?? null;
        $rawOrderId = is_string($rawOrderId) ? trim($rawOrderId) : $rawOrderId;
        $orderId    = (is_scalar($rawOrderId) && ctype_digit((string)$rawOrderId)) ? (int)$rawOrderId : 0;

        if ($orderId <= 0) {
            $requestId = isset($data['RequestId']) ? (string) $data['RequestId'] : '';
            $orderId = $this->findOrderIdByRequestId($requestId);
        }

        if ($orderId <= 0) {
            UtilsGateway::logger()->write('❌ OrderId manquant/invalide: ' . print_r($rawOrderId, true));
            return null;
        }

        $order = wc_get_order($orderId);
        if (!$order instanceof \WC_Order || !$order->get_id()) {
            UtilsGateway::logger()->write('❌ Order non trouvée avec ID: ' . $orderId);
            return null;
        }

        if (method_exists($response, 'getOperationType') && $response->getOperationType() === 'credit') {
            return $this->handleCreditOperation($response, $data);
        }
        return $order;
    }

    private function findOrderIdByRequestId(string $requestId): int
    {
        if ($requestId === '') {
            return 0;
        }

        $transient_oid = get_transient('et_req_' . $requestId);
        if ($transient_oid) {
            return (int) $transient_oid;
        }

        return (int) ($this->findOrderIdByMeta('ET_RequestId', $requestId) ?: 0);
    }

    private function handleCreditOperation($response, $data)
    {
        $description = $data['Description'] ?? '';
        if (empty($description)) {
            error_log('EasyTransac debug: error : missing description for credit decode');
            return null;
        }

        preg_match_all("/[0-9]+/", $description, $matches);
        foreach (end($matches) as $possible_id) {
            try {
                $possible_id = (int)$possible_id;
                $order = new \WC_Order($possible_id);
                if ($order && $order->get_total() > 0 && $response->getAmount() == $order->get_total()) {
                    $response->setOrderId($possible_id);
                    return $order;
                }
            } catch (\Throwable $th) {
                continue;
            }
        }
        return null;
    }

    private function findMatchingSubscription($subscriptions, $order)
    {
        $order_id = (int)($order instanceof \WC_Order ? $order->get_id() : 0);
        foreach ($subscriptions as $subscription) {
            if (!$subscription instanceof \WC_Subscription) {
                continue;
            }
            if (method_exists($subscription, 'get_parent_id') && (int)$subscription->get_parent_id() === $order_id) {
                return $subscription;
            }
            if (method_exists($subscription, 'get_parent')) {
                $parent = $subscription->get_parent();
                if ($parent instanceof \WC_Order && (int)$parent->get_id() === $order_id) {
                    return $subscription;
                }
            }
        }
        return null;
    }

    private function normalize_gateway_amount($raw)
    {
        if ($raw === null) {
            return null;
        }
        // EasyTransac renvoie déjà les montants en euros (ex: 300.00)
        return (float) $raw;
    }

    public function verifyOrderAmounts($response, $order): void
    {
        $gatewayAmount = (float) number_format($this->normalize_gateway_amount($response->getAmount()), 2, '.', '');
        $orderTotal    = (float) number_format((float) $order->get_total(), 2, '.', '');
        $delta         = abs($gatewayAmount - $orderTotal);

        if ($delta > 0.01) {
            $msg = sprintf(
                __('Order "%1$s" total %2$s EUR does not match the %3$s of %4$s EUR received from Easytransac (Δ=%5$s).', 'easytransac_woocommerce'),
                $order->get_id(),
                number_format($orderTotal, 2, '.', ''),
                ($response->getOperationType() === 'payment' ? __('payment', 'easytransac_woocommerce') : __('credit', 'easytransac_woocommerce')),
                number_format($gatewayAmount, 2, '.', ''),
                number_format($delta, 2, '.', '')
            );
            $order->add_order_note($msg);
            UtilsGateway::logger()->write('Amount mismatch for order #' . $order->get_id() . ' : ' . $msg);
            do_action('easytransac_amount_mismatch', $order, $gatewayAmount, $orderTotal, $response);
        }
    }

    private function handleNotificationMessages($response, $order): void
    {
        $notificationMessages = [];

        $amount_received = (float) number_format($this->normalize_gateway_amount($response->getAmount()), 2, '.', '');
        $amount_expected = (float) number_format((float) $order->get_total(), 2, '.', '');

        if (abs($amount_received - $amount_expected) > 0.01) {
            $notificationMessages[] = sprintf(
                __('Order "%1$s" total %2$s EUR does not match the %3$s of %4$s EUR received from Easytransac.', 'easytransac_woocommerce'),
                $order->get_id(),
                number_format($amount_expected, 2, '.', ''),
                ($response->getOperationType() === 'payment' ? __('payment', 'easytransac_woocommerce') : __('credit', 'easytransac_woocommerce')),
                number_format($amount_received, 2, '.', '')
            );
            $order->add_order_note(end($notificationMessages));
            UtilsGateway::logger()->write('handleNotificationMessages mismatch: ' . end($notificationMessages));
        }

        // En cas de mismatch, on envoie un mail si configuré,
        // mais on NE COUPE PAS le flux de traitement.
        if (!empty($notificationMessages)) {
            $notifEmail = get_option('woocommerce_easytransac_settings')['notifemail'] ?? '';
            if (!empty($notifEmail)) {
                $subject = __('Easytransac notification', 'easytransac_woocommerce');
                $message = implode("\n", $notificationMessages);
                $emails  = array_filter(preg_split('/[,;]/', $notifEmail));

                foreach ($emails as $destEmail) {
                    $destEmail = trim($destEmail);
                    if (filter_var($destEmail, FILTER_VALIDATE_EMAIL)) {
                        wp_mail($destEmail, $subject, $message);
                    }
                }
            }
        }
    }

    private function finalizeOrderStatus($response, $order): void
    {
        // On force ET_Tid ici aussi pour être sûr qu'il existe
       // Récupère le TID envoyé par EasyTransac
        $tid = (string) $response->getTid();

        // Vérifie qu'on a un TID valide
        if ($tid !== '') {

            // Vérifie si ET_Tid existe déjà
            $existing_tid = $order->get_meta('ET_Tid', true);

            if (!empty($existing_tid)) {
                // Le TID existe déjà → on NE met pas à jour
                UtilsGateway::logger()->write(
                    'finalizeOrderStatus: ET_Tid already exists (' . $existing_tid . ') — no update for order #' . $order->get_id()
                );
            } else {
                // Le TID n’existe pas → on l’enregistre
                $order->update_meta_data('ET_Tid', $tid);
                $order->save();

                UtilsGateway::logger()->write(
                    'finalizeOrderStatus: saved new ET_Tid=' . $tid . ' for order #' . $order->get_id()
                );
            }
        }

        if ($order->get_status() === 'processing') {
            UtilsGateway::logger()->write('finalizeOrderStatus: order #' . $order->get_id() . ' already processing');
            return;
        }

        $status = strtolower((string)$response->getStatus());
        switch ($status) {
            case 'failed':
                $order->update_status('failed', $response->getMessage());
                $order->add_order_note(sprintf(
                    __('Easytransac: payment failed – %s', 'easytransac_woocommerce'),
                    $response->getMessage()
                ));
                break;

            case 'canceled':
            case 'cancelled':
            case 'aborted':
            case 'abort':
            case 'denied':
                $order->update_status('failed', __('Payment abandoned by user', 'easytransac_woocommerce'));
                $order->add_order_note(__('Easytransac: payment abandoned', 'easytransac_woocommerce'));
                break;

            case 'authorized':
            case 'captured':
                $order->payment_complete($response->getTid());
                $order->add_order_note(sprintf(
                    __('Easytransac: payment %1$s (TID %2$s)', 'easytransac_woocommerce'),
                    strtolower((string)$response->getStatus()),
                    $response->getTid()
                ));
                break;

            case 'pending':
            case 'refunded':
                $order->update_status($status, $response->getMessage());
                $order->add_order_note(sprintf(
                    __('Easytransac: status %1$s – %2$s', 'easytransac_woocommerce'),
                    strtolower((string)$response->getStatus()),
                    $response->getMessage()
                ));
                break;
        }
    }

    private function isDropinOrder($order): bool
    {
        return $order instanceof \WC_Order && $order->get_meta('_easytransac_dropin') === 'yes';
    }

    private function handleCancelledDropinOrderNotification(\WC_Order $order, $response, array $data): bool
    {
        if (!$order->has_status('cancelled')) {
            return false;
        }

        $status = method_exists($response, 'getStatus') ? strtolower((string) $response->getStatus()) : '';

        if (in_array($status, ['authorized', 'captured'], true)) {
            $tid = method_exists($response, 'getTid') ? (string) $response->getTid() : '';

            if ($tid !== '' && !$order->get_meta('ET_Tid', true)) {
                $order->update_meta_data('ET_Tid', $tid);
            }

            $this->addUniqueOrderNote(
                $order,
                __('Easytransac Drop-in payment was confirmed after the order had been cancelled. Order reopened automatically.', 'easytransac_woocommerce'),
                '_easytransac_dropin_reopened_after_cancel_note'
            );

            $order->payment_complete($tid);
            $this->markDropinNotificationProcessed($order, $response, $data);

            if (function_exists('WC') && WC()->cart) {
                WC()->cart->empty_cart();
            }

            return true;
        }

        $this->addUniqueOrderNote(
            $order,
            __('Easytransac Drop-in notification received after cancellation. No status change applied.', 'easytransac_woocommerce'),
            '_easytransac_dropin_notification_after_cancel_note_' . md5($status)
        );
        $this->markDropinNotificationProcessed($order, $response, $data);

        return true;
    }

    private function getDropinNotificationKey($response, array $data): string
    {
        $parts = [
            'server',
            isset($data['RequestId']) ? (string) $data['RequestId'] : '',
            method_exists($response, 'getTid') ? (string) $response->getTid() : '',
            method_exists($response, 'getStatus') ? strtolower((string) $response->getStatus()) : '',
            method_exists($response, 'getOperationType') ? strtolower((string) $response->getOperationType()) : '',
        ];

        return md5(implode('|', $parts));
    }

    private function isDuplicateDropinNotification(\WC_Order $order, $response, array $data): bool
    {
        $processed = $order->get_meta('_easytransac_dropin_processed_notifications');
        $processed = is_array($processed) ? $processed : [];

        return in_array($this->getDropinNotificationKey($response, $data), $processed, true);
    }

    private function markDropinNotificationProcessed(\WC_Order $order, $response, array $data): void
    {
        $processed = $order->get_meta('_easytransac_dropin_processed_notifications');
        $processed = is_array($processed) ? $processed : [];
        $processed[] = $this->getDropinNotificationKey($response, $data);
        $processed = array_values(array_slice(array_unique($processed), -10));

        $order->update_meta_data('_easytransac_dropin_processed_notifications', $processed);
        $order->save();
    }

    private function addUniqueOrderNote(\WC_Order $order, string $note, string $meta_key): void
    {
        if ($order->get_meta($meta_key)) {
            return;
        }

        $order->add_order_note($note);
        $order->update_meta_data($meta_key, 'yes');
        $order->save();
    }
}
