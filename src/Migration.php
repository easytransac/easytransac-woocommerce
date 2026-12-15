<?php

namespace EasyTransac\WooCommerce;

/**
 * Upgrade from version 3: settings of the former single "unified" form, cleanup of data that
 * version 3 could have filled with untrusted values.
 */
final class Migration
{
    private const LEGACY_SETTINGS = 'woocommerce_easytransac-unified_settings';

    public static function run(): void
    {
        $installed = (string) get_option('easytransac_version', '');
        if (version_compare($installed, EASYTRANSAC_VERSION, '>=')) {
            return;
        }
        if ($installed === '' || version_compare($installed, '4.0.0', '<')) {
            self::fromVersion3();
        }
        update_option('easytransac_version', EASYTRANSAC_VERSION);
    }

    private static function fromVersion3(): void
    {
        $legacy = get_option(self::LEGACY_SETTINGS);
        if (is_array($legacy) && !get_option('easytransac_v3_migrated')) {
            $yes = static function ($value): string {
                return $value === 'yes' || $value === true || $value === '1' ? 'yes' : 'no';
            };
            $old = static function (string $gatewayId, string $key) {
                $options = get_option('woocommerce_' . $gatewayId . '_settings', []);

                return is_array($options) ? ($options[$key] ?? '') : '';
            };
            // Version 3 offered a method only if the form was enabled as a whole and the method too.
            $master = $yes($legacy['enabled'] ?? 'no') === 'yes';
            $dropin = ($legacy['card_integration'] ?? 'redirect') === 'dropin';
            $wallets = [];
            if ($yes($legacy['apple_pay'] ?? 'no') === 'yes') {
                $wallets[] = 'applepay';
            }
            if ($yes($legacy['google_pay'] ?? 'no') === 'yes') {
                $wallets[] = 'googlepay';
            }

            update_option('woocommerce_' . Settings::CARD . '_settings', [
                'enabled' => $master && $yes($legacy['enable_card'] ?? 'yes') === 'yes' ? 'yes' : 'no',
                'title' => (string) (($legacy['title_card'] ?? '') ?: __('Credit card', 'easytransac')),
                'description' => '',
                'api_key' => trim((string) (($legacy['api_key_card'] ?? '') ?: $old(Settings::CARD, 'api_key'))),
                'integration' => $dropin ? 'dropin' : 'redirect',
                'wallets' => $wallets,
                'one_click' => $yes($legacy['oneclick_card'] ?? 'no'),
                // Version 3 only applied the environment to the Drop-in: the hosted page always used production.
                'environment' => $dropin && ($legacy['card_environment'] ?? '') === 'sandbox' ? 'sandbox' : 'production',
                'account_currency' => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'EUR',
                'order_prefix' => '',
                'trust_proxy' => 'no',
                'ca_bundle' => '',
                'debug' => $yes($legacy['debug_mode'] ?? 'no'),
            ]);
            foreach ([Settings::SEPA => 'sepa', Settings::PAY_BY_BANK => 'pbb'] as $gatewayId => $suffix) {
                update_option('woocommerce_' . $gatewayId . '_settings', [
                    'enabled' => $master && $yes($legacy['enable_' . $suffix] ?? 'yes') === 'yes' ? 'yes' : 'no',
                    'title' => (string) (($legacy['title_' . $suffix] ?? '') ?: $old($gatewayId, 'title')),
                    'description' => '',
                    'api_key' => trim((string) (($legacy['api_key_' . $suffix] ?? '') ?: $old($gatewayId, 'api_key'))),
                ]);
            }
            update_option('easytransac_v3_migrated', gmdate('c'), false);
        }

        // ClientIds saved by version 3 could come from another customer's email: saved cards start over.
        delete_metadata('user', 0, 'easytransac-clientid', '', true);

        $uploads = wp_upload_dir(null, false);
        $debugLog = trailingslashit((string) ($uploads['basedir'] ?? '')) . 'easytransac-dropin-debug.log';
        if (is_file($debugLog)) {
            wp_delete_file($debugLog);
        }

        // Version 3 replaced the WooCommerce unpaid orders cancellation by its own event.
        wp_clear_scheduled_hook('easytransac_cancel_unpaid_orders_event');
        $holdMinutes = (int) get_option('woocommerce_hold_stock_minutes', 0);
        if ($holdMinutes > 0 && !wp_next_scheduled('woocommerce_cancel_unpaid_orders')) {
            wp_schedule_single_event(time() + $holdMinutes * MINUTE_IN_SECONDS, 'woocommerce_cancel_unpaid_orders');
        }
    }
}
