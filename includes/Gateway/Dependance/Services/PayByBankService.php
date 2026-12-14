<?php
namespace EasyTransacWoo\Gateway\Dependance\Services;

use EasyTransacWoo\Gateway\UtilsGateway;

class PayByBankService
{
    public function __construct(private RequestExecutor $executor) {}

    /**
     * Identique à processPayByBank original.
     */
    public function process($gateway, \WC_Order $order, \EasyTransac\Entities\Customer $customer): array
    {
        UtilsGateway::logger()->write('▶ Démarrage du paiement PayByBank');

        $api_key = $gateway->getOption('api_key');
        \EasyTransac\Core\Services::getInstance()->provideAPIKey($api_key);

        $amount     = 100 * $order->get_total();
        $client_ip  = $gateway->getRemoteIp();
        $order_id   = $order->get_id();
        $return_url = add_query_arg('wc-api', 'easytransac', UtilsGateway::urlPath());
        $language   = get_locale() === 'fr_FR' ? 'FRE' : 'ENG';

        $payByBank = (new \EasyTransac\Entities\PayByBank())
            ->setAmount($amount)
            ->setClientIp($client_ip)
            ->setOrderId($order_id)
            ->setReturnUrl($return_url)
            ->setReturnMethod('POST')
            ->setLanguage($language)
            ->setCustomer($customer)
            ->setUserAgent($_SERVER['HTTP_USER_AGENT'] ?? 'WooCommerce');

        try {
            $response = $this->executor->exec(
                new \EasyTransac\Requests\PayByBank(),
                $payByBank,
                'PayByBank'
            );
        } catch (\Exception $e) {
            UtilsGateway::logger()->write('❌ Exception PayByBank: ' . $e->getMessage());
            wc_add_notice(__('Payment error:', 'easytransac_woocommerce') . $e->getMessage(), 'error');
            return ['result' => 'failure'];
        }

        if (!$response->isSuccess()) {
            UtilsGateway::logger()->write('❌ Échec PayByBank: ' . $response->getErrorMessage());
            wc_add_notice(__('Payment failed:', 'easytransac_woocommerce') . $response->getErrorMessage(), 'error');
            return ['result' => 'failure'];
        }

        UtilsGateway::logger()->write('✅ Redirection PayByBank vers : ' . $response->getContent()->getRedirectUrl());

        return [
            'result'   => 'success',
            'redirect' => $response->getContent()->getRedirectUrl(),
        ];
    }
}
