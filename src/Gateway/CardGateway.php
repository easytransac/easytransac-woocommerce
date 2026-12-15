<?php

namespace EasyTransac\WooCommerce\Gateway;

use EasyTransac\Commerce\Api\Settings as ApiSettings;
use EasyTransac\Commerce\Notification\Event;
use EasyTransac\Commerce\Order\EventProcessor;
use EasyTransac\Commerce\Order\PaymentRequest;
use EasyTransac\WooCommerce\OrderStore;
use EasyTransac\WooCommerce\Plugin;
use InvalidArgumentException;
use EasyTransac\WooCommerce\Settings;
use WC_Order;

final class CardGateway extends AbstractGateway
{
    public const HOSTED_PAGE = 'redirect';
    public const DROPIN = 'dropin';

    public function __construct()
    {
        $this->id = Settings::CARD;
        $this->method_title = __('EasyTransac card', 'easytransac');
        $this->method_description = __('Card payments on the EasyTransac payment page or in the embedded Drop-in (Apple Pay, Google Pay).', 'easytransac');
        $this->icon = plugins_url('assets/img/cards.svg', EASYTRANSAC_FILE);
        parent::__construct();
        $this->has_fields = true;
        $this->supports = array_merge($this->supports, Plugin::subscriptionFeatures());

        add_action('woocommerce_receipt_' . $this->id, [$this, 'receiptPage']);
    }

    protected function defaultDescription(): string
    {
        return __('You will pay securely on the EasyTransac page. 3-D Secure authentication may be requested by your bank.', 'easytransac');
    }

    protected function defaultTitle(): string
    {
        return __('Credit card', 'easytransac');
    }

    protected function supportsSubscriptions(): bool
    {
        return true;
    }

    public function init_form_fields()
    {
        parent::init_form_fields();
        $this->form_fields += [
            'integration' => [
                'title' => __('Integration', 'easytransac'),
                'type' => 'select',
                'default' => self::HOSTED_PAGE,
                'options' => [
                    self::HOSTED_PAGE => __('EasyTransac payment page (redirect)', 'easytransac'),
                    self::DROPIN => __('Drop-in embedded in the shop', 'easytransac'),
                ],
            ],
            'wallets' => [
                'title' => __('Wallets (Drop-in)', 'easytransac'),
                'type' => 'multiselect',
                'class' => 'wc-enhanced-select',
                'default' => [],
                'options' => ['applepay' => 'Apple Pay', 'googlepay' => 'Google Pay'],
            ],
            'one_click' => [
                'title' => __('Saved cards', 'easytransac'),
                'type' => 'checkbox',
                'label' => __('Let logged-in customers save their card and pay with it again (card security code asked)', 'easytransac'),
                'default' => 'no',
            ],
            'general' => [
                'title' => __('Connection (all EasyTransac methods)', 'easytransac'),
                'type' => 'title',
            ],
            'environment' => [
                'title' => __('Environment', 'easytransac'),
                'type' => 'select',
                'default' => ApiSettings::PRODUCTION,
                'options' => [
                    ApiSettings::PRODUCTION => __('Production', 'easytransac'),
                    ApiSettings::SANDBOX => __('Sandbox (test payments)', 'easytransac'),
                ],
            ],
            'account_currency' => [
                'title' => __('Account currency', 'easytransac'),
                'type' => 'text',
                'default' => 'EUR',
                'desc_tip' => __('Currency of your EasyTransac account. The payment methods are only offered when the shop currency is the same.', 'easytransac'),
            ],
            'order_prefix' => [
                'title' => __('Order reference prefix', 'easytransac'),
                'type' => 'text',
                'default' => '',
                'desc_tip' => __('Only when several shops share one EasyTransac application, e.g. "SHOP1-". Changing it makes notifications of older orders unrecognised.', 'easytransac'),
            ],
            'trust_proxy' => [
                'title' => __('Reverse proxy', 'easytransac'),
                'type' => 'checkbox',
                'label' => __('The shop is behind a proxy or CDN that sets X-Forwarded-For (customer IP for fraud checks)', 'easytransac'),
                'default' => 'no',
            ],
            'ca_bundle' => [
                'title' => __('CA certificates file', 'easytransac'),
                'type' => 'text',
                'default' => '',
                'desc_tip' => __('Only if the server cannot verify the EasyTransac certificate: path of a CA bundle (cacert.pem).', 'easytransac'),
            ],
            'debug' => [
                'title' => __('Debug log', 'easytransac'),
                'type' => 'checkbox',
                'label' => __('Log API exchanges in WooCommerce > Status > Logs (card data and keys are masked)', 'easytransac'),
                'default' => 'no',
            ],
        ];
    }

