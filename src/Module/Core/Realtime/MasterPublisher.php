<?php

declare(strict_types=1);

namespace App\Module\Core\Realtime;

use App\Module\Core\Entity\Event;
use App\Module\Core\Event\MasterScreenChanged;
use App\Module\Core\Service\MasterScreen;
use App\Shared\Realtime\Publish;
use App\Shared\Realtime\Topic;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Core pousse la vue du mur, et n'écoute que ses propres évènements
 * (doc/07-temps-reel.md §3). Le canal est `state`, que le §6 désigne pour
 * piloter l'écran maître.
 *
 * Ce qui part est la vue **entière**, telle que la partie la dit, et jamais un
 * ordre de rechargement : trente téléphones sont abonnés à ce canal —
 * `Topic::publicSelectors()` le leur accorde — et un `refresh` les emporterait
 * tous, détruisant au passage la saisie d'une mise en cours. Un `replace`
 * visant `master-view` ne dérange personne : Turbo n'applique une action que
 * sur les écrans qui portent sa cible, et aucun téléphone ne la porte.
 *
 * Le fragment est rendu par le même service que la page, donc le mur qui
 * recharge et le mur resté ouvert montrent exactement la même chose.
 */
final readonly class MasterPublisher
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MasterScreen $screen,
        private Publish $publish,
    ) {
    }

    #[AsMessageHandler]
    public function onMasterScreenChanged(MasterScreenChanged $changed): void
    {
        $event = $this->entityManager->find(Event::class, $changed->eventId);

        if (!$event instanceof Event) {
            return;
        }

        $this->publish->stream(
            Topic::state($event->getId()),
            'realtime/_master-view.html.twig',
            [
                'event' => $event,
                'view' => $event->getMasterView(),
                'screen' => $this->screen->body($event),
            ],
        );
    }
}
