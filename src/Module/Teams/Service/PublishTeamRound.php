<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Teams\Domain\Exception\InvalidTeamRound;
use App\Module\Teams\Domain\TeamRoundPreview;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamBattle;
use App\Module\Teams\Entity\TeamMatch;
use App\Module\Teams\Entity\TeamRound;
use App\Module\Teams\Event\TeamBattleAnnounced;
use App\Module\Teams\Event\TeamMatchAnnounced;
use App\Module\Teams\Repository\TeamMatchRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Repository\TeamRoundRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Publier l'aperçu : le tour d'équipes, son jeu et ses matchs entrent en base,
 * et la salle l'apprend (#148, doc/03-flow-partie.md §6).
 *
 * C'est ici, et nulle part ailleurs, qu'un match d'équipe naît. Chacun part
 * `announced` et emporte son `TeamMatchAnnounced`, qui l'annonce aux
 * téléphones. Son marché, lui, n'ouvre plus ici : il attend le moment des
 * paris, que le desk ouvre match par match (`OpenTeamMatchBets`, #294), et il
 * ferme au coup d'envoi.
 *
 * Tout est écrit dans une transaction : un tour à moitié publié laisserait
 * des équipes sans match et des marchés sans sujet.
 */
final readonly class PublishTeamRound
{
    public const string GESTURE = 'de publier un tour d\'équipes';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SundayPhase $sunday,
        private TeamRoundRepository $rounds,
        private UnplayedTeamGames $unplayedGames,
        private TeamRepository $teams,
        private TeamMatchRepository $matches,
        private MessageBusInterface $bus,
        private CatalogueReaderInterface $catalogue,
    ) {
    }

    public function __invoke(Event $event, TeamRoundPreview $preview): TeamRound
    {
        $phase = $this->sunday->refuseUnlessOpen($event, self::GESTURE);

        if ($this->rounds->lastNumber($event) >= $preview->number) {
            throw new InvalidTeamRound(\sprintf('Le tour %d est déjà publié. Régénère l\'aperçu.', $preview->number));
        }

        // L'aperçu a vécu en session entre les deux gestes : un second onglet
        // a pu prendre le jeu depuis qu'on l'a choisi.
        $this->unplayedGames->refuseUnlessPlayable($event, $preview->game->id->toRfc4122());

        $teams = $this->teamsById($event);

        foreach ($preview->pairing->matches as $pairing) {
            if (!isset($teams[$pairing->a], $teams[$pairing->b])) {
                throw new InvalidTeamRound('Une équipe de l\'aperçu n\'existe plus. Régénère le tour.');
            }
        }
        $legsToWin = $event->getRules()->teams->legsToWin;
        // Le jeu se lit au catalogue, qui est la source de ses réglages
        // (#276, #277) : son mode de score se copie sur chaque match.
        $entry = $this->catalogue->find($event, $preview->game->id);
        $scoring = $entry->scoring ?? ScoringMode::Legs;
        $opensBets = $entry->opensBets ?? true;
        // L'ordre de passage se compte sur la phase, d'un tour au suivant :
        // c'est lui que le greffier suit et que `TeamMatchFocus` trie.
        $played = $this->matches->lastNumber($phase);

        // Un jeu au dernier survivant ne s'apparie pas : toutes les équipes
        // jouent une seule bataille, sans marché (#278).
        if ($scoring->isLastStanding()) {
            return $this->publishBattle($event, $phase, $preview);
        }

        $round = $this->entityManager->wrapInTransaction(
            static function (EntityManagerInterface $entityManager) use ($phase, $preview, $teams, $legsToWin, $played, $scoring, $opensBets): TeamRound {
                $round = new TeamRound($phase, $preview->number, $preview->game->id);
                $entityManager->persist($round);

                foreach ($preview->pairing->matches as $pairing) {
                    $entityManager->persist(new TeamMatch(
                        $phase,
                        $played + $pairing->number,
                        $teams[$pairing->a],
                        $teams[$pairing->b],
                        $preview->game->id,
                        $legsToWin,
                        $round,
                        $pairing->relaxations,
                        $scoring,
                        $opensBets,
                    ));
                }

                $entityManager->flush();

                return $round;
            },
        );

        foreach ($round->getMatches() as $match) {
            $this->bus->dispatch(new TeamMatchAnnounced(
                $match->getId(),
                $event->getId(),
                $match->getTeamA()->getId(),
                $match->getTeamA()->getName(),
                $match->getTeamB()->getId(),
                $match->getTeamB()->getName(),
            ));
        }

        return $round;
    }

    private function publishBattle(Event $event, Phase $phase, TeamRoundPreview $preview): TeamRound
    {
        $round = $this->entityManager->wrapInTransaction(
            static function (EntityManagerInterface $entityManager) use ($phase, $preview): TeamRound {
                $round = new TeamRound($phase, $preview->number, $preview->game->id);
                $entityManager->persist($round);
                $entityManager->persist(new TeamBattle($round));
                $entityManager->flush();

                return $round;
            },
        );

        $battle = $round->getBattle();
        \assert($battle instanceof TeamBattle);
        $this->bus->dispatch(new TeamBattleAnnounced($battle->getId(), $event->getId()));

        return $round;
    }

    /**
     * @return array<string, Team>
     */
    private function teamsById(Event $event): array
    {
        $teams = [];

        foreach ($this->teams->ofEvent($event) as $team) {
            $teams[$team->getId()->toRfc4122()] = $team;
        }

        return $teams;
    }
}
