<?php

namespace EasyTransacWoo\Settings;

/**
 * Classe utilitaire pour charger les champs de configuration
 * des passerelles EasyTransac (CB et SEPA) dans l’interface WooCommerce.
 */
class FormFields
{
    public static function get_fields_gateway($notif_url)
    {
        return require __DIR__ . '/form-fields-gateway.php';
    }
}