    public function validate_account_currency_field($key, $value)
    {
        $value = strtoupper(trim((string) $value));

        return preg_match('/^[A-Z]{3}$/', $value) ? $value : 'EUR';
    }

    public function validate_ca_bundle_field($key, $value)
    {
        $value = trim((string) $value);
        if ($value !== '' && !is_readable($value)) {
            \WC_Admin_Settings::add_error(__('The CA certificates file cannot be read.', 'easytransac'));

            return '';
        }

        return $value;
    }

    private function isDropin(): bool
    {
        return $this->get_option('integration') === self::DROPIN;
    }

    private function oneClickEnabled(): bool
    {
        return $this->get_option('one_click') === 'yes' && is_user_logged_in();
    }

    /**
     * @return array<int, array{alias: string, number: string, month: string, year: string, type: string}>
     */
    public function savedCards(): array
    {
        if (!$this->oneClickEnabled()) {
            return [];
        }
        $clientId = (string) get_user_meta(get_current_user_id(), Plugin::USER_CLIENT_ID, true);

        return $clientId === '' ? [] : Settings::gateway($this->id)->savedCards($clientId);
    }

    public function payment_fields()
    {
        if ($this->description) {
            echo wpautop(wp_kses_post($this->description));
        }
        $cards = $this->savedCards();
        if (!$cards) {
            return;
        }
        echo '<fieldset class="easytransac-saved-cards">';
        foreach ($cards as $i => $card) {
            printf(
                '<p><label><input type="radio" name="easytransac_alias" value="%1$s"%2$s> %3$s %4$s/%5$s</label></p>',
                esc_attr($card['alias']),
                $i === 0 ? ' checked' : '',
                esc_html(trim($card['type'] . ' ' . $card['number'])),
                esc_html($card['month']),
                esc_html($card['year'])
            );
        }
        printf(
            '<p><label><input type="radio" name="easytransac_alias" value=""> %s</label></p>',
            esc_html__('Use a new card', 'easytransac')
        );
        printf(
            '<p class="form-row"><label for="easytransac_cvv">%1$s</label><input id="easytransac_cvv" name="easytransac_cvv" type="password" inputmode="numeric" autocomplete="cc-csc" maxlength="4" pattern="[0-9]{3,4}" class="input-text" style="max-width:8em"></p>',
            esc_html__('Security code of the saved card', 'easytransac')
        );
        echo '</fieldset>';
    }

    public function validate_fields()
    {
        $alias = $this->postedAlias();
        if ($alias !== '' && !preg_match('/^\d{3,4}$/', $this->postedCvv())) {
            wc_add_notice(__('Enter the security code of the saved card.', 'easytransac'), 'error');

            return false;
        }

        return true;
    }

    protected function startPayment(WC_Order $order, PaymentRequest $request): array
    {
        $gateway = Settings::gateway($this->id);
        if ($this->oneClickEnabled() && self::ownsBillingEmail($order)) {
            $request->clientId = (string) get_user_meta(get_current_user_id(), Plugin::USER_CLIENT_ID, true) ?: null;
            $request->saveCard = true;
        }

        $alias = $this->postedAlias();
        if ($alias !== '') {
            return $this->payWithSavedCard($order, $request, $alias);
        }
        if ($this->isDropin()) {
            // The Drop-in is shown on the order payment page, where the session is created.
            return ['result' => 'success', 'redirect' => $order->get_checkout_payment_url(true)];
        }

        return $this->redirectToPage($order, $gateway->createPaymentPage($request));
    }

    /**
     * The API matches its customers by email: cards are saved and listed only when the billing email is the account's
     * own, otherwise a payment with someone else's email would hand this account that person's ClientId.
     */
    private static function ownsBillingEmail(WC_Order $order): bool
    {
        $user = get_userdata(get_current_user_id());

        return $user && $user->user_email !== '' && strcasecmp(trim((string) $user->user_email), trim((string) $order->get_billing_email())) === 0;
    }

