<?php

declare(strict_types=1);

namespace App\Module\Titles\Service;

use App\Module\Betting\Contract\BettorRankingReaderInterface;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Duels\Contract\RankingReaderInterface;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Games\Contract\CreatorRankingReaderInterface;
use App\Module\Games\Contract\RankedCreator;
use App\Module\Teams\Contract\BattleSurvivor;
use App\Module\Teams\Contract\BattleSurvivorReaderInterface;
use App\Module\Teams\Contract\RankedSlogan;
use App\Module\Teams\Contract\RankedTeam;
use App\Module\Teams\Contract\SloganVoteReaderInterface;
use App\Module\Teams\Contract\TeamPlayer;
use App\Module\Teams\Contract\TeamReaderInterface;
use App\Module\Titles\Contract\RankedSum;
use App\Module\Titles\Contract\RankSumReaderInterface;
use App\Module\Titles\Domain\ScoreLabel;
use App\Module\Titles\Domain\TitleKey;
use App\Module\Titles\Domain\TitleStanding;
use App\Module\Titles\Entity\Title;
use App\Module\Titles\Event\TitleComputed;
use App\Module\Titles\Repository\TitleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Calcule les titres à l'ouverture de la cérémonie (MVP-24,
 * doc/03-flow-partie.md §8), dans l'ordre que les règles de la partie
 * donnent, celui de l'assistant (#281).
 *
 * Il ne recalcule rien lui-même : les classements existent déjà et se
 * lisent par leurs contrats. Son travail est de les **figer** — un classement
 * décerné doit rester celui de l'instant où il l'a été, même si un score se
 * corrige après coup.
 *
 * **Rejouable** : rappelé, il réécrit les mêmes lignes au lieu d'en créer
 * d'autres. Rien ne le rappelle aujourd'hui ; c'est une propriété qu'on
 * tient, pas un recalcul qu'on promet.
 *
 * Le point 1 du §8 — « un marché ouvert à ce stade est annulé et remboursé » —
 * n'est pas repris ici : les marchés d'un duel ou d'un match sont déjà annulés
 * à la fermeture de **leur** phase par les écouteurs des modules concernés.
 */
