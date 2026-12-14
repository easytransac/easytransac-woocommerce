<?php
namespace EasyTransacWoo\Gateway\Dependance;

use EasyTransacWoo\CommonTrait;
use EasyTransacWoo\Gateway\UtilsGateway;
use EasyTransacWoo\Gateway\Dependance\Traits\OptionsLoggerTrait;
use EasyTransacWoo\Gateway\Dependance\Builders\CustomerBuilder;
use EasyTransacWoo\Gateway\Dependance\Services\RequestExecutor;
use EasyTransacWoo\Gateway\Dependance\Services\TransactionBuilder;
use EasyTransacWoo\Gateway\Dependance\Services\OneClickService;
use EasyTransacWoo\Gateway\Dependance\Services\PayByBankService;
use EasyTransacWoo\Gateway\Dependance\Services\SubscriptionService;
use EasyTransacWoo\Gateway\Dependance\Services\RefundService;
use EasyTransacWoo\Gateway\Dependance\Callbacks\NotificationHandler;

/**
 * Classe passerelle “façade” EasyTransac.
 *
 * Cette gateway conserve les mêmes méthodes publiques que l’implémentation
 * historique et délègue la logique métier aux services spécialisés :
 *  - Construction/Exécution des requêtes
 *  - One-Click (alias)
 *  - Pay By Bank
 *  - Abonnements / Notifications
 *  - Remboursements
 *
 * ⚠️ Objectif : **ne pas changer la logique**, uniquement améliorer la structure et la lisibilité.
 *
 * @package   EasyTransacWoo
 * @subpackage Gateway\Dependance
 *
 * @since     1.0.0
 */
class DependanceGateway extends \WC_Payment_Gateway
{
    use CommonTrait;
    use OptionsLoggerTrait;

    /**
     * Identifiant technique de la gateway (slug WooCommerce).
     *
     * @var string
     */
    protected $gateway_id = 'easytransac';

    /**
     * Service d'exécution de requêtes bas niveau (SDK EasyTransac).
     *
     * @var RequestExecutor
     */
    private RequestExecutor $executor;

    /**
     * Constructeur de transactions (paiement / débit / SDD).
     *
     * @var TransactionBuilder
     */
    private TransactionBuilder $txBuilder;

    /**
     * Service One-Click (alias de carte enregistrée).
     *
     * @var OneClickService
     */
    private OneClickService $oneclick;

    /**
     * Service Pay By Bank.
     *
     * @var PayByBankService
     */
    private PayByBankService $pbb;

    /**
     * Service d'abonnements (annulations, synchro, etc.).
     *
     * @var SubscriptionService
     */
    private SubscriptionService $subs;

    /**
     * Service de remboursement.
     *
     * @var RefundService
     */
    private RefundService $refunds;

    /**
     * Gestionnaire de notifications (callbacks EasyTransac).
     *
     * @var NotificationHandler
     */
    private NotificationHandler $notifier;

    /**
     * Constructeur.
     *
     * Instancie l'ensemble des services utilisés par la façade et
     * “bind” les méthodes nécessaires au service One-Click pour
     * réutiliser la logique privée de la gateway.
     *
     * @param string $gateway_id Identifiant de la gateway (par défaut 'easytransac').
     */
    public function __construct(string $gateway_id = 'easytransac')
    {
        $this->gateway_id = $gateway_id;

        // Instanciation des services
        $this->executor   = new RequestExecutor();
        $this->txBuilder  = new TransactionBuilder();
        $this->oneclick   = $this->bindOneClickService(new OneClickService());
        $this->pbb        = new PayByBankService($this->executor);
        $this->subs       = new SubscriptionService();
        $this->refunds    = new RefundService();
        $this->notifier   = new NotificationHandler($this->subs);
    }

