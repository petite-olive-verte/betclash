<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Betting\Contract\BalanceReaderInterface;
use App\Module\Betting\Contract\PlayerBetsReaderInterface;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Module\Core\Service\EventFinder;
use App\Module\Duels\Contract\PlayerHistoryReaderInterface;
use App\Module\Duels\Contract\RankedPlayer;
use App\Module\Duels\Contract\RankingReaderInterface;
use App\Shared\Realtime\Subscription;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * La page « Moi » du téléphone (MVP-17, artboard « Joueur · Moi »).
 *
 * Deux économies au même endroit, dans deux blocs qui ne se touchent pas
 * (doc/14-design-brief.md §6.10) : le **terrain** — points, rang, duels — et
 * la **cagnotte** — jetons, paris. Les mélanger serait laisser croire qu'un
 * point s'achète.
 *
 * Ce que le MVP coupe n'y est pas : les statistiques de parieur, l'équipe, les
 * jeux proposés et « garder mon historique » (doc/13-tickets.md §1, #21, #24).
 */
final class PlayerMeController extends AbstractController
{
    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly Subscription $subscription,
        private readonly BalanceReaderInterface $balances,
        private readonly RankingReaderInterface $rankings,
        private readonly PlayerHistoryReaderInterface $history,
        private readonly PlayerBetsReaderInterface $bets,
    ) {
    }

    #[Route('/e/{code}/me', name: 'player_me', requirements: ['code' => '[A-Za-z0-9_-]{1,16}'], methods: ['GET'])]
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

        $me = $this->participants->find($identity->participantId);
        \assert($me instanceof Participant);

        return $this->render('player/me.html.twig', [
            'event' => $event,
            'identity' => $identity,
            'wallet' => $this->balances->balance($me),
            // Mon rang manque tant qu'aucun de mes duels n'est réglé : le
            // classement ne compte que ce qui a été joué (MVP-15).
            'standing' => $this->standingOf($event, $identity->participantId->toRfc4122()),
            'duels' => $this->history->historyOf($me),
            'bets' => $this->bets->betsOf($me),
            'topics' => $this->subscription->forPlayer($request, $event->getId(), $identity->participantId),
        ]);
    }

    private function standingOf(Event $event, string $me): ?RankedPlayer
    {
        foreach ($this->rankings->individual($event) as $row) {
            if ($row->participantId === $me) {
                return $row;
            }
        }

        return null;
    }
}
