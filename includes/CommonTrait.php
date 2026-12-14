<?php

namespace EasyTransacWoo;

use EasyTransac\Responses\PaymentPage;
use EasyTransacWoo\Logger\LocalLogger;

/**
 * Trait commun aux classes utilisant des fonctionnalités partagées 
 * pour EasyTransac (identifiant client, conversion de pays, nettoyage de numéro).
 */
trait CommonTrait
{
    /**
     * Récupère l'identifiant client EasyTransac stocké en tant que méta-utilisateur.
     *
     * @return string L'identifiant client (clientId) ou chaîne vide si non défini.
     */
    public function getClientId(): string
    {
        return get_user_meta(get_current_user_id(), 'easytransac-clientid', true);
    }

     /**
     * Listcards AJAX callback.
     */
    public function listcards() {
        $clientId = $this->getClientId();
        if ( ! $clientId ) {
            wp_send_json( ['cards' => []] );
        }

        // ⚠️ utiliser le getter custom de DependanceGateway
        if (method_exists($this, 'getOption')) {
            \EasyTransac\Core\Services::getInstance()->provideAPIKey( $this->getOption('api_key') );
        } else {
            // fallback (au cas où tu l’appelles depuis UnifiedGateway)
            \EasyTransac\Core\Services::getInstance()->provideAPIKey( $this->get_option('api_key') );
        }

        // Selon SDK : Customer::setId(...) ou ::setClientId(...). Tu avais setClientId : OK si c’est bien la méthode dispo.
        $customer = (new \EasyTransac\Entities\Customer())->setClientId($clientId);

        try {
            $request  = new \EasyTransac\Requests\CreditCardsList();
            $response = $request->execute($customer);

            $cards = [];
            if ( $response && $response->isSuccess() ) {
                foreach ( $response->getContent()->getCreditCards() as $cc ) {
                    $year2 = substr($cc->getYear(), -2);
                    $cards[] = [
                        'alias'  => $cc->getAlias(),
                        'masked' => $cc->getNumber(),                      // **** **** 1234
                        'exp'    => sprintf('%02d/%s', $cc->getMonth(), $year2),
                    ];
                }
            }
            wp_send_json( ['cards' => $cards] );
        } catch (\Exception $e) {
            wp_send_json( ['cards' => [], 'error' => $e->getMessage()] );
        }
    }


    /**
     * Convertit un code pays ISO 3166-1 alpha-2 (ex: FR) en alpha-3 (ex: FRA).
     *
     * @param string $iso2 Code pays à 2 lettres.
     * @return string Code pays à 3 lettres. Par défaut : 'FRA' si non reconnu.
     */
    public function iso2to3($iso2)
    {
        include __DIR__ . '/iso2to3.php';
        return $countries[$iso2] ?? 'FRA';
    }

    /**
     * Nettoie et valide un numéro de téléphone.
     * Accepte uniquement les formats numériques de 7 à 15 chiffres, sans espaces ni caractères spéciaux.
     * Si un "+" est présent, il est remplacé par "00".
     *
     * @param string $phone Numéro de téléphone à nettoyer.
     * @return string Numéro nettoyé ou vide si invalide.
     */
    public function cleanPhone($phone): string
    {
        if (!preg_match("/^[0-9]{7,15}$/", $phone)) {
            $phone = str_replace("+", "00", $phone);
            if (!preg_match("/^[0-9]{7,15}$/", $phone)) {
                $phone = '';
            }

            if (empty(intval($phone))) {
                $phone = '';
            }
        }

        return $phone;
    }

    /** IP réelle (proxy/CDN friendly) */
    public function getRemoteIp(): string
    {
        $keys = [
            'HTTP_CF_CONNECTING_IP',
            'HTTP_X_REAL_IP',
            'HTTP_X_FORWARDED_FOR',
            'HTTP_CLIENT_IP',
            'REMOTE_ADDR',
        ];
        foreach ($keys as $k) {
            if (!empty($_SERVER[$k])) {
                $raw = $_SERVER[$k];
                $ip  = trim(explode(',', $raw)[0]); // XFF peut contenir une liste
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    return $ip;
                }
            }
        }
        return '127.0.0.1';
    }
}