    private function payWithSavedCard(WC_Order $order, PaymentRequest $request, string $alias): array
    {
        $owned = array_column($this->savedCards(), 'alias');
        if (!in_array($alias, $owned, true) || !$request->clientId) {
            return $this->failure(__('This saved card is not available. Please use a new card.', 'easytransac'));
        }

        $gateway = Settings::gateway($this->id);
        $result = $gateway->oneClick($request, $alias, $this->postedCvv());
        if (!$result->success) {
            return $result->transportError
                ? $this->failure(__('No answer from the payment service. Check your orders before paying again.', 'easytransac'))
                : $this->apiFailure($order, $result);
        }

        $secureUrl = (string) $result->get('3DSecureUrl');
        if ($secureUrl !== '') {
            return ['result' => 'success', 'redirect' => $secureUrl];
        }

        // Signed server-to-server response: a trusted state of the transaction.
        try {
            $decision = (new EventProcessor(Plugin::orderStore()))->process(Event::fromArray($result->data), $gateway);
        } catch (\RuntimeException $e) {
            // The notification of this payment is being processed: the order page shows the outcome.
            WC()->cart && WC()->cart->empty_cart();

            return ['result' => 'success', 'redirect' => $this->get_return_url($order)];
        }
        $order = wc_get_order($order->get_id());
        if ($order && $order->is_paid()) {
            WC()->cart && WC()->cart->empty_cart();

            return ['result' => 'success', 'redirect' => $this->get_return_url($order)];
        }

        return $this->failure(sprintf(__('Payment refused: %s', 'easytransac'), (string) ($result->get('Message') ?: $decision->reason)));
    }

    /**
     * Order payment page: creates the Drop-in session and shows the form.
     */
    public function receiptPage($orderId): void
    {
        $order = wc_get_order($orderId);
        if (!$order instanceof WC_Order || !$this->isDropin() || $order->is_paid() || !$order->needs_payment()) {
            return;
        }

        try {
            $request = $this->paymentRequest($order);
        } catch (InvalidArgumentException $e) {
            wc_print_notice($e->getMessage(), 'error');

            return;
        }
        $request->userAgent = null;
        $providers = array_values(array_merge(['card'], array_intersect((array) $this->get_option('wallets', []), ['applepay', 'googlepay'])));
        $result = Settings::gateway($this->id)->createDropinSession($request, $providers);
        $token = (string) $result->get('Token');
        if (!$result->success || $token === '') {
            $this->apiFailure($order, $result);
            wc_print_notices();

            return;
        }
        $order->update_meta_data(Plugin::META_REQUEST_ID, (string) $result->get('RequestId'));
        $order->save();

        wp_enqueue_script('easytransac-dropin-sdk', Settings::api()->dropinScriptUrl(), [], null, true);
        wp_enqueue_script('easytransac-dropin', plugins_url('assets/js/dropin.js', EASYTRANSAC_FILE), ['easytransac-dropin-sdk'], EASYTRANSAC_VERSION, true);
        wp_localize_script('easytransac-dropin', 'easytransacDropin', [
            'token' => $token,
            'returnUrl' => Plugin::returnUrl($order),
            'error' => __('The payment form could not be loaded. Please reload the page.', 'easytransac'),
        ]);
        echo '<div id="easytransac-dropin" class="easytransac-dropin"></div>';
        printf('<p><a href="%s">%s</a></p>', esc_url(wc_get_checkout_url()), esc_html__('Choose another payment method', 'easytransac'));
    }

    private function postedAlias(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checkout nonce verified by WooCommerce
        $alias = isset($_POST['easytransac_alias']) ? sanitize_text_field(wp_unslash($_POST['easytransac_alias'])) : '';

        return $this->oneClickEnabled() ? $alias : '';
    }

    private function postedCvv(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checkout nonce verified by WooCommerce
        return isset($_POST['easytransac_cvv']) ? preg_replace('/\D/', '', (string) wp_unslash($_POST['easytransac_cvv'])) : '';
    }
}
