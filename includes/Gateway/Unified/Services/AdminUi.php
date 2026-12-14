<?php
namespace EasyTransacWoo\Gateway\Unified\Services;

use EasyTransacWoo\Settings\FormFields;
use EasyTransacWoo\Gateway\UtilsGateway;

/**
 * Génère l'interface d'administration (écran de réglages) pour la gateway unifiée.
 *
 * Responsabilités :
 *  - Préparer les champs de formulaire (via Settings\FormFields)
 *  - Rendre la page d’options (sections / onglets / tables)
 *
 * ⚠️ La logique métier et l’ordre d’affichage restent inchangés.
 *
 * @package   EasyTransacWoo
 * @subpackage Gateway\Unified\Services
 * @since     1.0.0
 */
class AdminUi
{
    /**
     * Initialise le tableau des form fields sur la gateway fournie.
     *
     * Construit les URLs de notification (card / SEPA / PBB) et délègue la
     * définition des champs aux classes de réglages existantes.
     *
     * @param \WC_Payment_Gateway $gateway Instance de la gateway cible (unifiée).
     *
     * @return void
     */
    public function init_form_fields($gateway): void
    {
        // Construit les endpoints de notifications pour chaque mode.
        $notif_card = add_query_arg('wc-api', 'easytransac',           UtilsGateway::urlPath());
        $notif_sepa = add_query_arg('wc-api', 'easytransac-sdd',       UtilsGateway::urlPath());
        $notif_pbb  = add_query_arg('wc-api', 'easytransac-paybybank', UtilsGateway::urlPath());

        // Compat : multi-modules vs module unique.
        if (method_exists(\EasyTransacWoo\Settings\FormFields::class, 'get_fields_gateway_multi')) {
            $gateway->form_fields = FormFields::get_fields_gateway_multi([
                'card' => $notif_card,
                'sepa' => $notif_sepa,
                'pbb'  => $notif_pbb,
            ]);
        } else {
            $gateway->form_fields = FormFields::get_fields_gateway($notif_card);
        }
    }

