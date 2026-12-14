<?php

namespace EasyTransacWoo\Hooks;

/**
 * Cancels unpaid checkout orders and handles EasyTransac-specific cleanup.
 */
class StockCancelHook
{
    /**
     * Register the scheduled unpaid-order cancellation hook.
     *
     * @return void
     */
    public static function init(): void
    {
        add_action('easytransac_cancel_unpaid_orders_event', [self::class, 'cancel_unpaid_orders']);
    }

    /**
     * Cancel unpaid orders after the WooCommerce hold-stock delay.
     *
     * @return void
     */
    public static function cancel_unpaid_orders(): void
    {
        $held_duration = absint(get_option('woocommerce_hold_stock_minutes'));

        if ($held_duration < 1) {
            return;
        }

        wp_clear_scheduled_hook('woocommerce_cancel_unpaid_orders');

        $data_store = \WC_Data_Store::load('order');
        $unpaid_orders = $data_store->get_unpaid_orders(
            strtotime('-' . (($held_duration * 60) - 30) . ' SECONDS', current_time('timestamp'))
        );

        if ($unpaid_orders) {
            foreach ($unpaid_orders as $unpaid_order) {
                $order = wc_get_order($unpaid_order);
                if (!$order instanceof \WC_Order) {
                    continue;
                }

                if (!apply_filters('woocommerce_cancel_unpaid_order', 'checkout' === $order->get_created_via(), $order)) {
                    continue;
                }

                $is_easytransac_dropin = self::is_easytransac_dropin_order($order);

                if (
                    !$is_easytransac_dropin
                    && get_option('woocommerce_manage_stock') === 'yes'
                    && $order->get_payment_method() === 'easytransac'
                ) {
                    self::restore_easytransac_stock($order);
                }

                $order->update_status(
                    'cancelled',
                    $is_easytransac_dropin
                        ? __('Easytransac Drop-in order cancelled - payment session expired.', 'easytransac_woocommerce')
                        : __('Unpaid order cancelled - time limit reached.', 'woocommerce')
                );

                if ($is_easytransac_dropin) {
                    self::cancel_linked_subscriptions($order);
                }
            }
        }

        wp_clear_scheduled_hook('easytransac_cancel_unpaid_orders_event');
        $delta = ($held_duration * 60) - 30;
        if ($delta < 30) {
            $delta = 60;
        }
        wp_schedule_single_event(time() + $delta, 'easytransac_cancel_unpaid_orders_event');
    }

    private static function restore_easytransac_stock(\WC_Order $order): void
    {
        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            if (!$product) {
                continue;
            }

            wc_update_product_stock($product, $item->get_quantity(), 'increase');
        }
    }

    private static function is_easytransac_dropin_order(\WC_Order $order): bool
    {
        return $order->get_payment_method() === 'easytransac'
            && $order->get_meta('_easytransac_dropin') === 'yes';
    }

    private static function cancel_linked_subscriptions(\WC_Order $order): void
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
                __('Easytransac Drop-in subscription cancelled because the initial payment session expired.', 'easytransac_woocommerce')
            );
        }
    }
}
