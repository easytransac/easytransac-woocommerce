<?php

namespace EasyTransacWoo\Logger;

/**
 * Logger local personnalisé pour EasyTransac, basé sur le logger du SDK EasyTransac.
 *
 * Permet de définir un nom de fichier de log et d'assurer une instance unique (singleton).
 */
class LocalLogger extends \EasyTransac\Core\Logger
{
    /**
     * Définit le nom du fichier de log à utiliser.
     *
     * @param string $value Nom du fichier de log (sans extension).
     * @return self Retourne l'instance courante pour chaînage.
     */
    public function setLogName($value)
    {
        $this->logName = $value;
        return $this;
    }

    /**
     * Retourne une instance unique du logger (singleton).
     * NOTE: on aligne la signature sur le parent pour éviter l’incompatibilité.
     *
     * @return \EasyTransac\Core\Logger
     */
    public static function getInstance(): \EasyTransac\Core\Logger
    {
        // On s’assure que l’instance est bien un LocalLogger
        if (static::$instance === null || !(static::$instance instanceof self)) {
            static::$instance = new self();
        }
        return static::$instance;
    }
}
