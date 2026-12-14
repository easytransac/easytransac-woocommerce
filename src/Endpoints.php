<?php

namespace EasyTransac\WooCommerce;

use EasyTransac\Commerce\Notification\InvalidNotification;
use EasyTransac\Commerce\Order\EventProcessor;
use EasyTransac\Commerce\Order\OrderReference;
use EasyTransac\Commerce\Order\OrderState;
use RuntimeException;
use WC_Order;

/**
 * Notification from EasyTransac, and customer coming back from the payment page.
 */
final class Endpoints
{
    public function notification(): void
    {
        $log = Settings::log();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authenticated by the API signature
        $post = wp_unslash($_POST);
        $raw = (string) file_get_contents('php://input');

        try {
            $event = Settings::reader()->read(is_array($post) ? $post : [], $raw, $_SERVER);
        } catch (InvalidNotification $e) {
            $log->warning('Notification refused: ' . $e->getMessage(), ['ip' => $_SERVER['REMOTE_ADDR'] ?? '']);
            $this->respond(403, 'Invalid signature');
        }

        $log->debug('Notification', ['Tid' => $event->tid, 'OrderId' => $event->orderReference, 'Status' => $event->status, 'Type' => $event->type, 'Amount' => $event->amountCents]);
        try {
            $decision = (new EventProcessor(Plugin::orderStore()))->process($event, Settings::gatewayForKeyName((string) $event->keyName));
        } catch (RuntimeException $e) {
            $this->respond(503, 'Busy, retry later');
        }
        $log->info(sprintf('Notification %s %s order %s: %s', $event->tid, $event->status, $event->orderReference, $decision->action . ' (' . $decision->reason . ')'));

        $this->respond(200, 'OK');
    }

    /**
     * The browser data only says which order to look at: the order key proves the customer owns it,
     * the API tells its state.
     */
    public function customerReturn(): void
    {
        $order = $this->orderFromQuery();
        if (!$order) {
            wp_safe_redirect(wc_get_cart_url());
            exit;
        }

        $this->confirm($order);
        $order = wc_get_order($order->get_id());

        if ($order->is_paid() || $order->has_status('on-hold')) {
            WC()->cart && WC()->cart->empty_cart();
            wp_safe_redirect($order->get_checkout_order_received_url());
            exit;
        }
        if ($order->has_status('failed')) {
            wc_add_notice(__('Your payment was refused. You can try again or choose another payment method.', 'easytransac'), 'error');
            wp_safe_redirect($order->get_checkout_payment_url());
            exit;
        }

        // Still processing (3DS, bank): the notification will settle the order.
        wp_safe_redirect($order->get_checkout_order_received_url());
        exit;
    }

    public function customerCancel(): void
    {
        $order = $this->orderFromQuery();
        if ($order && !$order->is_paid()) {
            wc_add_notice(__('Payment cancelled. You can try again or choose another payment method.', 'easytransac'), 'notice');
            wp_safe_redirect($order->get_checkout_payment_url());
            exit;
        }
        wp_safe_redirect(wc_get_cart_url());
        exit;
    }

    private function confirm(WC_Order $order): void
    {
        if (OrderState::isSettled(OrderStore::state($order))) {
            return;
        }
        $reference = OrderReference::build(Settings::orderPrefix(), $order->get_id());
        $gateway = Settings::gateway($order->get_payment_method());
        $event = null;

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- signed by the API, then re-read from the API
        $post = wp_unslash($_POST);
        if (!empty($post['Tid'])) {
            try {
                $signed = Settings::reader()->read($post, '', $_SERVER);
                if ($signed->orderReference === $reference) {
                    $event = $gateway->status($signed->tid);
                }
            } catch (InvalidNotification $e) {
                Settings::log()->warning('Unsigned return data for order ' . $order->get_id());
            }
        }
        if (!$event && ($requestId = (string) $order->get_meta(Plugin::META_REQUEST_ID)) !== '') {
            $event = $gateway->statusOfRequest($requestId);
        }
        if (!$event || $event->orderReference !== $reference) {
            return;
        }

        try {
            (new EventProcessor(Plugin::orderStore()))->process($event, $gateway);
        } catch (RuntimeException $e) {
            // Being handled by the notification at the same moment.
        }
    }

    private function orderFromQuery(): ?WC_Order
    {
        $id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
        $key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';
        $order = $id ? wc_get_order($id) : null;
        if (!$order instanceof WC_Order || $key === '' || !hash_equals($order->get_order_key(), $key)) {
            return null;
        }

        return array_key_exists($order->get_payment_method(), Settings::KEY_NAMES) ? $order : null;
    }

    /**
     * @return never
     */
    private function respond(int $status, string $body): void
    {
        status_header($status);
        header('Content-Type: text/plain; charset=utf-8');
        echo $body;
        exit;
    }
}
