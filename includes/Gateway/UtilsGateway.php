<?php
namespace EasyTransacWoo\Gateway;

use EasyTransacWoo\Logger\LocalLogger;

/**
 * Classe utilitaire pour la passerelle EasyTransac.
 *
 * Fournit des fonctions pour :
 * - Résoudre les chemins de logs (dossier + nom de fichier),
 * - Renvoyer les URLs utiles au plugin (callback/annulation),
 * - Exposer des informations de version/environnement,
 * - Accéder au logger local.
 *
 * @package EasyTransacWoo\Gateway
 */
class UtilsGateway {
    /**
     * Chemin du dossier contenant les fichiers de log.
     *
     * @var string
     */
    protected $log_folder;

    /**
     * Nom du fichier de log généré (hashé).
     *
     * @var string
     */
    protected $log_file;

    /**
     * Constructeur.
     *
     * Initialise l'objet sans exécuter de logique immédiate.
     *
     * @return void
     */
    public function __construct()
    {
        // Initialisation volontairement vide
    }

    /**
     * Détermine les chemins de logs pour une passerelle donnée et purge d’anciens fichiers obsolètes.
     *
     * - Crée le dossier de logs si nécessaire.
     * - Génère un nom de fichier de log déterministe basé sur l’URL du site et l’API key.
     * - Supprime certains fichiers historiques s’ils existent.
     *
     * @param string $gateway_id Identifiant du gateway (ex. 'easytransac', 'easytransac-sdd', 'easytransac-paybybank').
     * @return array{folder:string,file:string} Tableau associatif :
     *   - folder : chemin absolu du dossier de logs,
     *   - file   : nom du fichier de log.
     */
    public function logPath(string $gateway_id = 'easytransac')
    {
        $option_id = 'woocommerce_' . $gateway_id . '_settings';
        $options   = get_option($option_id, []);
        $api_key   = $options['api_key'] ?? 'undefined';

        $this->log_folder = WP_PLUGIN_DIR . '/easytransac/logs/';
        if (!file_exists($this->log_folder)) {
            mkdir($this->log_folder, 0755, true);
        }

        // Nom de fichier de log stable par site + clé API
        $this->log_file = sha1('Fit,duG-wiC-t8' . home_url('/') . $api_key) . '.log';

        // Nettoyage d’anciens artefacts
        foreach (['easytransac-sdk.txt', '.htaccess'] as $legacy) {
            $legacy_path = $this->log_folder . $legacy;
            if (file_exists($legacy_path)) {
                @unlink($legacy_path);
            }
        }

        return [
            'folder' => $this->log_folder,
            'file'   => $this->log_file
        ];
    }

    /**
     * Retourne l’URL de base du site pour les callbacks (point d’entrée public).
     *
     * @return string URL absolue (home_url).
     */
    public static function urlPath()
    {
        return home_url('/');
    }

    /**
     * Retourne l’URL de redirection en cas d’annulation de paiement.
     *
     * @return string URL absolue du panier WooCommerce.
     */
    public static function cancelUrl(\WC_Order $order)
    {
       return $order->get_cancel_order_url();
    }

    /**
     * Construit une chaîne informative sur l’environnement (versions WC/cURL/OpenSSL/HTTP).
     *
     * @return string Chaîne descriptive de l’environnement d’exécution.
     */
    public static function versionData()
    {
        // Requirements.
        $curl_info_string   = function_exists('curl_version') ? 'enabled' : 'not found';
        $openssl_info_string = OPENSSL_VERSION_NUMBER >= 0x10001000 ? 'TLSv1.2' : 'OpenSSL version deprecated';
        $https_info_string   = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'S' : '';

        if (defined('WC_VERSION')) {
            $woocommerce_version = WC_VERSION;
        } else {
            $woocommerce_version = 'Version inconnue';
        }

        return sprintf(
            'WooCommerce %s [cURL %s, OpenSSL %s, HTTP%s]',
            $woocommerce_version,
            $curl_info_string,
            $openssl_info_string,
            $https_info_string
        );
    }

    /**
     * Fournit l’instance du logger local.
     *
     * @return \EasyTransacWoo\Logger\LocalLogger Instance singleton du logger.
     */
    public static function logger()
    {
        $logger = LocalLogger::getInstance();
        return $logger;
    }

     /**
     * Récupère le TID EasyTransac de manière HPOS-safe (statique).
     */
    public static function resolveTid(\WC_Order $order, array $visited = []): string
    {
        self::logger()->write("⏳ UTILISE resolveTid sur Order #{$order->get_id()}");

        // Protection anti-boucle
        $order_id = (int) $order->get_id();
        if (in_array($order_id, $visited, true)) {
            self::logger()->write("⚠️ Boucle détectée dans resolveTid, Order #{$order_id} déjà visité");
            return '';
        }
        $visited[] = $order_id;

        if (!($order instanceof \WC_Order)) {
            return '';
        }

        // 1) ET_Tid direct
        $tid = (string) $order->get_meta('ET_Tid', true);
        if ($tid !== '') {
            return $tid;
        }

        self::logger()->write("⏳ UTILISE Order #{$order_id} : pending");

        // 2) transaction_id -> ET_Tid
        if (method_exists($order, 'get_transaction_id')) {
            $txn = (string) $order->get_transaction_id();
            if ($txn !== '') {
                // $order->update_meta_data('ET_Tid', $txn);
                $order->save();
                return $txn;
            }
        }

        // 3) Parent (récursif)
        $parent_id = (int) $order->get_parent_id();
        self::logger()->write("⏳ UTILISE PARENT Order #{$parent_id} : pending");

        if ($parent_id) {
            $parent = wc_get_order($parent_id);
            if ($parent instanceof \WC_Order) {
                $tid = self::resolveTid($parent, $visited);
                if ($tid !== '') {
                    // $order->update_meta_data('ET_Tid', $tid);
                    $order->save();
                    return $tid;
                }
            }
        }

        // 4) Commande initiale liée à un abonnement
        if (function_exists('wcs_get_subscriptions_for_order')) {
            $subs = wcs_get_subscriptions_for_order($order, ['order_type' => 'any']);
            if (!empty($subs) && is_array($subs)) {
                foreach ($subs as $sub) {
                    if ($sub instanceof \WC_Subscription) {
                        $init_id = (int) $sub->get_parent_id();
                        // Protection : ne pas repartir sur la même commande
                        if ($init_id && !in_array($init_id, $visited, true)) {
                            $init = wc_get_order($init_id);
                            if ($init instanceof \WC_Order) {
                                $tid = self::resolveTid($init, $visited);
                                if ($tid !== '') {
                                    // $order->update_meta_data('ET_Tid', $tid);
                                    $order->save();
                                    return $tid;
                                }
                            }
                        }
                    }
                }
            }
        }

        return '';
    }

}