    /**
     * Processeur principal de paiement (équivalent de processPaymentByOperationType historique).
     *
     * Étapes (inchangées) :
     * - Validation de la commande
     * - Initialisation du logger
     * - Construction du client et détection One-Click
     * - Règles de cohérence pour les abonnements
     * - Délégation PayByBank / One-Click / Paiement standard
     * - Exécution de la requête et redirection Payment Page
     *
     * @param int|string $order_id       ID de commande WooCommerce.
     * @param string     $operation_type Type d’opération ('payment'|'debit'|'sdd'|'paybybank').
     *
     * @return array{
     *   result: 'success'|'failure',
     *   redirect?: string
     * } Tableau de résultat attendu par WooCommerce.
     */
    public function processPaymentByOperationType($order_id, $operation_type = 'payment')
    {
        $order = wc_get_order($order_id);
        if (!$this->checkOrderExists($order)) { return ['result' => 'failure']; }

        $this->initLogger($this->getOption('debug_mode'));

        // Adresse / client
        $address  = $order->get_address();
        $country  = isset($address['country']) ? $this->iso2to3($address['country']) : 'FRA';
        $customer = CustomerBuilder::build($order, $address, $country, fn($p) => $this->cleanPhone($p));
        
        // Remise récurrente
        $recurring_discount_amount = $this->getRecurringDiscountAmount($order);

        // Détection One-Click (inchangé)
        $pm              = isset($_POST['payment_method_data']) ? (array) $_POST['payment_method_data'] : [];
        $alias_blocks    = isset($pm['oneclick_alias']) ? trim(wp_unslash($pm['oneclick_alias'])) : '';
        $is_oc_blocks    = !empty($pm['is_oneclick']) && !empty($alias_blocks);

        $alias_classic   = isset($_POST['oneclick_alias']) ? trim(wp_unslash($_POST['oneclick_alias'])) : '';
        $is_oc_classic   = !empty($_POST['is_oneclick']) && !empty($_POST['oneclick_alias']);

        $oneclick_allowed = (!function_exists('wcs_order_contains_subscription') || !wcs_order_contains_subscription($order));
        $is_oneclick      = ($is_oc_blocks || $is_oc_classic) && $oneclick_allowed;

        // Normalise la source d’alias lorsque l'UI “blocks” est utilisée
        if ($is_oc_blocks && empty($alias_classic)) {
            $_POST['oneclick_alias'] = $alias_blocks;
        }

        // Comptage abonnements / validations (strictement identiques)
        $total_subscription        = 0;
        $subscriptions_counter     = 0;
        $subscription_line_items   = 0;
        $subscription_qty_gt1      = false;
        $normal_item_counter       = 0;

        $product              = null;
        $product_subscription = null;

        foreach ($order->get_items() as $item_id => $item_data) {
            $product = $item_data->get_product();
            if (!$product) { continue; }

            $product_type  = $product->get_type();
            $item_quantity = (int) $item_data->get_quantity();
            $item_total    = $item_data->get_total();

            if ($product_type === 'subscription') {
                $total_subscription        += $item_total;
                $product_subscription       = \WC_Subscriptions_Product::get_period($product);
                $subscriptions_counter     += $item_quantity;
                $subscription_line_items++;

                if ($item_quantity > 1) { $subscription_qty_gt1 = true; }

                if (\WC_Subscriptions_Product::get_trial_length($product) > 0) {
                    return $this->failWithNotice(__('free trial not handled', 'easytransac_woocommerce'));
                }
            } else {
                $normal_item_counter++;
            }
        }

        if ($subscriptions_counter > 0) {
            if ($normal_item_counter > 0) {
                return $this->failWithNotice(__('Subscriptions must be purchased on their own, without any other items.', 'easytransac_woocommerce'));
            }
            if ($subscription_line_items > 1) {
                return $this->failWithNotice(__('Only one subscription can be purchased per order.', 'easytransac_woocommerce'));
            }
            if ($subscription_qty_gt1 || $subscriptions_counter > 1) {
                return $this->failWithNotice(__('The quantity of a subscription must be equal to 1.', 'easytransac_woocommerce'));
            }
        }

        $api_key  = $this->getOption('api_key');
        $dsecure3 = true;
        \EasyTransac\Core\Services::getInstance()->provideAPIKey($api_key);

        UtilsGateway::logger()->write('OPERATION TYPE : ' . print_r($operation_type, true));

        // ---------- CHANGEMENT #1 : ReturnUrl avec order_id + order_key ----------
        $order_obj  = ($order instanceof \WC_Order) ? $order : wc_get_order($order_id);
        $order_id_i = $order_obj ? $order_obj->get_id() : (int) $order_id;
        $order_key  = $order_obj ? $order_obj->get_order_key() : '';

        $return_url = add_query_arg(
            [
                'wc-api'    => 'easytransac',
                'order_id'  => $order_id_i,
                'order_key' => $order_key,
            ],
            UtilsGateway::urlPath()
        );
        // ------------------------------------------------------------------------

        // Cancel URL : OK tel que (tu peux garder get_cancel_order_url)
        $cancel_url = ($order instanceof \WC_Order) ? $order->get_cancel_order_url() : wc_get_cart_url();

        $language   = get_locale() === 'fr_FR' ? 'FRE' : 'ENG';
        $client_ip  = $this->getRemoteIp();

        UtilsGateway::logger()->write('RETURN URL : ' . print_r($return_url, true));
        UtilsGateway::logger()->write('CLIENT IP  : ' . $client_ip);
        UtilsGateway::logger()->write('ONECLICK?  : ' . ($is_oneclick ? 'yes' : 'no') . ' | alias=' . (!empty($_POST['oneclick_alias']) ? $_POST['oneclick_alias'] : ''));

        // Délégation One-Click
        if ($is_oneclick) {
            return $this->oneclick->handle($order, $order_id);
        }

        // PBB indisponible sur abonnement
        if ($operation_type === 'paybybank' && $this->orderHasSubscription($order)) {
            wc_add_notice(__('Pay by Bank is not available for subscriptions. Please choose Card or SEPA.', 'easytransac_woocommerce'), 'error');
            return [ 'result' => 'failure', 'redirect' => wc_get_checkout_url() ];
        }

        // Délégation Pay By Bank
        if ($operation_type === 'paybybank') {
            return $this->pbb->process($this, $order, $customer);
        }

        // Paiement / Débit / SDD
        $op = ($operation_type === 'debit' || $operation_type === 'sdd') ? 'debit' : 'payment';
        UtilsGateway::logger()->write('BILLING OPERATION TYPE : ' . print_r($operation_type, true));

        // Construction de la transaction (builder dédié)
        $transaction = $this->txBuilder->build(
            $order, $order_id, $customer, $return_url, $cancel_url, $language, $dsecure3, $op,
            $product, $product_subscription, $recurring_discount_amount,
            fn() => $this->getRemoteIp()
        );

        if (is_array($transaction)) {
            // En cas d'échec, le builder renvoie déjà un tableau "failure"
            return $transaction;
        }

        // Si le One-Click est activé pour la carte et que l'utilisateur est connecté,
        // on demande explicitement à EasyTransac d'enregistrer la carte du 1er paiement.
        if (
            $operation_type === 'payment'
            && method_exists($transaction, 'setSaveCard')
            && 'yes' === $this->getOption('oneclick_card', 'no')
            && is_user_logged_in()
        ) {
            $transaction->setSaveCard(true);
            UtilsGateway::logger()->write('SaveCard enabled for order #' . $order_id);
        }

        // Enrichit avec IP/UA si l'entité les expose
        if (method_exists($transaction, 'setClientIp')) {
            $transaction->setClientIp($client_ip);
        }
        if (method_exists($transaction, 'setUserAgent') && !empty($_SERVER['HTTP_USER_AGENT'])) {
            $transaction->setUserAgent($_SERVER['HTTP_USER_AGENT']);
        }

        try {
            $request  = new \EasyTransac\Requests\PaymentPage();
            $response = $request->execute($transaction);
        } catch (\Exception $exc) {
            UtilsGateway::logger()->write('Payment Exception: ' . $exc->getMessage());
        }

        // Mémorise l'order_id en session (compatibilité WC)
        if (function_exists('WC') && WC()->session) {
            WC()->session->set('easytransac_order_id', $order_id);
        } else {
            $_SESSION['easytransac_order_id'] = $order_id;
        }

        // Contrôle de la réponse
        if (empty($response) || !$response->isSuccess()) {
            if (isset($response)) {
                UtilsGateway::logger()->write('Payment error: ' . $response->getErrorCode() . ' - ' . $response->getErrorMessage());
                wc_add_notice(__('Payment error:', 'easytransac_woocommerce') . ' ' . $response->getErrorMessage(), 'error');
            } else {
                wc_add_notice(__('Payment error: unknown response', 'easytransac_woocommerce'), 'error');
            }
            return ['result' => 'failure'];
        }

        // ---------- CHANGEMENT #2 : Sauvegarder le RequestId pour le callback “page” ----------
        try {
            $content    = $response->getContent();
            $request_id = (method_exists($content, 'getRequestId')) ? (string) $content->getRequestId() : '';
            if ($request_id !== '') {
                update_post_meta($order_id, 'ET_RequestId', $request_id);
                // Index temporaire (pratique pour lookup direct par RequestId)
                set_transient('et_req_' . $request_id, (int) $order_id, 2 * HOUR_IN_SECONDS);
                UtilsGateway::logger()->write('Stored ET_RequestId=' . $request_id . ' for order #' . $order_id);
            }
        } catch (\Throwable $e) {
            UtilsGateway::logger()->write('Unable to store RequestId: ' . $e->getMessage());
        }
        // --------------------------------------------------------------------------------------

        // Gestion du stock (optionnel)
        if ($this->getOption('disable_stock') === 'no') {
            if (function_exists('wc_reduce_stock_levels')) {
                wc_reduce_stock_levels($order);
            } else {
                $order->reduce_order_stock();
            }
        }

        // Redirection vers la Payment Page EasyTransac
        $redirect = $response->getContent()->getPageUrl();
        UtilsGateway::logger()->write('Redirecting to Payment Page: ' . $redirect);

        return ['result' => 'success', 'redirect' => $redirect];
    }


