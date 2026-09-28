<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Mercure\Update;

/**
 * Le hub des tests fonctionnels : il retient ce qu'on publie au lieu de
 * l'envoyer (doc/07-temps-reel.md §8). Tout le reste — l'URL publique, la
 * fabrique de jetons d'abonnement — est délégué au vrai hub, pour que le
 * cookie délivré aux écrans reste celui de production.
 *
 * Le registre est statique à dessein : le client de test redémarre le noyau
 * entre deux requêtes, et l'espion avec lui. Chaque cas de test le remet à
 * zéro par `forget()`, qui relève au passage un hub qu'on avait fait tomber.
 */
final class SpyHub implements HubInterface
{
    /** @var list<Update> */
    private static array $published = [];

    /**
     * Le hub refuse-t-il de publier ? C'est la seule manière d'obtenir en test
     * la panne que `/health` doit voir (MVP-28, #29) : un hub qui accepte la
     * connexion et rejette la publication, ou dont la clé est désaccordée.
     */
    private static bool $breaks = false;

    public function __construct(private readonly HubInterface $hub)
    {
    }

    public function getPublicUrl(): string
    {
        return $this->hub->getPublicUrl();
    }

    public function getFactory(): ?TokenFactoryInterface
    {
        return $this->hub->getFactory();
    }

    public function getProtocolVersion(): ProtocolVersion
    {
        return $this->hub->getProtocolVersion();
    }

    public function getCookieName(): string
    {
        return $this->hub->getCookieName();
    }

    public function publish(Update $update): string
    {
        if (self::$breaks) {
            throw new \RuntimeException('Le hub espion refuse de publier.');
        }

        self::$published[] = $update;

        return 'espion-'.\count(self::$published);
    }

    /**
     * Ce qui est parti sur un canal, dans l'ordre de publication.
     *
     * @return list<Update>
     */
    public static function on(string $topic): array
    {
        return \array_values(\array_filter(
            self::$published,
            static fn (Update $update): bool => \in_array($topic, $update->getTopics(), true),
        ));
    }

    /** Le hub tombe : toute publication échoue jusqu'au prochain `forget()`. */
    public static function breaks(): void
    {
        self::$breaks = true;
    }

    public static function forget(): void
    {
        self::$published = [];
        self::$breaks = false;
    }
}
