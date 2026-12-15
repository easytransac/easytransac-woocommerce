<?php

namespace EasyTransac\WooCommerce;

use EasyTransac\Commerce\Api\Gateway as ApiGateway;
use EasyTransac\Commerce\Api\Settings as ApiSettings;
use EasyTransac\Commerce\Notification\NotificationReader;
use EasyTransac\Commerce\Support\Log;

/**
 * Settings shared by the three gateways. Connection settings live in the card gateway form,
 * each method keeps its own API key (one EasyTransac application per method).
 */
final class Settings
{
    public const CARD = 'easytransac';
    public const SEPA = 'easytransac-sdd';
    public const PAY_BY_BANK = 'easytransac-paybybank';

    public const KEY_NAMES = [self::CARD => 'card', self::SEPA => 'sepa', self::PAY_BY_BANK => 'paybybank'];

    public static function gatewayOption(string $gatewayId, string $key, $default = '')
    {
        $options = get_option('woocommerce_' . $gatewayId . '_settings', []);

        return is_array($options) && array_key_exists($key, $options) ? $options[$key] : $default;
    }

    public static function general(string $key, $default = '')
    {
        return self::gatewayOption(self::CARD, $key, $default);
    }

    public static function apiKey(string $gatewayId): string
    {
        return trim((string) self::gatewayOption($gatewayId, 'api_key'));
    }

    /**
     * @return array<string, string> Key name => API key, for every configured method
     */
    public static function apiKeys(): array
    {
        $keys = [];
        foreach (self::KEY_NAMES as $gatewayId => $name) {
            $keys[$name] = self::apiKey($gatewayId);
        }

        return $keys;
    }

    public static function api(): ApiSettings
    {
        $settings = new ApiSettings(
            (string) self::general('environment', ApiSettings::PRODUCTION),
            trim((string) self::general('ca_bundle')) ?: null
        );
        // Acceptance tests only: wp-config.php constants pointing to an API simulator.
        if (defined('EASYTRANSAC_API_URL')) {
            $settings->apiUrl = (string) EASYTRANSAC_API_URL;
            $settings->scriptBaseUrl = defined('EASYTRANSAC_SCRIPT_URL') ? (string) EASYTRANSAC_SCRIPT_URL : null;
        }

        return $settings;
    }

    public static function gateway(string $gatewayId): ApiGateway
    {
        return new ApiGateway(self::apiKey($gatewayId), self::api());
    }

    public static function gatewayForKeyName(string $name): ?ApiGateway
    {
        $gatewayId = array_search($name, self::KEY_NAMES, true);

        return $gatewayId === false ? null : self::gateway($gatewayId);
    }

    public static function reader(): NotificationReader
    {
        return new NotificationReader(self::apiKeys());
    }

    public static function orderPrefix(): string
    {
        return (string) self::general('order_prefix');
    }

    public static function trustProxy(): bool
    {
        return self::general('trust_proxy', 'no') === 'yes';
    }

    public static function log(): Log
    {
        $debug = self::general('debug', 'no') === 'yes';

        return new Log(static function (string $level, string $message) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->log($level, $message, ['source' => 'easytransac']);
            }
        }, $debug);
    }
}