    /**
     * Point d'entrée des callbacks (notifications serveur-à-serveur).
     *
     * Délègue intégralement au NotificationHandler pour préserver la logique historique.
     *
     * @return void
     */
    public function checkCallbackResponse(): void
    {
        $this->notifier->checkCallbackResponse($this);
    }

    /**
     * Traite les réponses synchrones (retour navigateur).
     *
     * @param object $received_data Objet de réponse (SDK EasyTransac).
     *
     * @return void
     */
    public function processResponse($received_data): void
    {
        $this->initLogger();

        if (!is_object($received_data) || !method_exists($received_data, 'getOrderId')) {
            UtilsGateway::logger()->write('processResponse: invalid received_data');
            return;
        }

        $order_id = (int) $received_data->getOrderId();
        $order    = wc_get_order($order_id);

        if (!$order instanceof \WC_Order) {
            UtilsGateway::logger()->write('processResponse: order not found for order_id=' . $order_id);
            return;
        }

        $status  = method_exists($received_data, 'getStatus') ? (string) $received_data->getStatus() : '';
        $message = method_exists($received_data, 'getMessage') ? (string) $received_data->getMessage() : '';
        $tid     = method_exists($received_data, 'getTid') ? (string) $received_data->getTid() : '';

        UtilsGateway::logger()->write(
            'processResponse order_id=' . $order_id .
            ' status=' . $status .
            ' tid=' . $tid .
            ' message=' . $message
        );

        // Persiste le TID sur la commande si présent
        if (!empty($tid)) {
            if (empty($order->get_meta('ET_Tid', true))) {
                $order->update_meta_data('ET_Tid', $tid);
            }

            if (method_exists($order, 'get_transaction_id') && empty($order->get_transaction_id())) {
                if (method_exists($order, 'set_transaction_id')) {
                    $order->set_transaction_id($tid);
                }
            }

            $order->save();
        }

        switch ($status) {
            case 'failed':
                $order->update_status(
                    'failed',
                    !empty($message) ? $message : __('Easytransac payment failed.', 'easytransac_woocommerce')
                );
                break;

            case 'authorized':
            case 'captured':
				if (method_exists($received_data, 'getClient') && $received_data->getClient()) {
				    $user_id = $order->get_user_id();
				    if ($user_id) {
				        update_user_meta($user_id, 'easytransac-clientid', $received_data->getClient()->getId());
				    }
				}
                $order->payment_complete(!empty($tid) ? $tid : '');
                if (isset(WC()->cart)) {
                    WC()->cart->empty_cart();
                }
                break;

            case 'pending':
                UtilsGateway::logger()->write('processResponse: pending status for order_id=' . $order_id);
                break;

            case 'refunded':
                $total          = (float) $order->get_total();
                $total_refunded = (float) $order->get_total_refunded();

                UtilsGateway::logger()->write(
                    'processResponse refunded order_id=' . $order_id .
                    ' total=' . $total .
                    ' total_refunded=' . $total_refunded
                );

                if ($total_refunded > 0 && $total_refunded < $total) {
                    $order->add_order_note(
                        !empty($message)
                            ? sprintf(
                                __('Easytransac refund notification received (partial refund). Message: %s', 'easytransac_woocommerce'),
                                $message
                            )
                            : __('Easytransac refund notification received (partial refund).', 'easytransac_woocommerce')
                    );
                } else {
                    $order->update_status(
                        'refunded',
                        !empty($message) ? $message : __('Easytransac full refund confirmed.', 'easytransac_woocommerce')
                    );
                }
                break;

            default:
                UtilsGateway::logger()->write(
                    'processResponse: unhandled status=' . $status . ' for order_id=' . $order_id
                );
                break;
        }

        $order->save();
    }


