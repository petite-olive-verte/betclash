<?php

declare(strict_types=1);

namespace App\Module\Duels\Service;

use App\Module\Core\Entity\Event;
use App\Module\Duels\Domain\Exception\InvalidRound;
use App\Module\Duels\Repository\RoundRepository;
use App\Module\Games\Contract\CatalogueEntry;
use App\Module\Games\Contract\CatalogueReaderInterface;

/**
 * Les jeux qu'il reste à jouer (MVP-13b, #99) : le catalogue des duels, moins
 * ceux qu'un tour porte déjà.
 *
 * Un jeu ne se joue qu'une fois, et il ne donne qu'**un** tour depuis MVP-13d
 * (#133) : le catalogue borne les jeux, et donc les tours. Cette liste est ce
 * que le desk propose à chaque tour, et ce qui **refuse** un jeu déjà servi.
 * C'est la seule autorité sur le sujet — `GenerateRound` le choisit par elle, et
 * `PublishRound` relit par elle l'aperçu qui a vieilli en session.
 *
 * Un tour publié consomme son jeu **définitivement**, même si tous ses duels
 * finissent annulés : c'est ce qui rend vraie la limite « autant de tours que
 * de jeux » (ADR-018), et l'annulation ne rend pas le jeu.
 */
final readonly class UnplayedGames
{
    /** Les deux raisons de ne pas pouvoir générer de tour, écrites pour le desk. */
    private const string NO_CATALOGUE = 'Aucun jeu de duel n\'est retenu au catalogue : ajoute-en depuis la section « Les jeux ».';

    private const string ALL_PLAYED = 'Tous les jeux du catalogue ont été joués : le samedi est terminé.';

    public function __construct(
        private RoundRepository $rounds,
        private CatalogueReaderInterface $catalogue,
    ) {
    }

    /**
     * Dans l'ordre du catalogue : le commissaire retrouve sa liste à la même
     * place d'un tour au suivant.
     *
     * @return list<CatalogueEntry>
     */
    public function of(Event $event): array
    {
        $played = $this->played($event);

        return \array_values(\array_filter(
            $this->catalogue->forDuels($event),
            static fn (CatalogueEntry $game): bool => !isset($played[$game->id->toRfc4122()]),
        ));
    }

    /**
     * Ce qui empêche de générer un tour, s'il y a quelque chose : un catalogue
     * de duel vide, ou un catalogue entièrement joué.
     *
     * La phrase est la même que celle du refus, et c'est le but : le desk
     * l'affiche à la place du formulaire, et rien ne l'oblige à la réécrire de
     * son côté. Deux formulations d'une même situation finiraient par diverger ;
     * celle-ci n'a qu'une source.
     */
    public function obstacle(Event $event): ?string
    {
        if ([] === $this->catalogue->forDuels($event)) {
            return self::NO_CATALOGUE;
        }

        if ([] === $this->of($event)) {
            return self::ALL_PLAYED;
        }

        return null;
    }

    /**
     * Le jeu demandé, s'il est jouable maintenant — sinon un refus lisible.
     *
     * Quatre situations, quatre messages, parce que quatre gestes différents en
     * sortent : ajouter un jeu au catalogue, passer au dimanche, choisir un
     * autre jeu de la liste, ou régénérer l'aperçu. L'obstacle passe avant
     * l'identifiant : quand il ne reste aucun jeu, le jeu demandé n'a plus
     * d'importance.
     *
     * `$gameId` nul veut dire « le premier de la liste », celui que le
     * formulaire du desk propose par défaut : l'appelant qui ne nomme pas de jeu
     * demande le prochain, il ne demande pas n'importe lequel.
     */
    public function refuseUnlessPlayable(Event $event, ?string $gameId): CatalogueEntry
    {
        $obstacle = $this->obstacle($event);

        if (null !== $obstacle) {
            throw new InvalidRound($obstacle);
        }

        if (null === $gameId) {
            return $this->of($event)[0];
        }

        foreach ($this->of($event) as $game) {
            if ($game->id->toRfc4122() === $gameId) {
                return $game;
            }
        }

        foreach ($this->catalogue->forDuels($event) as $game) {
            if ($game->id->toRfc4122() === $gameId) {
                throw new InvalidRound('Ce jeu a déjà été joué : choisis-en un autre dans la liste.');
            }
        }

        throw new InvalidRound('Ce jeu n\'est plus au catalogue des duels : choisis-en un autre dans la liste.');
    }

    /** @return array<string, true> */
    private function played(Event $event): array
    {
        $played = [];

        foreach ($this->rounds->of($event) as $round) {
            $played[$round->getGameId()->toRfc4122()] = true;
        }

        return $played;
    }
}
