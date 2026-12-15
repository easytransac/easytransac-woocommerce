<?php

namespace EasyTransac\WooCommerce;

use EasyTransac\WooCommerce\Gateway\CardGateway;
use EasyTransac\WooCommerce\Gateway\PayByBankGateway;
use EasyTransac\WooCommerce\Gateway\SepaGateway;
use WC_Order;

final class Plugin
{
    public const META_REQUEST_ID = '_easytransac_request_id';
    public const USER_CLIENT_ID = '_easytransac_client_id';

    /** @var Subscriptions|null */
    private static $subscriptions;

    public static function boot(): void
    {
        load_plugin_textdomain('easytransac', false, dirname(plugin_basename(EASYTRANSAC_FILE)) . '/languages');
        Migration::run();

        self::$subscriptions = new Subscriptions();
        self::$subscriptions->register();

        add_filter('woocommerce_payment_gateways', static function (array $gateways) {
            return array_merge($gateways, [CardGateway::class, SepaGateway::class, PayByBankGateway::class]);
        });
        add_filter('plugin_action_links_' . plugin_basename(EASYTRANSAC_FILE), static function (array $links) {
            array_unshift($links, sprintf(
                '<a href="%s">%s</a>',
                esc_url(admin_url('admin.php?page=wc-settings&tab=checkout&section=' . Settings::CARD)),
                esc_html__('Settings', 'easytransac')
            ));

            return $links;
        });

        $endpoints = new Endpoints();
        foreach (array_keys(Settings::KEY_NAMES) as $gatewayId) {
            add_action('woocommerce_api_' . $gatewayId, [$endpoints, 'notification']);
        }
        add_action('woocommerce_api_easytransac_return', [$endpoints, 'customerReturn']);
        add_action('woocommerce_api_easytransac_cancel', [$endpoints, 'customerCancel']);

        add_action('woocommerce_blocks_payment_method_type_registration', static function ($registry) {
            foreach (array_keys(Settings::KEY_NAMES) as $gatewayId) {
                $registry->register(new Blocks\PaymentMethod($gatewayId));
            }
        });
    }

    public static function orderStore(): OrderStore
    {
        return new OrderStore(self::$subscriptions ?: new Subscriptions());
    }

    /**
     * @return string[]
     */
    public static function subscriptionFeatures(): array
    {
        return Subscriptions::active() ? ['subscriptions', 'subscription_cancellation', 'gateway_scheduled_payments'] : [];
    }

    public static function accountCurrency(): string
    {
        $currency = strtoupper(trim((string) Settings::general('account_currency', 'EUR')));

        return $currency !== '' ? $currency : 'EUR';
    }

    /**
     * URL to set in the EasyTransac application. Unchanged since version 3 so that existing
     * applications keep working.
     */
    public static function notificationUrl(string $gatewayId): string
    {
        return add_query_arg('wc-api', $gatewayId, home_url('/'));
    }

    public static function returnUrl(WC_Order $order): string
    {
        return add_query_arg(
            ['wc-api' => 'easytransac_return', 'order_id' => $order->get_id(), 'key' => $order->get_order_key()],
            home_url('/')
        );
    }

    public static function cancelUrl(WC_Order $order): string
    {
        return add_query_arg(
            ['wc-api' => 'easytransac_cancel', 'order_id' => $order->get_id(), 'key' => $order->get_order_key()],
            home_url('/')
        );
    }
}
