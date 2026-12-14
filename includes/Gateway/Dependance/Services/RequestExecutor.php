<?php
namespace EasyTransacWoo\Gateway\Dependance\Services;

use EasyTransacWoo\Gateway\UtilsGateway;

/**
 * Service d’exécution des requêtes EasyTransac avec gestion des erreurs et des retries.
 *
 * Responsabilités :
 * - Centraliser l’exécution des requêtes SDK EasyTransac.
 * - Appliquer une politique de retry exponentiel en cas d’échec réseau ou timeout.
 * - Gérer la configuration du service (timeouts, options cURL, etc.).
 * - Loguer les tentatives et les erreurs via le logger interne.
 *
 * Points clés :
 * - Jusqu’à 3 tentatives avec délais croissants (1s, 2s, 4s).
 * - Tolère les erreurs réseau temporaires et relance automatiquement la requête.
 * - Retourne la première réponse valide ou relance l’exception en cas d’échec définitif.
 *
 * @package EasyTransacWoo
 */
class RequestExecutor
{
    /**
     * Exécute une requête EasyTransac avec retry exponentiel et logging.
     *
     * Étapes :
     *  1. Configure le service EasyTransac (timeouts, cURL options).
     *  2. Exécute la requête via l’objet `$requestObj` avec le payload fourni.
     *  3. Logue chaque tentative avec le temps d’exécution.
     *  4. En cas d’erreur réseau ou timeout, réessaie jusqu’à 3 fois avec attente exponentielle.
     *  5. Lève une exception après épuisement des tentatives.
     *
     * @param object $requestObj  Instance de requête EasyTransac (ex. \EasyTransac\Requests\PaymentRequest).
     * @param mixed  $payload     Données ou entité à envoyer (ex. instance d’\EasyTransac\Entities\Payment).
     * @param string $label       Libellé utilisé pour les logs afin d’identifier la requête.
     *
     * @throws \Exception En cas d’échec après toutes les tentatives.
     * @return mixed      Retourne la réponse EasyTransac (objet implémentant `isSuccess()` et `getErrorMessage()`).
     */
    public function exec($requestObj, $payload, string $label)
    {
        $max   = 3;   // Nombre maximal de tentatives.
        $sleep = 1;   // Délai initial avant retry (en secondes).

        for ($i = 1; $i <= $max; $i++) {
            $t0 = microtime(true); // Chronométrage de la tentative.

            try {
                // --- Configuration du service EasyTransac ---
                $svc = \EasyTransac\Core\Services::getInstance();

                // Définit un timeout global si disponible.
                if (method_exists($svc, 'setTimeout')) {
                    $svc->setTimeout(30);
                }

                // Définit les options cURL (sécurité & stabilité réseau).
                if (method_exists($svc, 'setCurlOptions')) {
                    $svc->setCurlOptions([
                        CURLOPT_CONNECTTIMEOUT => 10,
                        CURLOPT_TIMEOUT        => 30,
                        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
                        CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
                        CURLOPT_NOSIGNAL       => 1,
                    ]);
                }

                // --- Exécution de la requête ---
                $resp = $requestObj->execute($payload);
                $dt   = round((microtime(true) - $t0) * 1000); // Durée en ms

                // Log de la tentative.
                UtilsGateway::logger()->write("{$label} tenté ({$i}/{$max}) en {$dt}ms");

                // --- Vérification de la réponse ---
                if ($resp && $resp->isSuccess()) {
                    // Succès : on retourne la réponse.
                    return $resp;
                }

                // Récupère le message d’erreur (s’il existe).
                $err = method_exists($resp, 'getErrorMessage') ? (string) $resp->getErrorMessage() : '';

                // Si l’erreur est de type timeout ou cURL → retry.
                if (stripos($err, 'timeout') !== false || stripos($err, 'curl') !== false) {
                    UtilsGateway::logger()->write("{$label} échec retryable ({$i}/{$max}): " . $err);
                } else {
                    // Sinon, on sort sans retry.
                    return $resp;
                }
            } catch (\Exception $e) {
                $msg = $e->getMessage();

                // Timeout → retry.
                if (stripos($msg, 'timeout') !== false || stripos($msg, 'timed out') !== false) {
                    UtilsGateway::logger()->write("{$label} exception timeout ({$i}/{$max}): " . $msg);
                } else {
                    // Autre exception → stop immédiatement.
                    throw $e;
                }
            }

            // --- Attente exponentielle avant la prochaine tentative ---
            sleep($sleep);
            $sleep *= 2;
        }

        // Après toutes les tentatives → échec final.
        throw new \Exception("{$label} échec après {$max} tentatives (timeouts réseau).");
    }
}
