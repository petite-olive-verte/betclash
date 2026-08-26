<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;

/**
 * Le bus des tests fonctionnels : il retient les évènements de domaine qui
 * passent, sans rien changer à leur route.
 *
 * Un module publie des évènements bien avant que quiconque les écoute
 * (doc/01-architecture.md §3) : sans cet espion, `MarketSettled` pourrait
 * partir avec le mauvais identifiant pendant trois tickets sans que rien ne
 * le dise.
 *
 * Le registre est statique pour la même raison que celui de `SpyHub` : le
 * noyau redémarre entre deux requêtes du client de test.
 */
final class SpyBus implements MiddlewareInterface
{
    /** @var list<object> */
    private static array $passes = [];

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        self::$passes[] = $envelope->getMessage();

        return $stack->next()->handle($envelope, $stack);
    }

    /**
     * Les évènements d'un type donné, dans l'ordre où ils sont passés.
     *
     * @template T of object
     *
     * @param class-string<T> $classe
     *
     * @return list<T>
     *
     * @phpstan-impure le registre bouge entre deux appels : c'est tout l'objet
     */
    public static function de(string $classe): array
    {
        return \array_values(\array_filter(
            self::$passes,
            static fn (object $message): bool => $message instanceof $classe,
        ));
    }

    public static function oublie(): void
    {
        self::$passes = [];
    }
}