    /**
     * Traite un remboursement WooCommerce via EasyTransac.
     *
     * @param int|string   $order_id ID de la commande à rembourser.
     * @param float|null   $amount   Montant du remboursement (null = total).
     * @param string       $reason   Raison affichée dans l'historique.
     *
     * @return bool True si le remboursement a été déclenché, False sinon.
     */
    public function processRefund($order_id, $amount = null, $reason = '')
    {
        return $this->refunds->process((int) $order_id, $amount, $reason);
    }

    /**
     * Demande d'annulation côté EasyTransac par TID (utile en cas de désabonnement).
     *
     * @param string         $easytransac_tid TID EasyTransac (transaction d'origine).
     * @param \WC_Order|null $context_order   Contexte éventuel (facultatif).
     *
     * @return void
     */
    public function easytransacCancelByTid(string $easytransac_tid, ?\WC_Order $context_order = null): void
    {
        $this->subs->easytransacCancelByTid($easytransac_tid, $context_order);
    }

    /**
     * Callback exécuté lorsqu'un abonnement est annulé côté EasyTransac.
     *
     * @param \WC_Subscription $subscription Abonnement concerné.
     *
     * @return void
     */
    public function easytransacSubscriptionCancelled($subscription): void
    {
        $this->subs->easytransacSubscriptionCancelled($subscription);
    }

