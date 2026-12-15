<?php

namespace EasyTransac\WooCommerce\Gateway;

use EasyTransac\Commerce\Api\ApiResult;
use EasyTransac\Commerce\Order\Customer;
use EasyTransac\Commerce\Order\OrderReference;
use EasyTransac\Commerce\Order\PaymentRequest;
use EasyTransac\Commerce\Order\RefundService;
use EasyTransac\Commerce\Support\ClientIp;
use EasyTransac\Commerce\Support\Locale;
use EasyTransac\Commerce\Support\Money;
use EasyTransac\WooCommerce\OrderStore;
use EasyTransac\WooCommerce\Plugin;
use EasyTransac\WooCommerce\Settings;
use EasyTransac\WooCommerce\Subscriptions;
use InvalidArgumentException;
use WC_Order;
use WC_Payment_Gateway;
use WP_Error;

abstract class AbstractGateway extends WC_Payment_Gateway
{
    /** @var string PaymentRequest operation type */
    protected $operationType = PaymentRequest::CARD;

    public function __construct()
    {
        $this->has_fields = false;
        $this->supports = ['products', 'refunds'];
        $this->init_form_fields();
        $this->init_settings();
        $this->title = (string) $this->get_option('title');
        // An empty description falls back to the default text shown to customers.
        $this->description = (string) $this->get_option('description') ?: $this->defaultDescription();
        $this->enabled = $this->get_option('enabled', 'no');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
    }

    abstract protected function defaultTitle(): string;

    abstract protected function defaultDescription(): string;

    public function init_form_fields()
    {
        $this->form_fields = [
            'enabled' => [
                'title' => __('Enable', 'easytransac'),
                'type' => 'checkbox',
                'label' => sprintf(__('Accept %s payments', 'easytransac'), $this->method_title),
                'default' => 'no',
            ],
            'title' => [
                'title' => __('Title', 'easytransac'),
                'type' => 'text',
                'default' => $this->defaultTitle(),
                'desc_tip' => __('Shown to the customer at checkout.', 'easytransac'),
            ],
            'description' => [
                'title' => __('Description', 'easytransac'),
                'type' => 'textarea',
                'default' => '',
                'placeholder' => $this->defaultDescription(),
                'desc_tip' => __('Shown to customers under the payment method. Leave empty for the default text.', 'easytransac'),
            ],
            'api_key' => [
                'title' => __('API key', 'easytransac'),
                'type' => 'password',
                'default' => '',
                'description' => sprintf(
                    /* translators: %s: notification URL */
                    __('Key of the EasyTransac application used for this payment method. Set its notification URL to: %s', 'easytransac'),
                    '<code>' . esc_html(Plugin::notificationUrl($this->id)) . '</code>'
                ),
            ],
        ];
    }

    public function is_available()
    {
        if (!parent::is_available() || Settings::apiKey($this->id) === '') {
            return false;
        }
        if (strtoupper(get_woocommerce_currency()) !== Plugin::accountCurrency()) {
            return false;
        }

        return Subscriptions::cartIsPayable($this->supportsSubscriptions());
    }

    protected function supportsSubscriptions(): bool
    {
        return false;
    }

