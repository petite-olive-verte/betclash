<?php

declare(strict_types=1);

namespace App\Shared\Ops;

use App\Shared\Realtime\Topic;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Les deux sondes derrière `/health` (MVP-28, #29) : est-ce que la base répond,
 * est-ce que le hub accepte encore nos publications.
 *
 * La sonde de la base est un `SELECT 1`, et rien de plus : `doc/09-ci-cd.md`
 * §3.4 demande de vérifier la base, pas le schéma. Une sonde de schéma
 * choisirait une table — l'ops se coupleraient au modèle — et rendrait rouge
 * l'intervalle entre le démarrage du conteneur et les migrations, que §3
 * enchaîne dans cet ordre.
 *
 * La sonde du hub **publie vraiment**, sur un canal hors évènement. C'est
 * publier qui doit marcher le jour J : une clé désaccordée ou un module
 * Mercure absent de la configuration sont précisément les pannes qu'une
 * simple réponse HTTP ne verrait pas, le hub vivant en production dans le
 * même processus que PHP. Elle n'emprunte pas `Shared\Realtime\Publish`, qui
 * rend un fragment Twig pour un fait de domaine : ce n'en est pas un.
 *
 * Ce qu'une panne raconte reste au journal. La route est publique, sa charge
 * utile ne nomme que la sonde fautive (doc/10-securite.md).
 */
final readonly class HealthCheck
{
    /** Le battement publié : il n'a rien à porter, seule sa remise compte. */
    private const string HEARTBEAT = 'betclash';

    public function __construct(
        private Connection $database,
        private HubInterface $hub,
        private LoggerInterface $logger,
    ) {
    }

    public function report(): HealthReport
    {
        return HealthReport::of([
            'database' => $this->probe('database', fn () => $this->database->fetchOne('SELECT 1')),
            'mercure' => $this->probe('mercure', fn () => $this->hub->publish(new Update(
                Topic::health(),
                self::HEARTBEAT,
                Topic::isPrivate(Topic::health()),
            ))),
        ]);
    }

    /**
     * Une sonde ne laisse rien passer : ce qu'elle attrape devient un `ko`
     * dans le rapport et une ligne au journal, jamais une erreur 500 — une
     * route de surveillance qui tombe avec ce qu'elle surveille n'apprend
     * rien à personne.
     */
    private function probe(string $name, callable $probe): bool
    {
        try {
            $probe();

            return true;
        } catch (\Throwable $failure) {
            $this->logger->error('La sonde {probe} de /health a échoué : {reason}', [
                'probe' => $name,
                'reason' => $failure->getMessage(),
                'exception' => $failure,
            ]);

            return false;
        }
    }
}
