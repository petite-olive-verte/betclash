<?php

declare(strict_types=1);

namespace App\Module\Duels\Domain;

/**
 * Un tour de la simulation : le classement tel qu'il était au moment
 * d'apparier, et l'appariement qui en est sorti. Le classement est gardé parce
 * que c'est lui qui dit si le suisse fait bien son travail — un adversaire
 * proche en rang (doc/08-appariement-suisse.md §7).
 */
final readonly class SimulatedRound
{
    /**
     * @param list<Standing> $standings du premier au dernier, avant le tour
     */
    public function __construct(
        public int $number,
        public array $standings,
        public Pairing $pairing,
    ) {
    }

    /** Le rang d'un joueur avant ce tour, à partir de 1. */
    public function rankOf(string $participantId): int
    {
        foreach ($this->standings as $index => $standing) {
            if ($standing->participantId === $participantId) {
                return $index + 1;
            }
        }

        return \count($this->standings);
    }

    /** L'écart de rang entre les deux joueurs d'un duel. */
    public function rankDistance(PairedDuel $duel): int
    {
        return \abs($this->rankOf($duel->a) - $this->rankOf($duel->b));
    }
}
