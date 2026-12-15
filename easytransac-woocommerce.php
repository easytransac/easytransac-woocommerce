<?php
/**
 * Plugin Name: EasyTransac for WooCommerce
 * Plugin URI: https://www.easytransac.com
 * Description: Card (hosted page or Drop-in with Apple Pay and Google Pay), SEPA Direct Debit and Pay by Bank payments with EasyTransac.
 * Version: 4.0.0
 * Author: EasyTransac
 * Author URI: https://www.easytransac.com
 * Text Domain: easytransac
 * Domain Path: /languages
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 7.6
 * WC tested up to: 11.3
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

defined('ABSPATH') || exit;

define('EASYTRANSAC_VERSION', '4.0.0');
define('EASYTRANSAC_FILE', __FILE__);

if (version_compare(PHP_VERSION, '7.4', '<')) {
    return;
}

require_once __DIR__ . '/vendor/autoload.php';

add_action('before_woocommerce_init', static function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

add_action('plugins_loaded', static function () {
    if (class_exists('WooCommerce')) {
        \EasyTransac\WooCommerce\Plugin::boot();
    }
}, 11);

register_activation_hook(__FILE__, static function () {
    update_option('easytransac_version', '');
});