    /**
     * Rend le contenu HTML de la page d’options de la gateway.
     *
     * Structure :
     *  - Section "General settings" et "Payment modules"
     *  - Onglets par moyen de paiement (Card / SEPA / PBB)
     *  - Section "Advanced settings"
     *
     * Utilise les helpers de la gateway ($gateway->pickFields, generate_settings_html).
     *
     * @param \WC_Payment_Gateway $gateway Instance de la gateway à afficher.
     *
     * @return void
     */
    public function admin_options($gateway): void
    {
        // Titre + description fournis par la gateway (sécurisés).
        echo '<h2>' . esc_html($gateway->get_method_title()) . '</h2>';
        if (!empty($gateway->method_description)) {
            echo wpautop(wp_kses_post($gateway->method_description));
        }

        // Définition des sections et des clés correspondantes dans form_fields.
        $sections = [
            'global' => [
                'label' => __('General settings', 'easytransac_woocommerce'),
                'keys'  => ['enabled','title','description','order_pref','show_advanced_cc'],
            ],
            'visibility' => [
                'label' => __('Payment modules', 'easytransac_woocommerce'),
                'keys'  => ['title_sub','enable_card','enable_sepa','enable_pbb'],
            ],
            'card' => [
                'label' => __('Credit card', 'easytransac_woocommerce'),
                'keys'  => [
                    'label_card',
                    'title_card',
                    'api_key_card',
                    'card_integration',
                    'card_environment',
                    'apple_pay',
                    'google_pay',
                    'oneclick_card',
                    'title1_card',
                ],
            ],
            'sepa' => [
                'label' => __('SEPA Direct Debit', 'easytransac_woocommerce'),
                'keys'  => ['label_sepa','title_sepa','api_key_sepa','title1_sepa'],
            ],
            'pbb' => [
                'label' => __('Pay by Bank', 'easytransac_woocommerce'),
                'keys'  => ['label_pbb','title_pbb','api_key_pbb','title1_pbb'],
            ],
            'advanced' => [
                'label' => __('Advanced settings', 'easytransac_woocommerce'),
                'keys'  => ['title2','disable_stock','debug_mode'],
            ],
        ];

        // Sections générales (hors onglets).
        foreach (['global','visibility'] as $slug) {
            $s = $sections[$slug];
            $fields = $gateway->pickFields($s['keys']);
            if (!$fields) { continue; }

            echo '<div class="et-section et-' . esc_attr($slug) . '">';
            echo '<h3 class="et-section-title">' . esc_html($s['label']) . '</h3>';
            echo '<table class="form-table et-table">';
            // WooCommerce génère les lignes de formulaire à partir de $fields.
            $gateway->generate_settings_html($fields);
            echo '</table>';
            echo '</div>';
        }

        // État ON/OFF des modules (détermine l'état visuel des onglets).
        $on_card = 'yes' === $gateway->get_option('enable_card','yes');
        $on_sepa = 'yes' === $gateway->get_option('enable_sepa','yes');
        $on_pbb  = 'yes' === $gateway->get_option('enable_pbb','yes');

        // Navigation des onglets.
        echo '<div class="et-tabs-wrap">';
        echo '  <div class="et-tabnav" role="tablist">';
        echo '<button type="button" id="et-tabbtn-card" class="et-tab' . ($on_card ? ' is-active' : ' is-disabled') . '" data-tab="card" role="tab" aria-selected="true" aria-controls="et-tab-card">' . esc_html__('Credit card', 'easytransac_woocommerce') . '</button>';
        echo '<button type="button" id="et-tabbtn-sepa" class="et-tab' . ($on_sepa ? ' is-active' : ' is-disabled') . '" data-tab="sepa" role="tab" aria-controls="et-tab-sepa">' . esc_html__('SEPA Direct Debit', 'easytransac_woocommerce') . '</button>';
        echo '<button type="button" id="et-tabbtn-pbb" class="et-tab' . ($on_pbb ? ' is-active' : ' is-disabled') . '" data-tab="pbb" role="tab" aria-controls="et-tab-pbb">' . esc_html__('Pay by Bank', 'easytransac_woocommerce') . '</button>';
        echo '  </div>';

        echo '  <div class="et-tabpanels">';

        /**
         * Rend un panneau d’onglet (closure locale).
         *
         * @param string               $slug    Identifiant de section ('card'|'sepa'|'pbb').
         * @param array<string,mixed>  $sections Tableau des sections (défini ci-dessus).
         * @param \WC_Payment_Gateway  $gateway  Gateway à partir de laquelle on lit les champs.
         *
         * @return void
         */
        $render_panel = function ($slug) use ($sections, $gateway) {
            $s = $sections[$slug];
            $fields = $gateway->pickFields($s['keys']);
            if (!$fields) { return; }

            // L’onglet "card" est actif par défaut.
            $is_active = ($slug === 'card') ? ' is-active' : '';

            echo '<div id="et-tab-' . esc_attr($slug) . '" class="et-tabpanel' . $is_active . '" role="tabpanel" aria-labelledby="et-tabbtn-' . esc_attr($slug) . '">';
            echo '  <div class="et-card">';
            echo '    <header class="et-card__header"><h3 class="et-card__title">' . esc_html($s['label']) . '</h3></header>';
            echo '    <div class="et-card__body">';
            echo '      <table class="form-table et-table">';
            $gateway->generate_settings_html($fields);
            echo '      </table>';
            if ($slug === 'card') {
                echo '      <div class="notice notice-info inline et-dropin-wallets-notice" hidden>';
                echo '        <p>' . esc_html__(
                    'Apple Pay and Google Pay require production domain validation with Easytransac support. If a wallet is enabled but does not appear on checkout, check the domain validation as well as HTTPS and device/browser compatibility.',
                    'easytransac_woocommerce'
                ) . '</p>';
                echo '      </div>';
                echo '      <div class="notice notice-warning inline et-dropin-oneclick-warning" hidden>';
                echo '        <p>' . esc_html__(
                    'Saved cards are not available with Drop-in checkout. Use the EasyTransac hosted payment page integration to enable saved cards.',
                    'easytransac_woocommerce'
                ) . '</p>';
                echo '      </div>';
            }
            echo '    </div>';
            echo '  </div>';
            echo '</div>';
        };

        // Panneaux : carte / SEPA / PBB.
        $render_panel('card');
        $render_panel('sepa');
        $render_panel('pbb');

        echo '  </div>'; // .et-tabpanels
        echo '</div>';   // .et-tabs-wrap

        // Section avancée (en dehors des onglets).
        $fields = $gateway->pickFields($sections['advanced']['keys']);
        if ($fields) {
            echo '<div class="et-section et-advanced">';
            echo '<h3 class="et-section-title">' . esc_html($sections['advanced']['label']) . '</h3>';
            echo '<div class="et-card">';
            echo '  <div class="et-card__body">';
            echo '    <table class="form-table et-table">';
            $gateway->generate_settings_html($fields);
            echo '    </table>';
            echo '  </div>';
            echo '</div>';
            echo '</div>';
        }
    }
}
