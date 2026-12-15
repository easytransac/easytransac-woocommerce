<?php

namespace EasyTransac\WooCommerce;

use EasyTransac\Commerce\Notification\Event;
use EasyTransac\Commerce\Order\Decision;
use EasyTransac\Commerce\Order\Plan;
use EasyTransac\Commerce\Support\Money;
use WC_Order;

/**
 * WooCommerce Subscriptions on top of EasyTransac rebills: EasyTransac runs the schedule
 * (gateway_scheduled_payments), each captured charge becomes a renewal order.
 */
final class Subscriptions
{
    public const META_PARENT_TID = '_easytransac_rebill_tid';
    public const META_STOPPED = '_easytransac_rebill_stopped';

    private const RECURRENCES = [
        'day' => [1 => 'daily'],
        'week' => [1 => 'weekly'],
        'month' => [1 => 'monthly', 2 => 'bimonthly', 3 => 'quarterly', 6 => 'biannual'],
        'year' => [1 => 'yearly'],
    ];

    public static function active(): bool
    {
        return class_exists('WC_Subscriptions') && function_exists('wcs_get_subscriptions_for_order');
    }

    public function register(): void
    {
        if (!self::active()) {
            return;
        }
        // Also on pending-cancel, as version 3 did: the next EasyTransac charge may come before WooCommerce ends the
        // subscription. A reactivated subscription is then renewed by manual payment.
        foreach (['pending-cancel', 'cancelled', 'expired'] as $status) {
            add_action('woocommerce_subscription_status_' . $status, [$this, 'stop']);
        }
    }

    /**
     * The checkout can be paid by EasyTransac: at most one subscription, bought alone, without trial,
     * on a billing period the API supports.
     */
    public static function cartIsPayable(bool $gatewaySupportsSubscriptions): bool
    {
        if (!self::active() || !function_exists('WC') || !WC()->cart || !\WC_Subscriptions_Cart::cart_contains_subscription()) {
            return true;
        }
        if (!$gatewaySupportsSubscriptions) {
            return false;
        }
        $items = WC()->cart->get_cart();
        if (count($items) !== 1) {
            return false;
        }
        $item = reset($items);
        $product = $item['data'] ?? null;
        if ((int) $item['quantity'] !== 1 || !$product || \WC_Subscriptions_Product::get_trial_length($product) > 0) {
            return false;
        }

        return self::recurrence(
            (string) \WC_Subscriptions_Product::get_period($product),
            (int) \WC_Subscriptions_Product::get_interval($product)
        ) !== null;
    }

    public static function recurrence(string $period, int $interval): ?string
    {
        return self::RECURRENCES[$period][$interval] ?? null;
    }

    private static function subscriptionOf(WC_Order $order): ?\WC_Subscription
    {
        if (!self::active() || !wcs_order_contains_subscription($order, 'parent')) {
            return null;
        }
        $subscriptions = wcs_get_subscriptions_for_order($order, ['order_type' => 'parent']);

        return count($subscriptions) === 1 ? reset($subscriptions) : null;
    }

    public static function planFor(WC_Order $order): Plan
    {
        $subscription = self::subscriptionOf($order);
        if (!$subscription) {
            if (self::active() && wcs_order_contains_subscription($order, 'parent')) {
                throw new \InvalidArgumentException(__('Only one subscription can be paid at a time.', 'easytransac'));
            }

            return Plan::single();
        }
        $recurrence = self::recurrence($subscription->get_billing_period(), (int) $subscription->get_billing_interval());
        if ($recurrence === null) {
            throw new \InvalidArgumentException(__('This subscription billing period is not supported.', 'easytransac'));
        }

        return Plan::rebill($recurrence);
    }

    public static function recurringCents(WC_Order $order): int
    {
        $subscription = self::subscriptionOf($order);

        return $subscription ? Money::toCents($subscription->get_total()) : Money::toCents($order->get_total());
    }

    public static function withFirstCharge(Plan $plan, int $firstChargeCents): Plan
    {
        return Plan::rebill($plan->recurrence(), $firstChargeCents);
    }

    public function activated(WC_Order $order, Event $event): void
    {
        $subscription = self::subscriptionOf($order);
        if ($subscription) {
            $subscription->update_meta_data(self::META_PARENT_TID, $event->tid);
            $subscription->save();
        }
    }

    public function recurring(WC_Order $parent, Decision $decision, Event $event): void
    {
        $subscription = self::subscriptionOf($parent);
        if (!$subscription) {
            $parent->add_order_note(sprintf('EasyTransac: %s %s (%s).', $decision->reason, Money::toDecimal((int) $decision->amountCents), $event->tid));
            $parent->save();

            return;
        }

        $renewal = wcs_create_renewal_order($subscription);
        if (is_wp_error($renewal)) {
            $parent->add_order_note('EasyTransac: ' . $renewal->get_error_message());
            $parent->save();

            return;
        }
        $renewal->set_payment_method($parent->get_payment_method());
        $renewal->update_meta_data(OrderStore::META_TID, $event->tid);
        if ($decision->action === Decision::RECURRING_PAID) {
            if ($decision->amountCents !== Money::toCents($renewal->get_total())) {
                $renewal->update_meta_data(OrderStore::META_REVIEW, sprintf('Charged %s, renewal total %s', Money::toDecimal((int) $decision->amountCents), $renewal->get_total()));
                $renewal->save();
                $renewal->update_status('on-hold', sprintf(
                    __('EasyTransac charged %1$s, the renewal order total is %2$s: check the subscription before shipping.', 'easytransac'),
                    Money::toDecimal((int) $decision->amountCents),
                    $renewal->get_total()
                ));

                return;
            }
            $renewal->save();
            $renewal->payment_complete($event->tid);
        } else {
            $renewal->save();
            $renewal->update_status('failed', sprintf('EasyTransac: %s (%s).', $decision->reason, $event->tid));
        }
    }

    /**
     * The subscription ends in WooCommerce: stop the EasyTransac rebill so no further charge happens.
     */
    public function stop($subscription): void
    {
        if (!$subscription instanceof \WC_Subscription || !array_key_exists($subscription->get_payment_method(), Settings::KEY_NAMES)) {
            return;
        }
        if ($subscription->get_meta(self::META_STOPPED)) {
            return;
        }
        // Only a transaction known to carry the rebill is cancelled: cancelling a plain capture would void the payment.
        $tid = (string) $subscription->get_meta(self::META_PARENT_TID);
        $parent = $subscription->get_parent();
        if ($tid === '' && $parent instanceof \WC_Order && (string) $parent->get_meta(OrderStore::META_TID) === '') {
            // Subscription started with version 3: its rebill was carried by the first payment.
            $tid = (string) $parent->get_meta(OrderStore::LEGACY_META_TID);
        }
        if ($tid === '') {
            $subscription->add_order_note(__('No EasyTransac recurring payment is known for this subscription: check the EasyTransac dashboard.', 'easytransac'));
            $subscription->save();

            return;
        }

        $result = Settings::gateway($subscription->get_payment_method())->cancel($tid);
        if ($result->success) {
            $subscription->update_meta_data(self::META_STOPPED, current_time('mysql'));
            $subscription->add_order_note(sprintf(__('EasyTransac recurring payments stopped (%s).', 'easytransac'), $tid));
        } else {
            $subscription->add_order_note(sprintf(
                __('EasyTransac recurring payments could not be stopped (%1$s): %2$s. Stop them in the EasyTransac dashboard.', 'easytransac'),
                $tid,
                (string) $result->errorMessage
            ));
        }
        $subscription->save();
    }
}
