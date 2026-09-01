<?php

declare(strict_types=1);

namespace App\Module\Duels\Realtime;

use App\Module\Core\Entity\Event;
use App\Module\Duels\Contract\RankingReaderInterface;
use App\Module\Duels\Event\IndividualRankingUpdated;
use App\Shared\Realtime\Publish;
use App\Shared\Realtime\Topic;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Duels pousse son classement, et rien d'autre (doc/07-temps-reel.md §3).
 *
 * La grille part **entière** : un verdict change deux lignes de points, mais
 * peut en déplacer dix par le jeu des rangs et du Buchholz. Un fragment qui
 * n'en porterait qu'une laisserait le reste du tableau mentir.
 *
 * Ce qui est publié est ce qui vient d'être écrit — le publieur relit le cache
 * plutôt que de recalculer : l'écran maître ne peut donc pas afficher un
 * classement que la base ne connaît pas.
 *
 * Il passe par le **contrat**, comme la page « Classements » : le fragment
 * poussé et le fragment rendu au chargement sont alors le même, nourri des
 * mêmes lignes plates (doc/01-architecture.md §3.4).
 */
final readonly class RankingPublisher
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RankingReaderInterface $rankings,
        private Publish $publish,
    ) {
    }

    #[AsMessageHandler]
    public function onIndividualRankingUpdated(IndividualRankingUpdated $updated): void
    {
        $event = $this->entityManager->find(Event::class, $updated->eventId);

        if (!$event instanceof Event) {
            return;
        }

        $this->publish->stream(
            Topic::ranking($event->getId()),
            'realtime/_ranking.html.twig',
            ['rows' => $this->rankings->individual($event)],
        );
    }
}
