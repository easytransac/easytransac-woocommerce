<?php

return [
    'enabled' => [
        'title'   => __( 'Enable', 'easytransac_woocommerce' ),
        'type'    => 'checkbox',
        'label'   => __( 'Enable the Easytransac module', 'easytransac_woocommerce' ),
        'default' => 'yes',
    ],

    // === Sub-methods visibility ===
    'enable_card' => [
        'title'   => __( 'Credit card', 'easytransac_woocommerce' ),
        'type'    => 'checkbox',
        'label'   => __( 'Enable credit card', 'easytransac_woocommerce' ),
        'default' => 'yes',
    ],
    'label_card' => [
        'title'   => __( 'Label', 'easytransac_woocommerce' ),
        'type'    => 'text',
        'default' => __( 'Credit card', 'easytransac_woocommerce' ),
        'class'   => 'cb_filde_data',
        'css'     => 'width: 100%;',
    ],
    'title_card' => [
        'title' => __( '', 'easytransac_woocommerce' ),
        'type'  => 'title',
        'class' => 'cb_filde_data',
    ],
    'api_key_card' => [
        'title'       => __( 'API Key', 'easytransac_woocommerce' ),
        'description' => sprintf(
            __( 'Your API key is available in your Easytransac back office: %1$s<br><strong>Notification URL:</strong> %2$s %3$s<br><em>%4$s</em>', 'easytransac_woocommerce' ),
            '<a target="_blank" href="https://www.easytransac.com/en/login/application/all">' . __( 'your application', 'easytransac_woocommerce' ) . '</a>',
            '<code id="et-url-card">' . esc_url( site_url( '/wc-api/easytransac' ) ) . '</code>',
            '<button type="button" class="button button-small et-copy" data-target="#et-url-card">' . __( 'Copier', 'easytransac_woocommerce' ) . '</button>',
            __( 'Copy and paste this URL into the “Webhook URL” field of your Application.', 'easytransac_woocommerce' )
        ),
        'type'        => 'text',
        'default'     => '',
        'desc_tip'    => false,
        'css'         => 'width: 100%;',
        'class'       => 'cb_filde_data',
    ],
    'card_integration' => [
        'title'       => __( 'Card integration', 'easytransac_woocommerce' ),
        'description' => __( 'Choose whether card payments use the Easytransac hosted payment page or the embedded Drop-in checkout.', 'easytransac_woocommerce' ),
        'type'        => 'select',
        'default'     => 'redirect',
        'desc_tip'    => true,
        'options'     => [
            'redirect' => __( 'Easytransac hosted payment page', 'easytransac_woocommerce' ),
            'dropin'   => __( 'Drop-in checkout', 'easytransac_woocommerce' ),
        ],
        'class'       => 'cb_filde_data',
        'css'         => 'width: 100%;',
    ],
    'card_environment' => [
        'title'       => __( 'Environment', 'easytransac_woocommerce' ),
        'description' => __( 'Choose the Easytransac environment used for Drop-in checkout sessions and scripts.', 'easytransac_woocommerce' ),
        'type'        => 'select',
        'default'     => 'production',
        'desc_tip'    => true,
        'options'     => [
            'production' => __( 'Production', 'easytransac_woocommerce' ),
            'sandbox'    => __( 'Sandbox', 'easytransac_woocommerce' ),
        ],
        'class'       => 'cb_filde_data et-dropin-only',
        'css'         => 'width: 100%;',
    ],
    'apple_pay' => [
        'title'       => __( 'Apple Pay', 'easytransac_woocommerce' ),
        'label'       => __( 'Enable Apple Pay in Drop-in checkout', 'easytransac_woocommerce' ),
        'description' => __( 'Apple Pay availability depends on Easytransac activation, HTTPS, compatible Apple devices/browsers, and production domain validation with Easytransac support.', 'easytransac_woocommerce' ),
        'type'        => 'checkbox',
        'default'     => 'no',
        'desc_tip'    => true,
        'class'       => 'cb_filde_data',
    ],
    'google_pay' => [
        'title'       => __( 'Google Pay', 'easytransac_woocommerce' ),
        'label'       => __( 'Enable Google Pay in Drop-in checkout', 'easytransac_woocommerce' ),
        'description' => __( 'Google Pay availability depends on Easytransac activation, HTTPS, compatible devices/browsers, and production domain validation with Easytransac support.', 'easytransac_woocommerce' ),
        'type'        => 'checkbox',
        'default'     => 'no',
        'desc_tip'    => true,
        'class'       => 'cb_filde_data',
    ],
    'oneclick_card' => [
        'title'       => __( 'One-click payments', 'easytransac_woocommerce' ),
        'label'       => __( 'Enable', 'easytransac_woocommerce' ),
        'description' => __( 'The card will be stored for future payments.', 'easytransac_woocommerce' ),
        'type'        => 'checkbox',
        'default'     => 'no',
        'desc_tip'    => true,
        'class'       => 'cb_filde_data',
    ],

    'enable_sepa' => [
        'title'   => __( 'SEPA Direct Debit', 'easytransac_woocommerce' ),
        'type'    => 'checkbox',
        'label'   => __( 'Enable SEPA Direct Debit', 'easytransac_woocommerce' ),
        'default' => 'yes',
    ],
    'label_sepa' => [
        'title'   => __( 'Label', 'easytransac_woocommerce' ),
        'type'    => 'text',
        'default' => __( 'SEPA Direct Debit', 'easytransac_woocommerce' ),
        'class'   => 'sepa_filde_data',
        'css'     => 'width: 100%;',
    ],
    'title_sepa' => [
        'title' => __( '', 'easytransac_woocommerce' ),
        'type'  => 'title',
        'class' => 'sepa_filde_data',
    ],
    'api_key_sepa' => [
        'title'       => __( 'API Key', 'easytransac_woocommerce' ),
        'description' => sprintf(
            __( 'Your API key is available in your Easytransac back office: %1$s<br><strong>Notification URL:</strong> %2$s %3$s<br><em>%4$s</em>', 'easytransac_woocommerce' ),
            '<a target="_blank" href="https://www.easytransac.com/en/login/application/all">' . __( 'your application', 'easytransac_woocommerce' ) . '</a>',
            '<code id="et-url-sdd">' . esc_url( site_url( '/wc-api/easytransac' ) ) . '</code>',
            '<button type="button" class="button button-small et-copy" data-target="#et-url-sdd">' . esc_html__( 'Copier', 'easytransac_woocommerce' ) . '</button>',
            __( 'Copy and paste this URL into the “Webhook URL” field of your Application.', 'easytransac_woocommerce' )
        ),
        'type'        => 'text',
        'default'     => '',
        'desc_tip'    => false,
        'css'         => 'width: 100%;',
        'class'       => 'sepa_filde_data',
    ],

    'enable_pbb' => [
        'title'   => __( 'Pay by Bank', 'easytransac_woocommerce' ),
        'type'    => 'checkbox',
        'label'   => __( 'Enable Pay by Bank', 'easytransac_woocommerce' ),
        'default' => 'yes',
    ],
    'label_pbb' => [
        'title'   => __( 'Label', 'easytransac_woocommerce' ),
        'type'    => 'text',
        'default' => __( 'Pay by Bank', 'easytransac_woocommerce' ),
        'class'   => 'pdd_filde_data',
        'css'     => 'width: 100%;',
    ],
    'title_pbb' => [
        'title' => __( '', 'easytransac_woocommerce' ),
        'type'  => 'title',
        'class' => 'pdd_filde_data',
    ],
    'api_key_pbb' => [
        'title'       => __( 'API Key', 'easytransac_woocommerce' ),
        'description' => sprintf(
            __( 'Your API key is available in your Easytransac back office: %1$s<br><strong>Notification URL:</strong> %2$s %3$s<br><em>%4$s</em>', 'easytransac_woocommerce' ),
            '<a target="_blank" href="https://www.easytransac.com/en/login/application/all">' . __( 'your application', 'easytransac_woocommerce' ) . '</a>',
            '<code id="et-url-pbb">' . esc_url( site_url( '/wc-api/easytransac' ) ) . '</code>',
            '<button type="button" class="button button-small et-copy" data-target="#et-url-pbb">' . esc_html__( 'Copier', 'easytransac_woocommerce' ) . '</button>',
            __( 'Copy and paste this URL into the “Webhook URL” field of your Application.', 'easytransac_woocommerce' )
        ),
        'type'        => 'text',
        'default'     => '',
        'desc_tip'    => false,
        'css'         => 'width: 100%;',
        'class'       => 'pdd_filde_data',
    ],

    // === Autres réglages globaux (toujours visibles) ===
    'disable_stock' => [
        'title'       => __( 'Do not reduce stock', 'easytransac_woocommerce' ),
        'type'        => 'checkbox',
        'description' => __( 'Orders paid via Easytransac do not reduce stock.', 'easytransac_woocommerce' ),
        'label'       => __( 'Disable', 'easytransac_woocommerce' ),
        'default'     => 'no',
        'desc_tip'    => true,
    ],
    'debug_mode' => [
        'title'       => __( 'Debug', 'easytransac_woocommerce' ),
        'description' => __( 'Logs are written to /wp-content/plugins/easytransac/logs.', 'easytransac_woocommerce' ),
        'type'        => 'checkbox',
        'label'       => __( 'Enable', 'easytransac_woocommerce' ),
        'default'     => 'no',
        'desc_tip'    => true,
    ],
    'notifemail' => [
        'title'       => __( 'Notification email', 'easytransac_woocommerce' ),
        'type'        => 'text',
        'description' => __( 'Comma-separated list of emails to alert for Credit Card when a notification references a missing order ID.', 'easytransac_woocommerce' ),
        'default'     => '',
        'desc_tip'    => true,
        'class'       => 'cb_filde_data',
        'css'         => 'width: 100%;',
    ],
];