    /* -------------------------------------------------------------------------
     * Helpers (inchangés)
     * ---------------------------------------------------------------------- */

    /**
     * Vérifie l'existence d'une commande et affiche un message d'erreur si besoin.
     *
     * @param mixed $order Instance de \WC_Order ou falsy si introuvable.
     *
     * @return bool True si la commande est valide, False sinon.
     */
    private function checkOrderExists($order): bool
    {
        if (!$order) {
            wc_add_notice(__('Payment failed: ', 'easytransac_woocommerce') . 'Order does not exist or could not be retrieved', 'error');
            return false;
        }
        return true;
    }

    /**
     * Calcule le montant de remise récurrente à réappliquer (coupons *recurring_*).
     *
     * @param \WC_Order $order Commande courante.
     *
     * @return float Montant total de remise récurrente (incluant taxes).
     */
    private function getRecurringDiscountAmount($order): float
    {
        $discount_type = null; $recurring_discount_amount = 0;
        try {
            foreach ($order->get_coupon_codes() as $coupon_code) {
                $coupon_post_obj = get_page_by_title($coupon_code, OBJECT, 'shop_coupon');
                if ($coupon_post_obj) {
                    $coupon_id = $coupon_post_obj->ID;
                    $coupon    = new \WC_Coupon($coupon_id);
                    $discount_type = $coupon->get_discount_type();
                }
            }
            if (in_array($discount_type, ['recurring_percent', 'recurring_fee'], true)) {
                $recurring_discount_amount = $order->get_discount_total() + $order->get_discount_tax();
            }
        } catch (\Exception $e) { error_log('Easytransac discount exception: ' . $e->getMessage()); }
        return $recurring_discount_amount;
    }

    /**
     * Détermine si la commande contient un abonnement (extension Woo Subscriptions).
     *
     * @param \WC_Order $order
     *
     * @return bool True si la commande contient un abonnement.
     */
    private function orderHasSubscription($order): bool
    {
        return function_exists('wcs_order_contains_subscription') && wcs_order_contains_subscription($order);
    }

    /**
     * Ajoute une notice d'erreur WooCommerce et renvoie la structure d'échec.
     *
     * @param string $message Message d'erreur (déjà traduit).
     *
     * @return array{result:'failure'}
     */
    private function failWithNotice($message)
    {
        wc_add_notice(__('Payment failed: ', 'easytransac_woocommerce') . $message, 'error');
        return ['result' => 'failure'];
    }

    /**
     * “Bind” des méthodes privées exigées par OneClickService afin de réutiliser
     * la logique de la gateway sans couplage fort et sans dupliquer le code.
     *
     * Concrètement, on expose dynamiquement certaines méthodes privées à l’instance
     * du service One-Click (getClientId, processResponse, get_return_url).
     *
     * @internal Utilise des closures liées et la réflexion – à conserver tel quel.
     *
     * @param OneClickService $svc Instance à configurer.
     *
     * @return OneClickService La même instance avec les méthodes “bindées”.
     */
    private function bindOneClickService(OneClickService $svc): OneClickService
    {
        foreach (['getClientId','processResponse','get_return_url'] as $m) {
            $impl = \Closure::bind(fn(...$args) => $this->$m(...$args), $this, $this);
            // @phpstan-ignore-next-line
            $ref  = new \ReflectionClass($svc);
            $prop = $ref->getMethod($m);
            $prop->setAccessible(true);
            // inject via runtime class aliasing (simple): on override par composition
            $svc->{$m} = $impl->bindTo($svc, $svc);
        }
        return $svc;
    }

    /**
    * ID de la sous-gateway (ex: easytransac, easytransac-sdd, easytransac-pbb).
    */
    public function getGatewayId(): string
    {
        return (string) $this->gateway_id;
    }
}
