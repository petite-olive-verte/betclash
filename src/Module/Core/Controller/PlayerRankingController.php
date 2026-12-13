<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Betting\Contract\BettorRankingReaderInterface;
use App\Module\Betting\Contract\RankedBettor;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Service\EventFinder;
use App\Module\Duels\Contract\RankedPlayer;
use App\Module\Duels\Contract\RankingReaderInterface;
use App\Module\Games\Contract\CreatorRankingReaderInterface;
use App\Module\Teams\Contract\RankedTeam;
use App\Module\Teams\Contract\TeamReaderInterface;
use App\Module\Titles\Contract\CeremonyReaderInterface;
use App\Shared\Realtime\Subscription;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * La page « Classements » du téléphone (MVP-17, artboard « Joueur ·
 * Classements »).
 *
 * Quatre classements au plus : celui des créateurs n'apparaît qu'au premier
 * scrutin dépouillé, celui des équipes qu'une fois un match du dimanche réglé
 * — une pastille morte est un mensonge (MVP-21, MVP-23).
 *
 * Core compose, comme il le fait déjà pour « ton duel » : l'individuel vient
 * d'un contrat de Duels, les parieurs d'un contrat de Betting, les créateurs
 * d'un contrat de Games, et aucun de ces modules n'apprend l'existence des
 * autres (doc/01-architecture.md §3.4).
 */
final class PlayerRankingController extends AbstractController
{
    public function __construct(
        private readonly EventFinder $events,
        private readonly Subscription $subscription,
        private readonly RankingReaderInterface $rankings,
        private readonly BettorRankingReaderInterface $bettors,
        private readonly CreatorRankingReaderInterface $creators,
        private readonly TeamReaderInterface $teams,
        private readonly CeremonyReaderInterface $ceremony,
    ) {
    }

    #[Route('/e/{code}/rankings', name: 'player_rankings', requirements: ['code' => '[A-Za-z0-9_-]{1,16}'], methods: ['GET'])]
    public function __invoke(string $code, Request $request): Response
    {
        $event = $this->events->joinable($code);

        if (null === $event) {
            return $this->render('player/unknown-code.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        if (!$this->isGranted(EventVoter::PARTICIPANT, $event)) {
            return $this->redirectToRoute('join', ['code' => $event->getJoinCode()->value]);
        }

        $identity = $this->getUser();
        \assert($identity instanceof ParticipantIdentity);

        $me = $identity->participantId->toRfc4122();
        $bettors = $this->bettors->bettors($event);
        $rows = $this->rankings->individual($event);
        // Teams rend une liste vide tant qu'aucun match du dimanche n'est
        // réglé, et la section ne s'affiche alors pas : une pastille morte est
        // un mensonge (MVP-21).
        $teams = $this->teams->ranking($event);
        // Games rend une liste vide tant qu'aucun scrutin n'est dépouillé. Et
        // le dépouillé se tait jusqu'au titre Meilleur créateur : son premier
        // est le parrain du jeu élu, que seule la cérémonie révèle (#255).
        $creators = $this->ceremony->withholdsTheBestCreator($event) ? [] : $this->creators->creators($event);

        // Un classement à la fois (#189), dans l'ordre de l'artboard. Équipes
        // et créateurs n'ont leur pastille qu'une fois qu'ils existent.
        // Sans duels (#298), pas de classement individuel : les équipes
        // ouvrent la page, même avant le premier match réglé.
        $duels = $event->playsDuels();
        $tabs = \array_filter([
            'individual' => $duels ? 'Individuel' : null,
            'teams' => [] === $teams && $duels ? null : 'Équipes',
            'bettor' => 'Parieurs',
            'creator' => [] === $creators ? null : 'Créateurs',
        ]);
        $tab = $request->query->getString('tab');

        return $this->render('player/rankings.html.twig', [
            'event' => $event,
            'tabs' => $tabs,
            'tab' => \array_key_exists($tab, $tabs) ? $tab : \array_key_first($tabs),
            'identity' => $identity,
            'rows' => $rows,
            'bettors' => $bettors,
            // Ma ligne, épinglée en haut (doc/14-design-brief.md §6.11).
            // Elle manque tant que je n'ai pas parié : le classement des
            // parieurs ne compte que ceux qui l'ont fait.
            'mine' => $this->mineAmong($rows, $me),
            'myBet' => $this->myBetAmong($bettors, $me),
            'creators' => $creators,
            'teams' => $teams,
            'myTeam' => $this->myTeamAmong($teams, $this->teams->teamIdOf($event, $identity->participantId)),
            'topics' => $this->subscription->forPlayer($request, $event->getId(), $identity->participantId),
        ]);
    }

    /**
     * @param list<RankedPlayer> $rows
     */
    private function mineAmong(array $rows, string $me): ?RankedPlayer
    {
        foreach ($rows as $row) {
            if ($row->participantId === $me) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Ma ligne au classement par équipe, s'il y en a une : le joueur qui n'est
     * dans aucune équipe est du public, et le lui dire vaut mieux que de le
     * laisser se chercher.
     *
     * @param list<RankedTeam> $teams
     */
    private function myTeamAmong(array $teams, ?string $teamId): ?RankedTeam
    {
        if (null === $teamId) {
            return null;
        }

        foreach ($teams as $team) {
            if ($team->teamId === $teamId) {
                return $team;
            }
        }

        return null;
    }

    /**
     * @param list<RankedBettor> $bettors
     */
    private function myBetAmong(array $bettors, string $me): ?RankedBettor
    {
        foreach ($bettors as $bettor) {
            if ($bettor->participantId === $me) {
                return $bettor;
            }
        }

        return null;
    }
}
