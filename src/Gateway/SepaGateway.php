<?php

namespace EasyTransac\WooCommerce\Gateway;

use EasyTransac\Commerce\Order\PaymentRequest;
use EasyTransac\WooCommerce\Settings;

final class SepaGateway extends AbstractGateway
{
    public function __construct()
    {
        $this->id = Settings::SEPA;
        $this->operationType = PaymentRequest::SEPA;
        $this->method_title = __('EasyTransac SEPA Direct Debit', 'easytransac');
        $this->method_description = __('SEPA Direct Debit on the EasyTransac payment page. The order stays on hold until the debit is collected.', 'easytransac');
        $this->icon = plugins_url('assets/img/sepa.svg', EASYTRANSAC_FILE);
        parent::__construct();
    }

    protected function defaultDescription(): string
    {
        return __('Pay by SEPA direct debit from your IBAN. Your order is confirmed once the debit is collected, usually within a few days.', 'easytransac');
    }

    protected function defaultTitle(): string
    {
        return __('SEPA Direct Debit', 'easytransac');
    }
}
