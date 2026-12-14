<?php

namespace EasyTransac\WooCommerce\Gateway;

use EasyTransac\Commerce\Order\PaymentRequest;
use EasyTransac\WooCommerce\Settings;

final class PayByBankGateway extends AbstractGateway
{
    public function __construct()
    {
        $this->id = Settings::PAY_BY_BANK;
        $this->operationType = PaymentRequest::PAY_BY_BANK;
        $this->method_title = __('EasyTransac Pay by Bank', 'easytransac');
        $this->method_description = __('Bank transfer initiated from the customer bank (open banking) on the EasyTransac payment page.', 'easytransac');
        parent::__construct();
    }

    protected function defaultTitle(): string
    {
        return __('Pay by Bank', 'easytransac');
    }
}
