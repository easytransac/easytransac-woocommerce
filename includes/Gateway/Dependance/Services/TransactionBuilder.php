<?php
namespace EasyTransacWoo\Gateway\Dependance\Services;

use EasyTransacWoo\Gateway\UtilsGateway;

/**
 * Construit une entité PaymentPageTransaction pour le SDK EasyTransac.
 *
 * Responsabilités :
 * - Recomposer les champs attendus par EasyTransac à partir d’une commande WooCommerce.
 * - Gérer les spécificités WooCommerce Subscriptions :
 *   - Abonnements à durée finie → MultiplePayments (paiements multiples).
 *   - Abonnements sans durée → Rebill (paiements récurrents).
 *   - Prise en compte du sign-up fee et d’une éventuelle réduction récurrente.
 * - Paramétrer la langue, l’URL de retour/annulation, l’IP client, etc.
 *
 * Notes :
 * - La logique est un clone 1:1 de la version originale : formats, validations et messages identiques.
 * - Les montants envoyés au SDK sont en centimes (x100).
 *
 * @package EasyTransacWoo
 */
class TransactionBuilder
{
    /**
     * Construit une transaction EasyTransac (identique à buildTransaction original).
     *
     * Règles principales :
     * - Si la commande contient un abonnement :
     *   - Si la longueur ($length) > 0 → MultiplePayments (no rebill).
     *   - Si $length = 0 → Rebill (paiement récurrent).
     *   - Périodes acceptées : day/week/month uniquement (sinon failure + notice).
     *   - Longueur max : 12 (sinon failure + notice).
     *   - Le sign-up fee est intégré selon que la TVA est applicable (présence d’un vat_number).
     * - Sinon (pas d’abonnement) → simple paiement one-shot (Amount = total commande).
     *
     * @param \WC_Order                            $order                     Commande WooCommerce.
     * @param int                                  $order_id                  ID de commande.
     * @param \EasyTransac\Entities\Customer|mixed $customer                  Client pour le SDK EasyTransac.
     * @param string                               $return_url                URL de retour (success/cancel).
     * @param string                               $cancel_url                URL d’annulation.
     * @param string                               $language                  Langue (ex. 'fr', 'en').
     * @param bool                                 $dsecure3                  3D Secure activé/désactivé.
     * @param string                               $operation_type            Type d’opération (ex. 'payment').
     * @param \WC_Product|\WC_Product_Subscription $product                   Produit d’abonnement lié.
     * @param string                               $product_subscription      Période ('day'|'week'|'month').
     * @param float                                $recurring_discount_amount Montant de la réduction récurrente.
     * @param callable                             $getRemoteIp               Callback pour récupérer l’IP client.
     *
     * @return \EasyTransac\Entities\PaymentPageTransaction|array
     *         L’entité transaction prête à être exécutée OU
     *         ['result' => 'failure'] après ajout d’un wc_add_notice() en cas de validation refusée.
     */
    public function build(
        $order, $order_id, $customer, string $return_url, string $cancel_url,
        string $language, bool $dsecure3, string $operation_type,
        $product, $product_subscription, float $recurring_discount_amount,
        callable $getRemoteIp
    ) {
        // --- Construction de base de la transaction ---
        $transaction = new \EasyTransac\Entities\PaymentPageTransaction();
        $transaction->setCustomer($customer)
            ->setOrderId($order_id)
            ->setReturnUrl($return_url)
            ->setCancelUrl($cancel_url)
            ->setSecure($dsecure3)
            ->setVersion(UtilsGateway::versionData())
            ->setLanguage($language)
            ->setOperationType($operation_type);

        // IP client si supportée par l’entity
        if (method_exists($transaction, 'setClientIp')) {
            $transaction->setClientIp($getRemoteIp());
        }

        // --- Cas WooCommerce Subscriptions ---
        if (function_exists('wcs_order_contains_subscription') && wcs_order_contains_subscription($order)) {

            // Détermine si un numéro de TVA est présent sur la commande (impacte TTC/HT)
            $has_vat_number = false;
            try {
                $vn = get_post_meta($order->get_id(), 'vat_number', true);
                $has_vat_number = ! empty($vn);
            } catch (\Exception $e) {
                // Historique : log silencieux via error_log
                error_log('Easytransac vat_number exception: ' . $e->getMessage());
            }

            // Prix récurrent (avec/sans TVA selon vat_number)
            $product_price = $has_vat_number
                ? wc_get_price_excluding_tax($product)
                : wc_get_price_including_tax($product);

            // Sign-up fee (idem TVA)
            $signup_fee = $has_vat_number
                ? wc_get_price_excluding_tax($product, ['price' => \WC_Subscriptions_Product::get_sign_up_fee($product)])
                : wc_get_price_including_tax($product, ['price' => \WC_Subscriptions_Product::get_sign_up_fee($product)]);

            // Longueur d’abonnement (0 = indéfinie)
            $length = \WC_Subscriptions_Product::get_length($product);

            if ($length > 0) {
                // Abonnement à durée finie → MultiplePayments
                if (! in_array($product_subscription, ['day','week','month'], true)) {
                    /* translators: EasyTransac accepted billing periods */
                    return $this->failWithNotice(__('Easytransac only accepts billing periods of months, weeks or days.', 't_woocommerce'));
                }
                if ($length > 12) {
                    /* translators: EasyTransac max length for billing periods */
                    return $this->failWithNotice(__('Billing periods over 12 times are not supported by Easytransac.', 'easytransac_woocommerce'));
                }

                $transaction->setRebill('no')
                    ->setMultiplePayments('yes')
                    // Montant = (prix récurrent - remise) * length + signup (tous en centimes)
                    ->setAmount(100 * ($product_price - $recurring_discount_amount) * $length + (100 * $signup_fee))
                    ->setMultiplePaymentsRepeat($length);

            } else {
                // Abonnement sans durée → Rebill
                $transaction->setRebill('yes')
                    ->setAmount(100 * ($product_price - $recurring_discount_amount));

                // Premier paiement + signup_fee éventuel en acompte (down payment)
                if (\WC_Subscriptions_Product::get_sign_up_fee($product) > 0) {
                    $transaction->setDownPayment(100 * ($product_price - $recurring_discount_amount + $signup_fee));
                }
            }

            // Périodicité
            switch ($product_subscription) {
                case 'day':   $transaction->setRecurrence('daily');  break;
                case 'week':  $transaction->setRecurrence('weekly'); break;
                case 'month': $transaction->setRecurrence('monthly');break;
                default:
                    // Validation stricte (message identique à l’original)
                    /* translators: EasyTransac accepted billing periods */
                    return $this->failWithNotice(__('Easytransac only accepts billing periods of months, weeks or days.', 'easytransac_woocommerce'));
            }

            // Description optionnelle si réduction récurrente
            if (! empty($recurring_discount_amount)) {
                $transaction->setDescription(sprintf(
                    /* translators: 1: order id, 2: recurring discount amount */
                    __('Order %1$d - Recurring discount: %2$s', 'easytransac_woocommerce'),
                    $order_id,
                    wc_price($recurring_discount_amount)
                ));
            }

        } else {
            // --- Commande sans abonnement : one-shot ---
            $transaction->setAmount(100 * $order->get_total());
        }

        return $transaction;
    }

    /**
     * Ajoute une notice WooCommerce et renvoie un résultat d’échec
     * (comportement aligné sur l’implémentation d’origine).
     *
     * @param string $message Message d’erreur affiché au client (déjà i18n).
     * @return array          ['result' => 'failure']
     */
    private function failWithNotice(string $message)
    {
        /* translators: prefix before a payment failure message shown to the customer */
        wc_add_notice(sprintf(__('Payment failed: %s', 'easytransac_woocommerce'), $message), 'error');
        return ['result' => 'failure'];
    }
}
