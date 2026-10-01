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
 * Il porte aussi, depuis #184, ce que l'artboard « Ton duel annoncé » met sous
 * les yeux du joueur avant qu'il aille à sa table : le rang et les points de
 * son adversaire, et la règle du jeu. Les cotes de son marché n'y sont pas :
 * Duels ne les connaît pas, c'est Core qui les pose à côté.
 *
 * Le joker s'y lit des deux côtés, et il faut les deux (#135) : le joueur qui
 * **tient** le joker en joue deux ce tour-là et doit savoir lequel compte pour
 * lui, et celui qui **l'affronte** doit savoir que son adversaire joue sans
 * enjeu.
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
        public ?int $position,
        public int $legs,
        public int $opponentLegs,
        public int $legsToWin,
        public bool $won,
        public int $points,
        public int $tokens,
        /** Le joueur qui regarde tient-il le joker de ce duel-là ? Alors il ne compte pas pour lui (#135). */
        public bool $holdsJoker = false,
        /** Son adversaire tient-il le joker ? Alors ce duel compte pour lui seul (#135). */
        public bool $opponentHoldsJoker = false,
        /** L'identifiant du duel, pour que Core y retrouve son marché. */
        public ?string $duelId = null,
        /** Le camp du joueur en base, `a` ou `b` : l'orientation des parts du marché, qui partent à toute la salle. */
        public string $side = 'a',
        public ?int $opponentRank = null,
        public ?int $opponentPoints = null,
        public string $gameRules = '',
        public string $gameWinCondition = '',
        /** Le joueur s'est-il signalé à sa table ? Et son adversaire ? (#185) */
        public bool $ready = false,
        public bool $opponentReady = false,
        /** Le code de la partie : le fragment poussé n'a pas de page autour pour le lui donner. */
        public string $eventCode = '',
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
