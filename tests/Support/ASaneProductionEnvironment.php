<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * L'installation de production telle que le porteur du projet l'aura renseignée
 * (MVP-25, #26) : de vrais secrets, une adresse publique en HTTPS, et les trois
 * clés Mercure alimentées d'une seule valeur.
 *
 * Une seule source pour les deux seams : la classe pure la reçoit en argument,
 * la commande console la trouve dans l'environnement du processus. Les deux
 * doivent juger la même installation, sans quoi l'un pourrait passer au vert
 * sur une installation que l'autre refuse.
 */
trait ASaneProductionEnvironment
{
    /** @return array<string, string> */
    protected static function aSaneProductionEnvironment(): array
    {
        return [
            'APP_ENV' => 'prod',
            'APP_SECRET' => 'e7b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5',
            'BETCLASH_STAFF_PASSWORD' => 'un-vrai-mot-de-passe',
            'BETCLASH_MASTER_TOKEN' => 'un-vrai-jeton-de-mur',
            'DATABASE_URL' => 'postgresql://betclash:s3cr3t@database:5432/betclash?serverVersion=16&charset=utf8',
            'DEFAULT_URI' => 'https://betclash.app',
            'MERCURE_URL' => 'http://localhost/.well-known/mercure',
            'MERCURE_PUBLIC_URL' => 'https://betclash.app/.well-known/mercure',
            'MERCURE_JWT_SECRET' => 'une-vraie-cle-mercure',
            'MERCURE_PUBLISHER_JWT_KEY' => 'une-vraie-cle-mercure',
            'MERCURE_SUBSCRIBER_JWT_KEY' => 'une-vraie-cle-mercure',
            'MAILER_DSN' => 'smtp://relais.exemple.fr:587',
            'MAILER_FROM' => 'BetClash <connexion@betclash.app>',
            'BETCLASH_FEEDBACK_GITHUB_TOKEN' => 'github_pat_un-vrai-jeton',
            'BETCLASH_FEEDBACK_GITHUB_REPOSITORY' => 'petite-olive-verte/betclash',
        ];
    }
}
