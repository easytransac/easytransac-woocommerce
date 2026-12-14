<?php
namespace EasyTransacWoo\Gateway\Dependance\Services;

use EasyTransacWoo\Gateway\UtilsGateway;

/**
 * Service de paiement One-Click (alias carte enregistrée) pour EasyTransac.
 *
 * Responsabilités :
 * - Construire et envoyer une requête One-Click au SDK EasyTransac.
 * - Gérer la réponse et déléguer le post-traitement (notes, métas, etc.).
 * - Retourner le format attendu par WooCommerce pour le flux de paiement.
 *
 * Notes d’implémentation :
 * - Certaines méthodes utilitaires (getClientId, processResponse, get_return_url)
 *   sont **bindées dynamiquement** par la gateway appelante pour s’intégrer au
 *   cycle de vie WooCommerce sans couplage fort.
 *
 * @package EasyTransacWoo
 */
class OneClickService
{
     /** @var callable|null */
    public $getClientId = null;

    /** @var callable|null */
    public $processResponse = null;

    /** @var callable|null */
    public $get_return_url = null;

    /**
     * Permet d’appeler $this->getClientId(), $this->processResponse(), etc.
     * même si ce sont des closures injectées.
     */
    public function __call(string $name, array $args)
    {
        if (in_array($name, ['getClientId','processResponse','get_return_url'], true)
            && isset($this->$name) && is_callable($this->$name)) {
            return ($this->$name)(...$args);
        }
        throw new \BadMethodCallException("Méthode {$name} introuvable.");
    }
    /**
     * Traite un paiement One-Click (alias de carte).
     *
     * Étapes :
     *  1. Récupère l'alias (paramètre ou POST `oneclick_alias`).
     *  2. Construit un `OneClickTransaction` (montant en centimes).
     *  3. Exécute la requête via le SDK EasyTransac.
     *  4. Délègue le post-traitement à {@see self::processResponse()} si succès.
     *  5. Retourne le tableau attendu par WooCommerce (`result`, `redirect`).
     *
     * @param \WC_Order         $order    Commande WooCommerce.
     * @param int               $order_id ID numérique de la commande.
     * @param string|null       $alias    Alias One-Click (facultatif, sinon POST).
     * @return array{result:string,redirect?:string} Résultat pour WC
     *         - success + redirect (URL de retour)
     *         - failure (sans redirect)
     */
    public function handle($order, int $order_id, ?string $alias = null): array
    {
        $alias = $alias ?? ($_POST['oneclick_alias'] ?? '');
        $transaction = (new \EasyTransac\Entities\OneClickTransaction())
            ->setAlias(strip_tags($alias))
            ->setAmount(100 * $order->get_total())
            ->setOrderId($order_id)
            ->setClientId($this->getClientId());

        $dp = new \EasyTransac\Requests\OneClickPayment();

        try {
            $response = $dp->execute($transaction);
        } catch (\Exception $exc) {
            UtilsGateway::logger()->write('Payment Exception: ' . $exc->getMessage());
        }

        if (isset($response) && $response->isSuccess()) {
            $doneTransaction = $response->getContent();
            $this->processResponse($doneTransaction);

            if (in_array($doneTransaction->getStatus(), ['captured', 'pending'], true)) {
                if (function_exists('WC') && WC()->cart) {
                    WC()->cart->empty_cart();
                }
                return [
                    'result'   => 'success',
                    'redirect' => $this->get_return_url($order),
                ];
            }
        }

        if (isset($response)) {
            UtilsGateway::logger()->write('Payment failed: ' . $response->getErrorCode() . ' - ' . $response->getErrorMessage());
            wc_add_notice(__('Payment failed: ', 'easytransac_woocommerce') . $response->getErrorMessage(), 'error');
        }
        return ['result' => 'failure'];
    }

    /* ----- Méthodes bindées dynamiquement par la gateway appelante ----- */

    /**
     * Retourne l'identifiant client EasyTransac (lié au user).
     *
     * @internal Injectée dynamiquement depuis la gateway.
     * @return string|null ClientId EasyTransac ou null si absent.
     */
    public function getClientId(): string
    {
        return get_user_meta(get_current_user_id(), 'easytransac-clientid', true);
    }

    /**
     * Post-traitement de la réponse SDK (mises à jour de commande, logs, etc.).
     *
     * @internal Injectée dynamiquement depuis la gateway.
     * @param mixed $received_data Objet/réponse retourné(e) par le SDK.
     * @return void
     */
    private function processResponse($received_data) {

    }

    /**
     * Construit l'URL de retour WooCommerce après paiement.
     *
     * @internal Injectée dynamiquement depuis la gateway.
     * @param \WC_Order|null $order Commande concernée (optionnelle).
     * @return string URL de redirection.
     */
    private function get_return_url($order = null)
    {
        if ($order instanceof \WC_Order) {
            return $order->get_checkout_order_received_url();
        }
        return wc_get_page_permalink('checkout');
    }
}
