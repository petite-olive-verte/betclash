<?php

declare(strict_types=1);

namespace App\Module\Core\Realtime;

use App\Module\Core\Entity\Event;
use App\Module\Core\Event\MasterScreenChanged;
use App\Module\Core\Service\MasterScreen;
use App\Module\Core\Service\ScreenTheme;
use App\Module\Titles\Event\TitleRevealed;
use App\Shared\Realtime\Publish;
use App\Shared\Realtime\Topic;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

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
 *
 * Il est rendu **dans la requête de quelqu'un d'autre** — le POST du greffier
 * qui saisit une manche fait republier la vue — et cette requête porte le
 * cookie de son téléphone. C'est pourquoi le mode du mur se résout sur la
 * partie et jamais sur la requête (#139).
 */
final readonly class MasterPublisher
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MasterScreen $screen,
        private ScreenTheme $theme,
        private Publish $publish,
    ) {
    }

    #[AsMessageHandler]
    public function onMasterScreenChanged(MasterScreenChanged $changed): void
    {
        $this->push($changed->eventId);
    }

    /**
     * La révélation d'un titre repousse la vue **entière** du mur, comme un
     * changement de vue (MVP-24).
     *
     * C'est le seul endroit du dépôt où le publieur d'un module écoute
     * l'évènement d'un autre — doc/07-temps-reel.md §3 demande le contraire, et
     * doc/01-architecture.md §3.4 l'autorise pourtant, les évènements étant
     * publics. La raison est dans §5 du même doc/07 : « entre topics, aucune
     * garantie, les fragments ne doivent pas dépendre les uns des autres ». Un
     * canal `ceremony` séparé enverrait un fragment dont la cible vit dans
     * l'enveloppe posée par `state` : révéler avant d'avoir projeté la vue
     * jetterait la révélation sans bruit. Et seul Core sait composer cette
     * enveloppe.
     */
    #[AsMessageHandler]
    public function onTitleRevealed(TitleRevealed $revealed): void
    {
        $this->push($revealed->eventId);
    }

    private function push(Uuid $eventId): void
    {
        $event = $this->entityManager->find(Event::class, $eventId);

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
                // Le fragment porte le mode du mur, sinon un forçage
                // n'atteindrait jamais un vidéoprojecteur déjà allumé : il vit
                // sur `<body>`, hors de la cible remplacée (#139).
                'display' => $this->theme->onWall($event),
            ],
        );
    }
}
