<?php

declare(strict_types=1);

namespace App\Module\Duels\Contract;

use App\Module\Duels\Domain\DuelStatus;

/**
 * Le duel d'un joueur, tourné de son côté (MVP-16, artboards « Joueur · Ton
 * duel annoncé », « ...en cours », « ...terminé »).
 *
 * Il est **orienté** : `legs` sont ses manches à lui, `opponentLegs` celles
 * d'en face, et l'écran n'a plus à se demander s'il est le camp A ou le camp
 * B. C'est ce qui permet au fragment d'être rendu une fois pour lui et poussé
 * sur son canal privé — les deux joueurs d'un même duel ne lisent pas le même
 * score.
 *
 * Il porte aussi son propre avatar : le fragment poussé arrive sans page
 * autour de lui, donc sans rien d'autre à quoi se raccrocher.
 *
 * Ce qui n'y est pas — les cotes de son marché, le rang de l'adversaire — est
 * coupé de cet écran par le MVP, pas oublié (doc/13-tickets.md §5).
 */
final readonly class PlayerDuel
{
    public function __construct(
        public DuelStatus $status,
        public int $round,
        public string $avatar,
        public ?string $opponent,
        public ?string $opponentAvatar,
        public ?string $game,
        public ?string $table,
        public int $legs,
        public int $opponentLegs,
        public int $legsToWin,
        public bool $won,
        public int $points,
        public int $tokens,
    ) {
    }

    /**
     * Ce duel attend-il encore le joueur — annoncé, ou en cours ?
     *
     * C'est ce qui sépare un duel qui **appelle** son joueur à une table d'un
     * duel qui n'a plus qu'un verdict à montrer. Le prédicat vit ici plutôt
     * que chez le lecteur : `DuelStatus` est du domaine de Duels, et un module
     * n'importe d'un autre que ses évènements et ses contrats
     * (doc/01-architecture.md §3.4).
     */
    public function isLive(): bool
    {
        return \in_array($this->status, [DuelStatus::Announced, DuelStatus::Running], true);
    }

    /**
     * La manche qui vient est-elle la dernière, quel que soit son vainqueur ?
     * C'est ce que l'écran annonce sous le score : « manche décisive en
     * cours ».
     */
    public function isDecisive(): bool
    {
        return $this->legs + 1 >= $this->legsToWin && $this->opponentLegs + 1 >= $this->legsToWin;
    }
}
