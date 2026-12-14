<?php
namespace EasyTransacWoo\Gateway\Dependance\Builders;

class CustomerBuilder
{
    /**
     * @param \WC_Order $order
     * @param array<string,string> $address
     * @param string $country ISO3
     * @param callable $cleanPhone fn(string):string
     * @return \EasyTransac\Entities\Customer
     */
    public static function build($order, array $address, string $country, callable $cleanPhone): \EasyTransac\Entities\Customer
    {
        $customer = (new \EasyTransac\Entities\Customer())
            ->setEmail($address['email'])
            ->setFirstname($address['first_name'])
            ->setLastname($address['last_name'])
            ->setAddress($address['address_1'] . ' ' . $address['address_2'])
            ->setZipCode($address['postcode'])
            ->setCity($address['city'])
            ->setCountry($country)
            ->setBirthDate('')
            ->setNationality('')
            ->setCallingCode('')
            ->setPhone($cleanPhone($address['phone']));

        $user_id = (int) $order->get_user_id();
        if ($user_id > 0) {
            // Do not send Uid=0 for guest checkout orders.
            $customer->setUid($user_id);

            $client_id = (string) get_user_meta($user_id, 'easytransac-clientid', true);
            if ($client_id !== '') {
                $customer->setClientId($client_id);
            }
        }

        return $customer;
    }
}
