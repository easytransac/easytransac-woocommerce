<?php

namespace EasyTransac\WooCommerce\Blocks;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use EasyTransac\WooCommerce\Gateway\CardGateway;
use EasyTransac\WooCommerce\Settings;

/**
 * Checkout block integration of one EasyTransac gateway.
 */
final class PaymentMethod extends AbstractPaymentMethodType
{
    /** @var \WC_Payment_Gateway|null */
    private $gateway;

    public function __construct(string $gatewayId)
    {
        $this->name = $gatewayId;
    }

    public function initialize()
    {
        $gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
        $this->gateway = $gateways[$this->name] ?? null;
        $this->settings = get_option('woocommerce_' . $this->name . '_settings', []);
    }

    public function is_active()
    {
        return $this->gateway !== null && $this->gateway->is_available();
    }

    public function get_payment_method_script_handles()
    {
        $handle = 'easytransac-blocks';
        if (!wp_script_is($handle, 'registered')) {
            wp_register_script(
                $handle,
                plugins_url('assets/js/blocks.js', EASYTRANSAC_FILE),
                ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n'],
                EASYTRANSAC_VERSION,
                true
            );
            wp_set_script_translations($handle, 'easytransac', plugin_dir_path(EASYTRANSAC_FILE) . 'languages');
        }

        return [$handle];
    }

    public function get_payment_method_data()
    {
        $data = [
            'title' => $this->gateway ? $this->gateway->get_title() : '',
            'description' => $this->gateway ? $this->gateway->get_description() : '',
            'icon' => $this->gateway ? (string) $this->gateway->icon : '',
            'supports' => $this->gateway ? array_values(array_filter($this->gateway->supports, [$this->gateway, 'supports'])) : [],
            'savedCards' => [],
        ];
        if ($this->gateway instanceof CardGateway && is_checkout()) {
            $data['savedCards'] = array_map(static function (array $card) {
                return [
                    'alias' => $card['alias'],
                    'label' => trim($card['type'] . ' ' . $card['number'] . ' ' . $card['month'] . '/' . $card['year']),
                ];
            }, $this->gateway->savedCards());
        }

        return $data;
    }
}
