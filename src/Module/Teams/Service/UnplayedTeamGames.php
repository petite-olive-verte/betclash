<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Entity\Event;
use App\Module\Games\Contract\CatalogueEntry;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Teams\Domain\Exception\InvalidTeamRound;
use App\Module\Teams\Repository\TeamRoundRepository;

/**
 * Les jeux d'équipe qu'il reste à jouer (#148) : le catalogue d'équipe, moins
 * ceux qu'un tour d'équipes porte déjà.
 *
 * Le pendant de `Duels\Service\UnplayedGames`, et la seule autorité sur le jeu
 * d'un tour d'équipes : `GenerateTeamRound` le choisit par elle, et
 * `PublishTeamRound` relit par elle l'aperçu qui a vieilli en session.
 *
 * Un jeu est consommé **par format**. Ce service ne lit que les tours
 * d'équipes et le catalogue d'équipe, qui ne partagent aucun jeu avec le
 * samedi depuis #149. Un tour publié consomme son jeu pour de bon, même si tous ses
 * matchs finissent annulés (ADR-018 item 1).
 */
final readonly class UnplayedTeamGames
{
    /** Les deux raisons de ne pas pouvoir générer de tour, écrites pour le desk. */
    private const string NO_CATALOGUE = 'Aucun jeu d\'équipe n\'est retenu au catalogue : ajoute-en depuis la section « Les jeux ».';

    private const string ALL_PLAYED = 'Tous les jeux d\'équipe du catalogue ont été joués : les matchs d\'équipe sont terminés.';

    public function __construct(
        private TeamRoundRepository $rounds,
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
            $this->catalogue->forTeams($event),
            static fn (CatalogueEntry $game): bool => !isset($played[$game->id->toRfc4122()]),
        ));
    }

    /**
     * Ce qui empêche de générer un tour, s'il y a quelque chose : un catalogue
     * d'équipe vide, ou entièrement joué. La phrase est celle du refus, pour
     * que le desk l'affiche sans la réécrire.
     */
    public function obstacle(Event $event): ?string
    {
        if ([] === $this->catalogue->forTeams($event)) {
            return self::NO_CATALOGUE;
        }

        if ([] === $this->of($event)) {
            return self::ALL_PLAYED;
        }

        return null;
    }

    /**
     * Le jeu demandé, s'il est jouable maintenant. Sinon un refus lisible.
     *
     * `$gameId` nul veut dire « le premier de la liste », celui que le
     * formulaire du desk propose par défaut.
     */
    public function refuseUnlessPlayable(Event $event, ?string $gameId): CatalogueEntry
    {
        $obstacle = $this->obstacle($event);

        if (null !== $obstacle) {
            throw new InvalidTeamRound($obstacle);
        }

        if (null === $gameId) {
            return $this->of($event)[0];
        }

        foreach ($this->of($event) as $game) {
            if ($game->id->toRfc4122() === $gameId) {
                return $game;
            }
        }

        foreach ($this->catalogue->forTeams($event) as $game) {
            if ($game->id->toRfc4122() === $gameId) {
                throw new InvalidTeamRound('Ce jeu a déjà été joué en équipe : choisis-en un autre dans la liste.');
            }
        }

        throw new InvalidTeamRound('Ce jeu n\'est pas au catalogue des jeux d\'équipe : choisis-en un autre dans la liste.');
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