final readonly class ComputeTitles
{
    /** Ce que le mur montre d'un titre, et donc tout ce qu'on en fige. */
    private const int PODIUM = 5;

    public function __construct(
        private RankingReaderInterface $duels,
        private TeamReaderInterface $teams,
        private BettorRankingReaderInterface $bettors,
        private CreatorRankingReaderInterface $creators,
        private CatalogueReaderInterface $catalogue,
        private RankSumReaderInterface $rankSum,
        private SloganVoteReaderInterface $sloganVotes,
        private BattleSurvivorReaderInterface $battles,
        private ParticipantRepository $participants,
        private TitleRepository $titles,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(Event $event): void
    {
        $this->entityManager->wrapInTransaction(function () use ($event): void {
            $known = [];

            foreach ($this->titles->ofEvent($event) as $title) {
                $known[$title->getKey()->value] = $title;
            }

            $at = new \DateTimeImmutable();
            $position = 0;

            foreach ($event->getRules()->titles as $key) {
                $titleKey = TitleKey::tryFrom($key);

                // Une clé que l'enum ne connaît pas n'a pas de règle : on ne
                // peut rien en décerner, et la cérémonie ne doit pas tomber
                // pour autant.
                if (!$titleKey instanceof TitleKey) {
                    continue;
                }

                $standings = $this->standings($event, $titleKey);

                // Un titre de Noël sans son jeu (pas de vote du slogan, pas de
                // bataille réglée) ne s'enregistre pas (#281).
                if ($titleKey->needsItsGame() && [] === $standings) {
                    continue;
                }

                ++$position;

                $title = $known[$key] ?? new Title($event, $titleKey, $position);
                // Le top 5, figé ici et non tronqué à l'affichage
                // (doc/03-flow-partie.md §8) : le mur montre un podium, et
                // conserver vingt-quatre lignes par titre gonflerait le jsonb
                // de ce que personne ne lira jamais. Sauf le champion absolu
                // (#256) : son tableau montre toute la salle, colonne par
                // colonne.
                if (TitleKey::AbsoluteChampion !== $titleKey) {
                    $standings = \array_slice($standings, 0, self::PODIUM);
                }

                $title->record(
                    $standings,
                    $this->winnerParticipant($standings),
                    $this->winnerTeam($standings),
                    $at,
                );

                $this->entityManager->persist($title);
            }

            $this->entityManager->flush();
        });

        $this->bus->dispatch(new TitleComputed($event->getId()));
    }

    /**
     * @return list<TitleStanding>
     */
    private function standings(Event $event, TitleKey $key): array
    {
        return match ($key) {
            TitleKey::DuelChampion => $this->fromDuels($event),
            TitleKey::TeamChampion => $this->fromTeams($event),
            TitleKey::BestBettor => $this->fromBettors($event),
            TitleKey::BestCreator => $this->fromCreators($event),
            TitleKey::AbsoluteChampion => $this->fromRankSum($event),
            TitleKey::BestSlogan => $this->fromSlogans($event),
            TitleKey::WinnerOfWinners => $this->fromSurvivors($event),
        };
    }

    /**
     * Le dépouillement du vote du slogan (#280), une marche par équipe : son
     * slogan et ses joueurs montent avec elle.
     *
     * @return list<TitleStanding>
     */
    private function fromSlogans(Event $event): array
    {
        return \array_map(
            fn (RankedSlogan $row): TitleStanding => new TitleStanding(
                $row->rank,
                $row->teamName,
                ScoreLabel::votes($row->points),
                null,
                $row->teamId,
                null,
                $this->roster($event, $row->teamId),
                slogan: $row->slogan,
            ),
            $this->sloganVotes->ranking($event),
        );
    }

    /**
     * Le survivant de la dernière bataille réglée (#278) : une seule marche,
     * le joueur, et son équipe couronnée avec lui.
     *
     * @return list<TitleStanding>
     */
    private function fromSurvivors(Event $event): array
    {
        $survivor = $this->battles->survivors($event)[0] ?? null;

        if (!$survivor instanceof BattleSurvivor) {
            return [];
        }

        $game = $this->catalogue->find($event, Uuid::fromString($survivor->gameId))?->name;

        return [new TitleStanding(
            1,
            $survivor->nickname,
            null === $game ? 'Dernier debout' : 'Dernier debout · '.$game,
            $survivor->participantId,
            $survivor->teamId,
            $survivor->avatar,
            game: $game,
            teamName: $survivor->teamName,
        )];
    }

    /**
     * @return list<TitleStanding>
     */
    private function fromDuels(Event $event): array
    {
        return \array_map(
            static fn ($row): TitleStanding => new TitleStanding(
                $row->rank,
                $row->nickname,
                ScoreLabel::points($row->points),
                $row->participantId,
                null,
                $row->avatar,
            ),
            $this->duels->individual($event),
        );
    }

    /**
     * @return list<TitleStanding>
     */
    private function fromTeams(Event $event): array
    {
        return \array_map(
            fn (RankedTeam $row): TitleStanding => new TitleStanding(
                $row->rank,
                $row->name,
                ScoreLabel::points($row->points),
                null,
                $row->teamId,
                null,
                $this->roster($event, $row->teamId),
                \sprintf(
                    '%d match%s gagné%s sur %d',
                    $row->wins,
                    $row->wins > 1 ? 's' : '',
                    $row->wins > 1 ? 's' : '',
                    $row->wins + $row->losses,
                ),
            ),
            $this->teams->ranking($event),
        );
    }

    /**
     * L'équipe entière monte sur la marche (#227) : sa composition est figée
     * ici, le capitaine en tête, pour qu'un joueur déplacé après la cérémonie
     * ne réécrive pas qui a été sacré.
     *
     * @return list<array{name: string, avatar: string, captain: bool}>
     */
    private function roster(Event $event, string $teamId): array
    {
        return \array_map(
            static fn (TeamPlayer $player): array => [
                'name' => $player->nickname,
                'avatar' => $player->avatar,
                'captain' => $player->captain,
            ],
            $this->teams->membersOf($event, $teamId),
        );
    }

    /**
     * @return list<TitleStanding>
     */
    private function fromBettors(Event $event): array
    {
        return \array_map(
            static fn ($row): TitleStanding => new TitleStanding(
                $row->rank,
                $row->nickname,
                ScoreLabel::tokens($row->net),
                $row->participantId,
                null,
                $row->avatar,
            ),
            $this->bettors->bettors($event),
        );
    }

    /**
     * @return list<TitleStanding>
     */
    private function fromCreators(Event $event): array
    {
        return \array_map(
            fn (RankedCreator $row): TitleStanding => new TitleStanding(
                $row->rank,
                $row->nickname,
                ScoreLabel::votes($row->points),
                $row->participantId,
                null,
                $row->avatar,
                game: $this->gameOf($row->participantId),
            ),
            $this->creators->creators($event),
        );
    }

    /** Le jeu qui vaut ses voix au créateur : son écran le nomme (#227). */
    private function gameOf(string $participantId): ?string
    {
        $creator = $this->participants->find(Uuid::fromString($participantId));

        return $creator instanceof Participant ? $this->catalogue->broughtBy($creator)?->name : null;
    }

    /**
     * Le champion absolu, lu par le même lecteur que le desk (#138) : un
     * seul calcul, pour qu'on ne couronne pas ici un autre joueur que celui
     * que le commissaire a vu en tête.
     *
     * @return list<TitleStanding>
     */
    private function fromRankSum(Event $event): array
    {
        return \array_map(
            static fn (RankedSum $row): TitleStanding => new TitleStanding(
                $row->rank,
                $row->nickname,
                \sprintf(
                    'somme %d · duels %d · équipe %d · paris %d · créateurs %d',
                    $row->total,
                    $row->duels,
                    $row->team,
                    $row->bettors,
                    $row->creators,
                ),
                $row->participantId,
                null,
                $row->avatar,
                breakdown: [
                    self::cell('duels', $row->duels, ScoreLabel::points($row->duelPoints, short: true)),
                    self::cell('team', $row->team, null === $row->teamPoints ? null : ScoreLabel::points($row->teamPoints, short: true)),
                    self::cell('bettors', $row->bettors, null === $row->bettorNet ? null : ScoreLabel::tokens($row->bettorNet)),
                    self::cell('creators', $row->creators, null === $row->creatorPoints ? null : ScoreLabel::votes($row->creatorPoints, short: true)),
                ],
                total: $row->total,
            ),
            $this->rankSum->ranking($event),
        );
    }

    /**
     * Une case du tableau du champion absolu (#256) : la place qui entre dans
     * la somme, et le score qui l'explique, mis en mots ici pour être figé tel
     * que la salle le lira.
     *
     * @return array{trophy: string, rank: int, score: string|null, absent: bool}
     */
    private static function cell(string $trophy, int $rank, ?string $score): array
    {
        return [
            'trophy' => $trophy,
            'rank' => $rank,
            'score' => $score,
            'absent' => null === $score,
        ];
    }

    /**
     * @param list<TitleStanding> $standings
     */
    private function winnerParticipant(array $standings): ?Participant
    {
        $winner = $standings[0] ?? null;

        if (null === $winner?->participantId) {
            return null;
        }

        return $this->participants->find(Uuid::fromString($winner->participantId));
    }

    /**
     * @param list<TitleStanding> $standings
     */
    private function winnerTeam(array $standings): ?Uuid
    {
        $winner = $standings[0] ?? null;

        if (null === $winner?->teamId) {
            return null;
        }

        return Uuid::fromString($winner->teamId);
    }
}
