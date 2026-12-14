<?php
namespace EasyTransacWoo\Gateway\Unified\Services;

/**
 * Class FrontAssets
 *
 * Gère l’enregistrement et le chargement des scripts et styles
 * nécessaires sur les pages frontales WooCommerce (checkout et paiement).
 *
 * @package EasyTransacWoo\Gateway\Unified\Services
 */
class FrontAssets
{
    /**
     * Enfile les scripts nécessaires sur la page de paiement (order-pay).
     *
     * Cette méthode vérifie si l'utilisateur se trouve sur la page de paiement WooCommerce
     * et ajoute le script JavaScript `easytransac.js` avec les métadonnées nécessaires
     * pour gérer les méthodes de paiement EasyTransac.
     *
     * @param \WC_Payment_Gateway $gateway Instance du module de paiement EasyTransac.
     *
     * @return void
     */
    public function enqueue_front_assets($gateway): void
    {
        if ( ! function_exists('is_checkout_pay_page') ) return;
        $on_checkout = function_exists('is_checkout') ? is_checkout() : false;
        $on_pay      = is_checkout_pay_page();

        if ( $on_pay ) {
            $choices = $gateway->getEnabledChoices(); // ['card'=>'Carte bancaire', ...]
            $meta    = [];

            foreach ($choices as $k => $label) {
                $meta[$k] = [
                    'icon' => esc_url( plugins_url("assets/icons/$k.png", EASYTRANSAC_MAIN_FILE) ),
                    'desc' => (
                        $k === 'card'
                            ? __('Pay by credit card', 'easytransac_woocommerce')
                            : ($k === 'sepa'
                                ? __('SEPA Direct Debit with electronic signature.', 'easytransac_woocommerce')
                                : __('Instant bank transfer via your banking app.', 'easytransac_woocommerce'))
                    ),
                ];
            }

            $data = [
                'method'        => 'easytransac-unified',
                'submethods'    => $choices,
                'meta'          => $meta,
                'description'   => $gateway->description ?: '',
                'oneclick'      => ('yes' === $gateway->get_option('oneclick_card', 'no')),
                'listcards_url' => add_query_arg(['wc-api' => 'easytransac', 'listcards' => 1], home_url('/')),
                'i18n'          => [
                    'saved'   => __('Saved cards', 'easytransac_woocommerce'),
                    'useNew'  => __('Use a new card', 'easytransac_woocommerce'),
                    'choose'  => __('Please choose a payment method.', 'easytransac_woocommerce'),
                ],
            ];

            wp_enqueue_script(
                'easytransac-orderpay',
                plugins_url('assets/js/easytransac.js', EASYTRANSAC_MAIN_FILE),
                ['jquery'],
                '1.0.0',
                true
            );

            wp_add_inline_script(
                'easytransac-orderpay',
                'window.ET_ORDERPAY = ' . wp_json_encode($data) . ';',
                'before'
            );
        }
    }

    /**
     * Enfile les scripts pour le mode "One-Click" sur la page de checkout.
     *
     * Si l'option "oneclick_card" est activée dans les paramètres du module,
     * le script `oneclick-unified.js` est chargé avec des traductions et
     * paramètres dynamiques injectés via `wp_localize_script`.
     *
     * @param \WC_Payment_Gateway $gateway Instance du module de paiement EasyTransac.
     *
     * @return void
     */
    public function enqueue_checkout_assets($gateway): void
    {
        if ( ! function_exists('is_checkout') || ! is_checkout() || is_order_received_page() ) {
            return;
        }

        if ( 'yes' === $gateway->get_option('oneclick_card', 'no') ) {
            wp_enqueue_script(
                'easytransac-oneclick-classic',
                plugins_url('assets/js/oneclick-unified.js', EASYTRANSAC_MAIN_FILE),
                ['jquery'],
                '1.1.6',
                true
            );

            wp_localize_script('easytransac-oneclick-classic', 'ET_ONECLICK', [
                'enabled' => true,
                'listUrl' => add_query_arg(['wc-api' => 'easytransac', 'listcards' => 1], home_url('/')),
                'i18n'    => [
                    'loading' => __('Loading…', 'easytransac_woocommerce'),
                    'saved'   => __('Saved cards', 'easytransac_woocommerce'),
                    'use'     => __('Use this card', 'easytransac_woocommerce'),
                    'new'     => __('Pay with a new card', 'easytransac_woocommerce'),
                ],
            ]);
        }
    }
}
