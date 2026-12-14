<?php
namespace EasyTransacWoo\Gateway\Dependance\Traits;

use EasyTransacWoo\Gateway\UtilsGateway;

/**
 * Trait utilitaire pour la gestion des options et du logger
 * au sein des gateways EasyTransac.
 *
 * Responsabilités :
 * - Fournir un accès simplifié et “scopé” aux options WooCommerce d’une passerelle donnée.
 * - Initialiser le système de logs (fichier, dossier, activation du mode debug)
 *   selon la configuration de la passerelle courante.
 *
 * Utilisation :
 * - Ce trait est destiné à être inclus dans les classes de gateway
 *   (par ex. `UnifiedGateway`, `DependanceGateway`, etc.).
 * - Requiert que la classe hôte définisse une propriété `$gateway_id`
 *   (ex. `"easytransac"`, `"easytransac-sdd"`…).
 *
 * @package EasyTransacWoo
 */
trait OptionsLoggerTrait
{
    /** @var string Dossier contenant les fichiers de logs. */
    protected $log_folder;

    /** @var string Nom du fichier de log actif. */
    protected $log_file;

    /**
     * Récupère une option WooCommerce “scopée” à la passerelle courante.
     *
     * Exemple :
     * - Pour `$this->gateway_id = "easytransac"`, la clé complète recherchée sera :
     *   `woocommerce_easytransac_settings`.
     *
     * @param string $key      Nom de l’option à récupérer.
     * @param mixed  $default  Valeur par défaut si l’option est absente.
     * @return mixed           Valeur de l’option ou valeur par défaut.
     */
    public function getOption($key, $default = '')
    {
        $option_id = 'woocommerce_' . $this->gateway_id . '_settings';
        $options   = get_option($option_id, []);
        return isset($options[$key]) ? $options[$key] : $default;
    }

    /**
     * Initialise le logger EasyTransac avec les bons chemins et le mode debug.
     *
     * Étapes :
     *  1. Détermine les chemins de logs (dossier + fichier) à partir de UtilsGateway.
     *  2. Configure le logger global :
     *     - Activation/désactivation selon `$debug_mode`.
     *     - Chemin du fichier.
     *     - Nom du fichier log.
     *
     * @param string $debug_mode 'yes' pour activer les logs, tout autre pour les désactiver.
     * @return void
     */
    public function initLogger($debug_mode = 'yes'): void
    {
        // Récupère les chemins de logs pour la passerelle courante
        $utils    = new UtilsGateway();
        $logPaths = $utils->logPath($this->gateway_id);

        // Définit les propriétés internes
        $this->log_folder = $logPaths['folder'];
        $this->log_file   = $logPaths['file'];

        // Configure le logger global
        UtilsGateway::logger()->setActive($debug_mode === 'yes');
        UtilsGateway::logger()->setFilePath($this->log_folder);
        UtilsGateway::logger()->setLogName($this->log_file);
    }
}
