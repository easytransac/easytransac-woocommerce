<?php

defined('WP_UNINSTALL_PLUGIN') || exit;

// Order data (transaction ids, refunds) is kept: it is needed to refund or reconcile past orders.
foreach (['woocommerce_easytransac_settings', 'woocommerce_easytransac-sdd_settings', 'woocommerce_easytransac-paybybank_settings', 'easytransac_version',
    'woocommerce_easytransac-unified_settings', 'easytransac_v3_migrated'] as $option) {
    delete_option($option);
}
delete_metadata('user', 0, '_easytransac_client_id', '', true);
