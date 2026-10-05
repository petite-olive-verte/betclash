<?php

declare(strict_types=1);

namespace App\Shared\Ops;

use Symfony\Component\Dotenv\Dotenv;

/**
 * Ce que la production exige avant de servir la première requête (MVP-25, #26).
 *
 * La règle n'est pas une heuristique : chaque variable du `.env` versionné est
 * classée « doit changer » ou « peut rester », et la comparaison se fait contre
 * la valeur d'exemple de ce fichier. Une variable qu'on ajouterait plus tard
 * sans la classer fait échouer la vérification, plutôt que de passer au travers.
 */
final readonly class ProductionReadiness
{
    /** Les variables dont la valeur d'exemple n'a rien à faire en production. */
    public const array MUST_DIFFER = [
        'APP_ENV',
        'APP_SECRET',
        'BETCLASH_STAFF_PASSWORD',
        'BETCLASH_MASTER_TOKEN',
        'DATABASE_URL',
        'DEFAULT_URI',
        'MERCURE_URL',
        'MERCURE_PUBLIC_URL',
        'MERCURE_JWT_SECRET',
    ];

    /**
     * Les deux noms que le hub Mercure embarqué dans FrankenPHP lit côté Caddy.
     * Symfony, lui, ne lit que `MERCURE_JWT_SECRET` : les trois doivent
     * coïncider, sinon les jetons d'abonnement sont signés pour rien.
     */
    public const array MERCURE_HUB_KEYS = [
        'MERCURE_PUBLISHER_JWT_KEY',
        'MERCURE_SUBSCRIBER_JWT_KEY',
    ];

    /** Les deux adresses que le téléphone d'un joueur ouvre vraiment. */
    public const array PUBLIC_URLS = [
        'DEFAULT_URI',
        'MERCURE_PUBLIC_URL',
    ];

    /** Les variables dont la valeur d'exemple convient telle quelle en production. */
    public const array MAY_KEEP = [
        'APP_SHARE_DIR',
        'MESSENGER_TRANSPORT_DSN',
        // Sans relais, la salle joue quand même : seuls les liens de connexion
        // de l'organisateur ne partent pas. Un avertissement, pas un refus.
        'MAILER_DSN',
        'MAILER_FROM',
        // Sans jeton, « Un bug, une idée ? » est éteint (#249) : la partie
        // joue sans. Un avertissement, pas un refus.
        'BETCLASH_FEEDBACK_GITHUB_TOKEN',
        'BETCLASH_FEEDBACK_GITHUB_REPOSITORY',
    ];

    /**
     * Les valeurs d'exemple du `.env` versionné, telles que la vérification les
     * compare. Le parseur de Symfony rend un tableau sans type : il est réduit
     * ici, une fois pour toutes, aux seules paires de chaînes.
     *
     * @return array<string, string>
     */
    public static function sampleOf(string $dotenv): array
    {
        $sample = [];

        foreach ((new Dotenv())->parse($dotenv) as $name => $value) {
            if (\is_string($name) && \is_string($value)) {
                $sample[$name] = $value;
            }
        }

        return $sample;
    }

    /**
     * @param array<string, string>     $effective       l'environnement tel que le conteneur Symfony le résout
     * @param array<string, string>     $sample          les valeurs d'exemple du `.env` versionné
     * @param list<string>              $declaredImports les entrées de `importmap.php`
     * @param array<string, mixed>|null $compiledImports la table d'imports compilée dans l'image, `null` si absente
     *
     * @return list<ReadinessFinding>
     */
    public static function inspect(
        array $effective,
        array $sample,
        array $declaredImports,
        ?array $compiledImports,
    ): array {
        $findings = [];

        foreach (\array_keys($sample) as $name) {
            if (\in_array($name, self::MUST_DIFFER, true) || \in_array($name, self::MAY_KEEP, true)) {
                continue;
            }

            $findings[] = ReadinessFinding::error(\sprintf(
                '%s est dans le .env du dépôt mais n\'est classée ni « doit changer » ni « peut rester » : complète ProductionReadiness.',
                $name,
            ));
        }

        foreach (self::MUST_DIFFER as $name) {
            if (!\array_key_exists($name, $sample)) {
                continue;
            }

            $value = $effective[$name] ?? '';

            if ('' === $value) {
                $findings[] = ReadinessFinding::error(\sprintf(
                    '%s n\'est pas renseignée : une variable sensible vide n\'est pas moins dangereuse que la valeur d\'exemple.',
                    $name,
                ));
                continue;
            }

            if ($value === $sample[$name]) {
                $findings[] = ReadinessFinding::error(\sprintf(
                    '%s vaut encore la valeur d\'exemple du dépôt.',
                    $name,
                ));
            }
        }

        foreach (self::MERCURE_HUB_KEYS as $name) {
            if (($effective[$name] ?? '') !== ($effective['MERCURE_JWT_SECRET'] ?? '')) {
                $findings[] = ReadinessFinding::error(\sprintf(
                    '%s diffère de MERCURE_JWT_SECRET : le hub embarqué et Symfony ne signeraient pas les mêmes jetons.',
                    $name,
                ));
            }
        }

        if ('prod' !== ($effective['APP_ENV'] ?? '')) {
            $findings[] = ReadinessFinding::error(
                'APP_ENV ne vaut pas prod : l\'image servirait du code de développement.',
            );
        }

        foreach (self::PUBLIC_URLS as $name) {
            if (\str_starts_with($effective[$name] ?? '', 'http://')) {
                $findings[] = ReadinessFinding::warning(\sprintf(
                    '%s est en clair : le cookie de session partira sans Secure (doc/10-securite.md §1) et le navigateur bloquera le direct en contenu mixte.',
                    $name,
                ));
            }
        }

        if (\str_starts_with($effective['MAILER_DSN'] ?? 'null://', 'null://')) {
            $findings[] = ReadinessFinding::warning(
                'MAILER_DSN ne mène nulle part : les organisateurs ne recevront pas leur lien de connexion (#169). La salle, elle, joue sans.',
            );
        }

        if ('' === ($effective['BETCLASH_FEEDBACK_GITHUB_TOKEN'] ?? '')) {
            $findings[] = ReadinessFinding::warning(
                'BETCLASH_FEEDBACK_GITHUB_TOKEN est vide : « Un bug, une idée ? » est éteint, les joueurs ne peuvent rien signaler (#249).',
            );
        }

        if (null === $compiledImports) {
            $findings[] = ReadinessFinding::error(
                'public/assets/importmap.json est absent : l\'image a été construite sans compiler les assets, l\'application servirait ses écrans sans JavaScript.',
            );

            return $findings;
        }

        foreach ($declaredImports as $name) {
            if (!\array_key_exists($name, $compiledImports)) {
                $findings[] = ReadinessFinding::error(\sprintf(
                    '%s est déclaré dans importmap.php mais absent de la table compilée : le téléchargement des paquets distants a échoué au build.',
                    $name,
                ));
            }
        }

        return $findings;
    }
}
