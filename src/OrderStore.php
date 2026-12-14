<?php

namespace EasyTransac\WooCommerce;

use EasyTransac\Commerce\Notification\Event;
use EasyTransac\Commerce\Order\Decision;
use EasyTransac\Commerce\Order\OrderReference;
use EasyTransac\Commerce\Order\OrderState;
use EasyTransac\Commerce\Order\OrderStore as Store;
use EasyTransac\Commerce\Order\OrderView;
use EasyTransac\Commerce\Support\Money;
use WC_Order;

/**
 * WooCommerce orders seen by the payment core. Uses the WC_Order API only (HPOS compatible).
 */
final class OrderStore implements Store
{
    public const META_TID = '_easytransac_tid';
    public const META_EXPECTED = '_easytransac_expected_charge';
    public const META_EVENTS = '_easytransac_events';
    public const META_REVIEW = '_easytransac_review';
    public const LEGACY_META_TID = 'ET_Tid';

    /** @var Subscriptions */
    private $subscriptions;

    public function __construct(Subscriptions $subscriptions)
    {
        $this->subscriptions = $subscriptions;
    }

    public function order(string $reference): ?WC_Order
    {
        $id = OrderReference::parse(Settings::orderPrefix(), $reference);
        $order = $id ? wc_get_order($id) : null;
        if (!$order instanceof WC_Order || $order instanceof \WC_Order_Refund) {
            return null;
        }

        // An order whose payment started here and was then paid another way is still found: a late payment is flagged.
        return self::isOurs($order) || (int) $order->get_meta(self::META_EXPECTED) > 0 ? $order : null;
    }

    public static function isOurs(WC_Order $order): bool
    {
        return in_array($order->get_payment_method(), array_keys(Settings::KEY_NAMES), true);
    }

    public function find(string $reference): ?OrderView
    {
        $order = $this->order($reference);
        if (!$order) {
            return null;
        }

        $expected = (int) $order->get_meta(self::META_EXPECTED);
        $view = new OrderView(
            $reference,
            self::isOurs($order) ? self::state($order) : OrderState::PAID,
            $expected > 0 ? $expected : Money::toCents($order->get_total()),
            $order->get_currency(),
            self::tid($order)
        );
        $view->refundedCents = Money::toCents($order->get_total_refunded());

        return $view;
    }

    public static function tid(WC_Order $order): ?string
    {
        $tid = (string) $order->get_meta(self::META_TID) ?: (string) $order->get_meta(self::LEGACY_META_TID);

        return $tid !== '' ? $tid : null;
    }

    public static function state(WC_Order $order): string
    {
        switch ($order->get_status()) {
            case 'processing':
            case 'completed':
                return OrderState::PAID;
            case 'refunded':
                return OrderState::REFUNDED;
            case 'on-hold':
                return $order->get_date_paid() ? OrderState::PAID : OrderState::PENDING;
            case 'failed':
                return OrderState::FAILED;
            case 'cancelled':
                return OrderState::CANCELLED;
            default:
                return $order->get_date_paid() ? OrderState::PAID : OrderState::AWAITING;
        }
    }

    public function lock(string $reference): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $this->lockName($reference))) === 1;
    }

    public function unlock(string $reference): void
    {
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $this->lockName($reference)));
    }

    public function wasApplied(string $reference, string $idempotencyKey): bool
    {
        $order = $this->order($reference);

        return $order && in_array($idempotencyKey, (array) $order->get_meta(self::META_EVENTS), true);
    }

    public function apply(OrderView $view, Decision $decision, Event $event): void
    {
        $order = $this->order($view->reference);
        if (!$order) {
            return;
        }
        $this->remember($order, $decision->idempotencyKey);
        $note = sprintf('EasyTransac: %s (%s).', $decision->reason, $event->tid);

        switch ($decision->action) {
            case Decision::MARK_PAID:
                $order->update_meta_data(self::META_TID, $decision->tid);
                if ($decision->revived) {
                    $order->add_order_note(__('Paid after the order had been cancelled or had failed: check the stock before shipping.', 'easytransac'));
                }
                $order->add_order_note($note);
                $order->save();
                $order->payment_complete((string) $decision->tid);
                $this->rememberClient($order, $event);
                $this->subscriptions->activated($order, $event);
                break;
            case Decision::MARK_PENDING:
                $order->update_meta_data(self::META_TID, $decision->tid);
                if (in_array($event->operationType, ['debit', 'paybybank'], true) && $order->has_status('pending')) {
                    $order->update_status('on-hold', $note);
                } else {
                    $order->add_order_note($note);
                }
                $order->save();
                break;
            case Decision::MARK_FAILED:
                $order->update_status('failed', $note);
                break;
            case Decision::REVIEW:
                $order->update_meta_data(self::META_REVIEW, $decision->reason);
                if ($order->is_paid()) {
                    $order->add_order_note($note);
                    $order->save();
                } else {
                    $order->update_meta_data(self::META_TID, $decision->tid);
                    $order->update_status('on-hold', $note . ' ' . __('Do not ship before checking the payment.', 'easytransac'));
                }
                Settings::log()->warning('Order ' . $order->get_id() . ' held for review: ' . $decision->reason);
                break;
            case Decision::RECORD_REFUND:
                $order->save();
                $refund = wc_create_refund([
                    'amount' => Money::toDecimal((int) $decision->amountCents),
                    'reason' => __('Refund made in EasyTransac', 'easytransac'),
                    'order_id' => $order->get_id(),
                    'refund_payment' => false,
                    'restock_items' => false,
                ]);
                if (is_wp_error($refund)) {
                    $order->add_order_note($note . ' ' . $refund->get_error_message());
                }
                break;
            case Decision::RECURRING_PAID:
            case Decision::RECURRING_FAILED:
                $order->save();
                $this->subscriptions->recurring($order, $decision, $event);
                break;
            case Decision::NOTE:
                $order->add_order_note($note);
                $order->save();
                break;
        }
    }

    /**
     * Saved cards are offered only to the account that owns the billing email: the API matches its
     * customers by email, so another payer's ClientId must never land on this account.
     */
    private function rememberClient(WC_Order $order, Event $event): void
    {
        $userId = $order->get_customer_id();
        if (!$event->clientId || !$userId || $event->operationType !== 'payment') {
            return;
        }
        $user = get_userdata($userId);
        if ($user && strcasecmp(trim((string) $user->user_email), trim((string) $order->get_billing_email())) === 0) {
            update_user_meta($userId, Plugin::USER_CLIENT_ID, sanitize_text_field($event->clientId));
        }
    }

    private function remember(WC_Order $order, string $key): void
    {
        $keys = (array) $order->get_meta(self::META_EVENTS);
        $keys[] = $key;
        $order->update_meta_data(self::META_EVENTS, array_slice(array_values(array_unique($keys)), -100));
    }

    private function lockName(string $reference): string
    {
        global $wpdb;

        return 'et_' . md5(DB_NAME . $wpdb->prefix . get_current_blog_id() . '_' . $reference);
    }
}