    public function process_payment($order_id)
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            return $this->failure(__('Order not found.', 'easytransac'));
        }

        try {
            $request = $this->paymentRequest($order);
        } catch (InvalidArgumentException $e) {
            return $this->failure($e->getMessage());
        }

        return $this->startPayment($order, $request);
    }

    /**
     * @return array{result: string, redirect?: string}
     */
    protected function startPayment(WC_Order $order, PaymentRequest $request): array
    {
        $result = Settings::gateway($this->id)->createPaymentPage($request);

        return $this->redirectToPage($order, $result);
    }

    protected function redirectToPage(WC_Order $order, ApiResult $result): array
    {
        $url = (string) $result->get('PageUrl');
        if (!$result->success || $url === '') {
            return $this->apiFailure($order, $result);
        }
        $order->update_meta_data(Plugin::META_REQUEST_ID, (string) $result->get('RequestId'));
        $order->save();

        return ['result' => 'success', 'redirect' => $url];
    }

    public function paymentRequest(WC_Order $order): PaymentRequest
    {
        if (strtoupper($order->get_currency()) !== strtoupper(Plugin::accountCurrency())) {
            throw new InvalidArgumentException(__('This payment method is not available for the currency of this order.', 'easytransac'));
        }
        $plan = Subscriptions::planFor($order);
        $amount = Money::toCents($order->get_total());
        $recurring = $plan->isSingle() ? $amount : Subscriptions::recurringCents($order);
        $request = new PaymentRequest(
            OrderReference::build(Settings::orderPrefix(), $order->get_id()),
            $recurring,
            $order->get_currency(),
            new Customer([
                'email' => $order->get_billing_email(),
                'firstname' => $order->get_billing_first_name(),
                'lastname' => $order->get_billing_last_name(),
                'address' => trim($order->get_billing_address_1() . ' ' . $order->get_billing_address_2()),
                'zipCode' => $order->get_billing_postcode(),
                'city' => $order->get_billing_city(),
                'country' => $order->get_billing_country(),
                'phone' => $order->get_billing_phone(),
            ]),
            ClientIp::fromServer($_SERVER, Settings::trustProxy()),
            Plugin::returnUrl($order)
        );
        if (!$plan->isSingle()) {
            $request->plan = $recurring === $amount ? $plan : Subscriptions::withFirstCharge($plan, $amount);
        }
        $request->operationType = $this->operationType;
        $request->cancelUrl = Plugin::cancelUrl($order);
        $request->language = Locale::language(get_locale());
        $request->description = sprintf(__('Order %s', 'easytransac'), $order->get_order_number());
        $request->userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? substr(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])), 0, 255) : null;

        $order->update_meta_data(OrderStore::META_EXPECTED, $request->expectedFirstChargeCents());
        $order->save();

        return $request;
    }

    public function process_refund($order_id, $amount = null, $reason = '')
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            return new WP_Error('easytransac_refund', __('Order not found.', 'easytransac'));
        }
        $tid = OrderStore::tid($order);
        $cents = Money::toCents((string) $amount);
        // The refund being processed is already part of get_total_refunded().
        $alreadyRefunded = Money::toCents($order->get_total_refunded()) - $cents;

        try {
            $result = (new RefundService(Settings::gateway($this->id)))->refund(
                (string) $tid,
                $cents,
                Money::toCents($order->get_total()),
                max(0, $alreadyRefunded),
                (string) $reason
            );
        } catch (InvalidArgumentException $e) {
            return new WP_Error('easytransac_refund', $e->getMessage());
        }

        if ($result->success) {
            $order->add_order_note(sprintf(__('EasyTransac refund of %1$s accepted (%2$s).', 'easytransac'), wc_price($amount), $tid));

            return true;
        }
        if ($result->transportError) {
            Settings::log()->error('Refund of order ' . $order_id . ' without answer: ' . $result->errorMessage);

            return new WP_Error('easytransac_refund', __('No answer from EasyTransac: the refund may have been made. Check the transaction in your EasyTransac dashboard before trying again.', 'easytransac'));
        }

        return new WP_Error('easytransac_refund', sprintf(__('Refund refused by EasyTransac: %s', 'easytransac'), $result->errorMessage));
    }

    public function can_refund_order($order)
    {
        return $order instanceof WC_Order && OrderStore::tid($order) !== null && Settings::apiKey($this->id) !== '';
    }

    protected function apiFailure(WC_Order $order, ApiResult $result): array
    {
        Settings::log()->error('Payment request of order ' . $order->get_id() . ' refused', [
            'code' => $result->errorCode,
            'message' => $result->errorMessage,
        ]);
        $order->add_order_note(sprintf(__('EasyTransac refused the payment request: %s', 'easytransac'), (string) $result->errorMessage));

        return $this->failure(__('The payment could not be started. Please try again or choose another payment method.', 'easytransac'));
    }

    protected function failure(string $message): array
    {
        wc_add_notice($message, 'error');

        return ['result' => 'failure'];
    }
}
