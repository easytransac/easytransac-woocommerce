<?php

defined('WP_UNINSTALL_PLUGIN') || exit;

// Order data (transaction ids, refunds) is kept: it is needed to refund or reconcile past orders.
foreach (['woocommerce_easytransac_settings', 'woocommerce_easytransac-sdd_settings', 'woocommerce_easytransac-paybybank_settings', 'easytransac_version'] as $option) {
    delete_option($option);
}
