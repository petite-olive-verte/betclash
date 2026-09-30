<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Betting\Contract\BettorRankingReaderInterface;
use App\Module\Core\Entity\Event;
use App\Module\Core\Service\EventFinder;
use App\Module\Duels\Contract\RankingReaderInterface;
use App\Module\Games\Contract\CreatorRankingReaderInterface;
use App\Module\Teams\Contract\TeamReaderInterface;
use App\Module\Titles\Contract\RankSumReaderInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * La section « Classements » du desk (#138) : les quatre classements du
 * téléphone, et le total du Champion absolu tel que la cérémonie le
 * décernerait à l'instant.
 *
 * Core compose, comme pour la page Classements du téléphone : chaque
 * classement vient du contrat de son module, le total de celui de Titles, et
 * aucun de ces modules n'apprend l'existence des autres
 * (doc/01-architecture.md §3.4).
 *
 * Deux écarts avec le téléphone. Aucun classement n'est caché quand il est
 * vide : le total compte déjà les équipes et les créateurs, et une colonne
 * dont on ne voit pas le tableau ne se vérifie pas. Et la page n'est abonnée à
 * rien, comme tout le desk (ADR-020) : elle dit l'heure de sa lecture.
 */
final class DeskRankingController extends AbstractController
{
    use DeskPage;

    public function __construct(
        private readonly EventFinder $events,
        private readonly RankingReaderInterface $rankings,
        private readonly BettorRankingReaderInterface $bettors,
        private readonly TeamReaderInterface $teams,
        private readonly CreatorRankingReaderInterface $creators,
        private readonly RankSumReaderInterface $rankSum,
    ) {
    }

    #[Route('/e/{code}/desk/rankings', name: 'desk_rankings', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function __invoke(string $code): Response
    {
        return $this->onDesk($this->events, $code, fn (Event $event): Response => $this->render('desk/rankings.html.twig', [
            'event' => $event,
            'rows' => $this->rankings->individual($event),
            'bettors' => $this->bettors->bettors($event),
            'teams' => $this->teams->ranking($event),
            'creators' => $this->creators->creators($event),
            'total' => $this->rankSum->ranking($event),
            'readAt' => new \DateTimeImmutable(),
        ]));
    }
}
