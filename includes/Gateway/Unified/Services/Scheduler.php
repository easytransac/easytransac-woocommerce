<?php
namespace EasyTransacWoo\Gateway\Unified\Services;

/**
 * Class Scheduler
 *
 * Gère la planification et l'annulation automatique des commandes non payées
 * dans WooCommerce, en adaptant le comportement du cron interne pour
 * les besoins spécifiques d’EasyTransac.
 *
 * @package EasyTransacWoo\Gateway\Unified\Services
 */
class Scheduler
{
    /** @var string Nom de l’événement par défaut de WooCommerce pour annuler les commandes non payées. */
    private const EVENT_WC_CANCEL = 'woocommerce_cancel_unpaid_orders';

    /** @var string Nom de l’événement personnalisé EasyTransac pour annuler les commandes non payées. */
    private const EVENT_ET_CANCEL = 'easytransac_cancel_unpaid_orders_event';

    /** @var string Nom de l’option WooCommerce définissant la durée de maintien du stock (en minutes). */
    private const OPTION_HOLD_STOCK = 'woocommerce_hold_stock_minutes';

    /**
     * Configure la planification de l’annulation automatique des commandes non payées.
     *
     * Cette méthode désactive le cron par défaut de WooCommerce pour éviter les conflits
     * et crée un événement planifié personnalisé (`easytransac_cancel_unpaid_orders_event`)
     * si le mode "désactivation du stock" n’est pas activé dans les réglages du module.
     *
     * @param \WC_Payment_Gateway $gateway Instance du module de paiement EasyTransac.
     *
     * @return void
     */
    public function setupCancelUnpaidScheduling($gateway): void
    {
        if ($gateway->get_option('disable_stock') != 'yes') {
            // Désactive le cron WooCommerce par défaut
            wp_clear_scheduled_hook(self::EVENT_WC_CANCEL);

            // Planifie un événement EasyTransac personnalisé si non déjà prévu
            if (false === wp_next_scheduled(self::EVENT_ET_CANCEL)) {
                $delta = $this->computeCancelDeltaSeconds();
                wp_schedule_single_event(time() + $delta, self::EVENT_ET_CANCEL);
            }
        } elseif (false !== wp_next_scheduled(self::EVENT_ET_CANCEL)) {
            // Supprime tout événement planifié EasyTransac si désactivé
            wp_clear_scheduled_hook(self::EVENT_ET_CANCEL);
        }
    }

    /**
     * Calcule le délai avant l’annulation automatique des commandes non payées.
     *
     * Le délai est basé sur la durée de maintien du stock définie dans WooCommerce
     * (`woocommerce_hold_stock_minutes`) et le filtre
     * `woocommerce_cancel_unpaid_orders_interval_minutes`.
     * Une marge de sécurité de 30 secondes est soustraite pour garantir une exécution anticipée.
     *
     * @return int Délai en secondes avant l’exécution de l’événement d’annulation.
     */
    public function computeCancelDeltaSeconds(): int
    {
        $held_duration = get_option(self::OPTION_HOLD_STOCK);

        $cancel_unpaid_interval = apply_filters(
            'woocommerce_cancel_unpaid_orders_interval_minutes',
            absint($held_duration)
        );

        $delta = (absint($cancel_unpaid_interval) * 60) - 30;

        if ($delta < 30) {
            $delta = 60;
        }

        return $delta;
    }
}
