<?php

declare(strict_types=1);

namespace App\Module\Core\Controller;

use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\Theme;
use App\Module\Core\Entity\Event;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Service\EventFinder;
use App\Module\Core\Service\ProjectScreen;
use App\Module\Duels\Contract\GridRound;
use App\Module\Duels\Contract\RoundGridReaderInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * L'onglet « Écran » du desk (MVP-18, doc/14-design-brief.md §6.14).
 *
 * Le mur n'a pas un bouton : c'est ici qu'on décide ce qu'il montre. Le choix
 * est écrit sur la partie, et non dans la session de ce téléphone — le
 * vidéoprojecteur est un autre navigateur, et il doit retrouver le réglage
 * après un redémarrage.
 *
 * Ce n'est plus le seul chemin : depuis MVP-18b, quatre moments de la partie
 * posent la vue tout seuls (`Core\EventListener\OnMomentOpened`, ADR-020). Ce
 * qu'on choisit ici s'applique tout de suite et tient jusqu'au moment suivant —
 * y compris l'épingle, que le coup d'envoi d'un duel défait.
 *
 * Depuis #139, c'est aussi ici que le commissaire force le **mode** du mur.
 * Le mur suit l'heure de la partie — clair le jour, sombre la nuit — mais une
 * salle tamisée en plein après-midi, ou un vidéoprojecteur faible, rendent un
 * mur clair illisible. Le forçage est écrit sur la partie, comme la vue, pour
 * la même raison.
 *
 * Le mode auto de doc/07-temps-reel.md §6 — alterner duel, marché et
 * classement toutes les N secondes — n'est pas dans le ticket : l'alternance
 * temporisée reste coupée.
 *
 * Il vit dans Core parce que la vue est une donnée de `Core\Entity\Event` ;
 * la liste des duels épinglables lui vient d'un contrat de Duels
 * (doc/01-architecture.md §3.4).
 */
final class DeskScreenController extends AbstractController
{
    private const string CODE = '[A-Za-z0-9_-]{1,16}';

    public function __construct(
        private readonly EventFinder $events,
        private readonly RoundGridReaderInterface $grid,
        private readonly ProjectScreen $project,
    ) {
    }

    #[Route('/e/{code}/desk/screen', name: 'desk_screen', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function screen(string $code): Response
    {
        return $this->onDesk($code, fn (Event $event): Response => $this->page($event));
    }

    #[Route('/e/{code}/desk/screen', name: 'desk_screen_choose', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function choose(string $code, Request $request): Response
    {
        return $this->onDesk($code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, 'Le formulaire a expiré. Recommence.');
            }

            $view = MasterView::tryFrom($request->getPayload()->getString('view'));

            if (!$view instanceof MasterView || !\in_array($view, MasterView::offered($event->playsDuels(), $event->votesForBestGame()), true)) {
                return $this->page($event, 'Cette vue n\'existe pas.');
            }

            ($this->project)($event, $view);

            return $this->back($event);
        });
    }

    /**
     * Suivre un duel, ou reprendre celui du moment quand le champ est vide.
     *
     * Une route à part, et non un champ de plus sur la précédente : ce sont
     * deux intentions distinctes, et les mélanger obligerait à deviner si un
     * champ vide veut dire « garde l'épingle » ou « enlève-la ».
     */
    #[Route('/e/{code}/desk/screen/duel', name: 'desk_screen_follow', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function follow(string $code, Request $request): Response
    {
        return $this->onDesk($code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, 'Le formulaire a expiré. Recommence.');
            }

            $duel = $request->getPayload()->getString('duel');

            $this->project->follow($event, Uuid::isValid($duel) ? Uuid::fromString($duel) : null);

            return $this->back($event);
        });
    }

    /**
     * Forcer le mode du mur, ou le rendre à l'heure de la partie quand le
     * champ est vide (#139).
     *
     * Une route à part, pour la même raison que l'épingle : choisir une vue et
     * choisir un mode sont deux intentions, et un champ vide ne doit pas avoir
     * à vouloir dire deux choses.
     */
    #[Route('/e/{code}/desk/screen/theme', name: 'desk_screen_theme', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function theme(string $code, Request $request): Response
    {
        return $this->onDesk($code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, 'Le formulaire a expiré. Recommence.');
            }

            try {
                $theme = Theme::chosen($request->getPayload()->getString('theme'));
            } catch (\ValueError) {
                return $this->page($event, 'Ce mode n\'existe pas.');
            }

            $this->project->forceTheme($event, $theme);

            return $this->back($event);
        });
    }

    private function back(Event $event): Response
    {
        return $this->redirectToRoute('desk_screen', ['code' => $event->getJoinCode()->value]);
    }

    /**
     * La page de l'onglet. Un refus la re-rend avec son message, en 422.
     */
    private function page(Event $event, ?string $error = null): Response
    {
        $rounds = $this->grid->grid($event);
        $round = $rounds[0] ?? null;

        return $this->render('desk/screen.html.twig', [
            'event' => $event,
            'current' => $event->getMasterView(),
            'pinned' => $event->getMasterFocusDuelId()?->toRfc4122(),
            'views' => MasterView::offered($event->playsDuels(), $event->votesForBestGame()),
            'theme' => $event->getMasterTheme(),
            // Seuls les duels du tour le plus récent s'épinglent : c'est celui
            // qui se joue, et une liste de cinq tours ne se lit pas debout.
            'duels' => $round instanceof GridRound ? $round->duels : [],
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Le tronc commun du desk, repris de `DeskController` : la partie existe,
     * ce téléphone y est entré, et il a donné le mot de passe. Un téléphone
     * inconnu repart à l'entrée, un joueur sans mot de passe repart au mot de
     * passe — jamais un 403 sec, qui ne dirait pas quoi faire à quelqu'un
     * debout dans la salle (doc/10-securite.md).
     *
     * @param callable(Event): Response $then
     */
    private function onDesk(string $code, callable $then): Response
    {
        $event = $this->events->joinable($code);

        if (null === $event) {
            return $this->render('player/unknown-code.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
        }

        if (!$this->isGranted(EventVoter::PARTICIPANT, $event)) {
            return $this->redirectToRoute('join', ['code' => $event->getJoinCode()->value]);
        }

        if (!$this->isGranted(EventVoter::STAFF, $event)) {
            return $this->redirectToRoute('staff', ['code' => $event->getJoinCode()->value]);
        }

        return $then($event);
    }
}
