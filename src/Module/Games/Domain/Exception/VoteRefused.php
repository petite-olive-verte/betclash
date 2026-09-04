<?php

declare(strict_types=1);

namespace App\Module\Games\Domain\Exception;

/**
 * Un refus opposé au votant, et sa raison en français (MVP-23,
 * doc/10-securite.md §2).
 *
 * Comme `BetRefused`, ce n'est pas un incident : c'est une règle du scrutin
 * qui s'applique, et le message est fait pour être montré tel quel sur le
 * téléphone.
 */
final class VoteRefused extends \RuntimeException
{
    public static function noOpenBallot(): self
    {
        return new self('Aucun scrutin n\'est ouvert.');
    }

    public static function participantInactive(): self
    {
        return new self('Tu n\'es plus dans la partie.');
    }

    public static function ownGame(string $name): self
    {
        return new self(\sprintf('« %s » est ton jeu : on ne vote pas pour le sien.', $name));
    }

    public static function gameOutOfScope(): self
    {
        return new self('Ce jeu n\'est pas soumis à ce vote.');
    }
}
