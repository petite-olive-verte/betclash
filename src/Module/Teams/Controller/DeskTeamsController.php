<?php

declare(strict_types=1);

namespace App\Module\Teams\Controller;

use App\Module\Core\Controller\DeskPage;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Service\EventFinder;
use App\Module\Teams\Domain\Exception\InvalidTeam;
use App\Module\Teams\Domain\TeamFormation;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Repository\TeamMemberRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Service\ComposeTeams;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * L'onglet « Équipes » du desk (MVP-20, artboard « Maître · Draft » pour ce
 * qu'il alimente).
 *
 * Le draft se tient à voix haute : les capitaines annoncent, le commissaire
 * enregistre. L'écran suit ce déroulé en deux temps — d'abord les capitaines,
 * proposés depuis le classement et corrigibles ; ensuite la composition,
 * joueur par joueur.
 *
 * Le commissaire choisit d'abord **combien de joueurs par équipe** (#137) :
 * le nombre d'équipes s'en déduit de l'effectif présent, et avec lui le nombre
 * de cases de capitaine. Ce choix ne se range nulle part — c'est un paramètre
 * de l'écran, que le formulaire de pose renvoie tel quel pour qu'un refus
 * rende la page telle qu'elle était. Une fois les équipes posées, il n'a plus
 * d'objet : ce sont les équipes qui existent.
 *
 * La composition se fait en **cartes et en touches** (#295, ADR-064) : on
 * touche un joueur, puis la carte où il va. Le joueur touché voyage dans
 * l'adresse (`?player=`), et chaque cible est un formulaire : rien ne tient
 * dans le navigateur. Un joueur n'a qu'une place, il ne *peut* pas se
 * retrouver dans deux équipes ; la contrainte `uniq_team_member_participant`
 * reste un filet contre deux desks qui saisissent en même temps.
 */
final class DeskTeamsController extends AbstractController
{
    use DeskPage;

    public function __construct(
        private readonly EventFinder $events,
        private readonly ParticipantRepository $participants,
        private readonly TeamRepository $teams,
        private readonly TeamMemberRepository $members,
        private readonly ComposeTeams $compose,
    ) {
    }

    #[Route('/e/{code}/desk/teams', name: 'desk_teams', requirements: ['code' => self::CODE], methods: ['GET'])]
    public function teams(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, fn (Event $event): Response => $this->page(
            $event,
            $request->query->has('size') ? $request->query->getInt('size') : null,
            selected: $request->query->getString('player'),
        ));
    }

    /** « Répartir au hasard » (#295) : ceux qui restent, dans les plus petites équipes. */
    #[Route('/e/{code}/desk/teams/spread', name: 'desk_teams_spread', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function spread(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, null, 'Le formulaire a expiré. Recommence.');
            }

            try {
                $this->compose->spread($event);
            } catch (InvalidTeam $refusal) {
                return $this->page($event, null, $refusal->getMessage());
            }

            return $this->back($event);
        });
    }

    /** Renommer une équipe sur sa carte (#295). */
    #[Route('/e/{code}/desk/teams/rename', name: 'desk_teams_rename', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function rename(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, null, 'Le formulaire a expiré. Recommence.');
            }

            $team = $this->withId($this->teams->ofEvent($event), $request->getPayload()->getString('team'));

            if (!$team instanceof Team) {
                return $this->page($event, null, 'Cette équipe n\'existe pas.');
            }

            try {
                $this->compose->rename($event, $team, $request->getPayload()->getString('name'));
            } catch (InvalidTeam $refusal) {
                return $this->page($event, null, $refusal->getMessage());
            }

            return $this->back($event);
        });
    }

    #[Route('/e/{code}/desk/teams/create', name: 'desk_teams_create', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function create(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            /** @var list<string> $chosen */
            $chosen = $request->getPayload()->all('captains');
            // Ce que le commissaire a réglé sur l'écran d'où il envoie : la
            // page le reborne, et un refus lui rend l'écran qu'il regardait.
            $size = $request->getPayload()->has('size') ? $request->getPayload()->getInt('size') : null;

            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                // Un jeton périmé est le refus le plus bête de tous — la page
                // est restée ouverte pendant que la salle discutait. Reprendre
                // au commissaire ses cases par-dessus le marché serait le punir
                // deux fois.
                return $this->page($event, $size, 'Le formulaire a expiré. Recommence.', $chosen);
            }

            $captains = [];

            foreach ($chosen as $id) {
                if ('' === $id) {
                    // Une case laissée vide n'est pas un mauvais joueur, c'est
                    // une case en moins : le compte plus bas le dira mieux.
                    continue;
                }

                $captain = $this->withId($this->participants->players($event), $id);

                if (!$captain instanceof Participant) {
                    return $this->page($event, $size, 'Ce joueur ne peut pas être capitaine de cette partie.', $chosen);
                }

                $captains[] = $captain;
            }

            try {
                $this->compose->create($event, $captains);
            } catch (InvalidTeam $refusal) {
                // Un refus de constitution est une situation de salle — des
                // équipes déjà posées, un capitaine désigné deux fois — pas un
                // incident : son message est écrit pour être montré tel quel.
                //
                // La page se re-rend **garnie de ce que le commissaire avait
                // choisi**, et non d'une proposition refaite depuis le
                // classement : il vient de corriger ses cases devant la salle,
                // et les lui reprendre pour une case fautive lui ferait tout
                // retaper.
                return $this->page($event, $size, $refusal->getMessage(), $chosen);
            }

            return $this->back($event);
        });
    }

    /**
     * Le desk tape le nom qu'une équipe s'est choisi (#283) : elle naît sans
     * capitaine, au rang suivant.
     */
    #[Route('/e/{code}/desk/teams/name', name: 'desk_teams_name', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function createNamed(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, null, 'Le formulaire a expiré. Recommence.');
            }

            try {
                $this->compose->createNamed($event, $request->getPayload()->getString('name'));
            } catch (InvalidTeam $refusal) {
                return $this->page($event, null, $refusal->getMessage());
            }

            return $this->back($event);
        });
    }

    #[Route('/e/{code}/desk/teams/assign', name: 'desk_teams_assign', requirements: ['code' => self::CODE], methods: ['POST'])]
    public function assign(string $code, Request $request): Response
    {
        return $this->onDesk($this->events, $code, function (Event $event) use ($request): Response {
            if (!$this->isCsrfTokenValid('desk', $request->getPayload()->getString('_csrf_token'))) {
                return $this->page($event, null, 'Le formulaire a expiré. Recommence.');
            }

            $participant = $this->withId($this->composables($event), $request->getPayload()->getString('participant'));

            if (!$participant instanceof Participant) {
                return $this->page($event, null, 'Ce joueur n\'est pas dans cette partie.');
            }

            $wanted = $request->getPayload()->getString('team');
            $team = '' === $wanted ? null : $this->withId($this->teams->ofEvent($event), $wanted);

            if ('' !== $wanted && !$team instanceof Team) {
                return $this->page($event, null, 'Cette équipe n\'existe pas.');
            }

            try {
                $this->compose->assign($event, $participant, $team);
            } catch (InvalidTeam $refusal) {
                return $this->page($event, null, $refusal->getMessage());
            }

            return $this->back($event);
        });
    }

    private function back(Event $event): Response
    {
        return $this->redirectToRoute('desk_teams', ['code' => $event->getJoinCode()->value]);
    }

    /**
     * Qui le desk peut composer : les joueurs actifs, **et** ceux qu'une
     * équipe tient déjà.
     *
     * Les actifs de rôle `player` sont la population du ticket — « un
     * spectateur parie et vote, mais ne joue pas », et un forfait ne joue
     * plus. Mais un joueur déclaré forfait le dimanche matin reste inscrit
     * dans son équipe : le mur le montre encore, l'effectif le compte encore,
     * et il faut bien pouvoir l'en sortir. Le filtre seul le rendait
     * invisible au desk et donc inamovible — c'est ce que l'appartenance
     * rattrape.
     *
     * L'appartenance ouvre l'écran, elle ne rouvre pas la porte : personne
     * n'entre dans cette liste sans être actif ou déjà pris.
     *
     * @return list<Participant>
     */
    private function composables(Event $event): array
    {
        $players = $this->participants->players($event);
        $seen = [];

        foreach ($players as $player) {
            $seen[$player->getId()->toRfc4122()] = true;
        }

        foreach ($this->members->byParticipant($event) as $id => $member) {
            if (!isset($seen[$id])) {
                $players[] = $member->getParticipant();
            }
        }

        return $players;
    }

    /**
     * Celui de ces candidats qui porte cet identifiant.
     *
     * Les listes du desk tiennent dans une page — vingt-cinq joueurs, une
     * poignée d'équipes —, et elles sont déjà chargées pour l'affichage : les
     * balayer
     * coûte moins qu'une requête de plus, et une entité venue du même
     * gestionnaire est la même instance que celle du rendu.
     *
     * @template T of Participant|Team
     *
     * @param list<T> $candidates
     *
     * @return T|null
     */
    private function withId(array $candidates, string $id): ?object
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        foreach ($candidates as $candidate) {
            if ($candidate->getId()->toRfc4122() === $id) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * La page de la section. Un refus la re-rend avec son message, en 422.
     *
     * `$chosen` porte les capitaines que le commissaire venait de désigner,
     * quand c'est leur envoi qui a été refusé : la page les lui rend tels
     * quels, au lieu de reproposer le classement par-dessus sa correction.
     *
     * @param ?int          $wanted   la taille d'équipe que le commissaire vient
     *                                de régler, `null` pour celle du fichier
     * @param ?list<string> $chosen
     * @param string        $selected le joueur touché (#295), dont l'écran
     *                                propose les équipes où il peut aller
     */
    private function page(Event $event, ?int $wanted = null, ?string $error = null, ?array $chosen = null, string $selected = ''): Response
    {
        $teams = $this->teams->ofEvent($event);
        $players = $this->composables($event);
        $membership = $this->members->byParticipant($event);

        /** @var array<string, ?string> $of l'équipe de chacun, ou null */
        $of = [];
        $unassigned = 0;

        foreach ($players as $player) {
            $id = $player->getId()->toRfc4122();
            $of[$id] = ($membership[$id] ?? null)?->getTeamId();

            // Compté par différence d'ensembles, et non par soustraction de
            // cardinaux : `$membership` couvre tous les membres de l'édition,
            // `$players` les seuls actifs de rôle joueur. Un membre passé
            // forfait fausserait la soustraction, et pourrait la rendre
            // négative.
            if (null === $of[$id]) {
                ++$unassigned;
            }
        }

        // L'effectif qui dérive tout : les joueurs actifs, la population même
        // dont se tirent les capitaines. `$players` plus haut est plus large —
        // il rouvre l'écran aux forfaits qu'une équipe tient encore.
        $roster = $this->participants->players($event);
        $size = TeamFormation::clampSize(\count($roster), $wanted ?? $event->getRules()->teams->size);
        $composed = TeamFormation::teamsFor(\count($roster), $size);

        // Les cartes (#295) : les joueurs de chaque équipe, ceux de « Sans
        // équipe », et le joueur touché, s'il est de ceux-là.
        $cards = [];
        $loose = [];

        foreach ($teams as $team) {
            $cards[$team->getId()->toRfc4122()] = [];
        }

        foreach ($players as $player) {
            $team = $of[$player->getId()->toRfc4122()];

            if (null === $team) {
                $loose[] = $player;
            } else {
                $cards[$team][] = $player;
            }
        }

        $frozen = $event->slogansAreFrozen();
        $touched = $frozen ? null : $this->withId($players, $selected);

        return $this->render('desk/teams.html.twig', [
            'event' => $event,
            'teams' => $teams,
            'cards' => $cards,
            'loose' => $loose,
            'touched' => $touched,
            // Les cartes où le joueur touché peut aller, `''` pour « Sans
            // équipe » : c'est Teams qui sait qu'un capitaine reste chez lui.
            'targets' => null === $touched ? [] : $this->compose->targets($event, $teams, $touched),
            'frozen' => $frozen,
            // Le draft du week-end — taille d'équipe, capitaines tirés du
            // classement des duels — n'a de sens que s'il y a des duels, et
            // tant qu'aucune équipe ne s'est nommée (#295).
            'showsDraft' => $event->hasPhase(PhaseKind::Duels) && [] === \array_filter($teams, static fn (Team $team): bool => null === $team->getCaptainId()),
            'canRename' => !$frozen && $this->compose->acceptsNewTeams($event),
            'players' => $players,
            'unassigned' => $unassigned,
            // Les capitaines ne se proposent que tant qu'il n'y a pas
            // d'équipes : une fois posées, ce qui est écrit gagne, et un duel
            // réglé en retard ne défait pas la saisie du commissaire.
            'proposed' => $this->slots($event, $roster, $teams, $chosen, $size, $composed),
            'slots' => $composed,
            // La taille retenue, les tailles proposables, et ce que la taille
            // retenue produit : le commissaire lit le coût de son choix avant
            // de poser quoi que ce soit (#137).
            'size' => $size,
            'sizeChoices' => TeamFormation::sizeChoices(\count($roster)),
            'roster' => \count($roster),
            // Chaque équipe joue une fois par tour : la moitié d'entre elles,
            // arrondie en dessous quand l'une se repose.
            'matchesPerRound' => \intdiv($composed, 2),
            // Sous le seuil, la section ne propose rien : elle dit pourquoi.
            'minimumPlayers' => TeamFormation::MINIMUM_PLAYERS,
            'minimumSize' => TeamFormation::MINIMUM_SIZE,
            // Une équipe nommée naît tant que la rotation n'a pas commencé
            // (#283) : passé le premier tour publié, le formulaire se retire.
            'canName' => !$frozen && $this->compose->acceptsNewTeams($event),
            'nameMaxLength' => Team::NAME_MAX_LENGTH,
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Ce que chaque case de capitaine montre : la saisie refusée si elle
     * existe, la proposition du classement sinon, et rien du tout une fois les
     * équipes formées.
     *
     * @param list<Participant> $roster
     * @param list<Team>        $teams
     * @param ?list<string>     $chosen
     *
     * @return list<?Participant>
     */
    private function slots(Event $event, array $roster, array $teams, ?array $chosen, int $size, int $composed): array
    {
        if ([] !== $teams) {
            return [];
        }

        if (null === $chosen) {
            return $this->compose->proposedCaptains($event, $size);
        }

        // La saisie refusée d'abord, même si elle compte plus de cases que la
        // taille n'en dérive : le commissaire vient de les remplir devant la
        // salle, et une case escamotée serait un choix perdu sans un mot.
        return \array_pad(
            \array_map(fn (string $id): ?Participant => $this->withId($roster, $id), $chosen),
            \max($composed, \count($chosen)),
            null,
        );
    }
}
