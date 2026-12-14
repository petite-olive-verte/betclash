<?php

declare(strict_types=1);

namespace App\Module\Teams\Service;

use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Duels\Contract\RankedPlayer;
use App\Module\Duels\Contract\RankingReaderInterface;
use App\Module\Teams\Domain\CaptainProposal;
use App\Module\Teams\Domain\Exception\InvalidTeam;
use App\Module\Teams\Domain\TeamFormation;
use App\Module\Teams\Domain\TeamSpread;
use App\Module\Teams\Entity\Team;
use App\Module\Teams\Entity\TeamMember;
use App\Module\Teams\Event\TeamsComposed;
use App\Module\Teams\Event\TeamsFormed;
use App\Module\Teams\Repository\TeamMemberRepository;
use App\Module\Teams\Repository\TeamRepository;
use App\Module\Teams\Repository\TeamRoundRepository;
use Doctrine\ORM\EntityManagerInterface;
use Random\Randomizer;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Le commissaire constitue les équipes (MVP-20, doc/13-tickets.md §1 : « le
 * draft se fait à voix haute ; le commissaire saisit les équipes sur le
 * desk »).
 *
 * **Créer** pose les équipes avec leurs capitaines, une fois pour toutes, ou
 * une équipe nommée (#283). **Affecter** déplace un joueur d'une équipe à
 * l'autre, ou l'en sort. **Répartir au hasard** place ceux qui restent, et
 * **renommer** change le nom d'une équipe (#295).
 *
 * Combien d'équipes ? Autant que la taille choisie par le commissaire en
 * donne, pour l'effectif du moment (#137, {@see TeamFormation}). Le service
 * ne relit pas cette taille : il fait respecter les deux bornes qui la
 * survivent — au moins deux équipes, et pas plus que l'effectif n'en peut
 * remplir à deux joueurs. Re-dériver au moment de l'envoi ferait changer
 * l'exigence sous les doigts du commissaire, entre l'écran qu'il lit et le
 * bouton qu'il presse.
 *
 * Le service n'appelle aucun publieur : il dispatche `TeamsComposed` à chaque
 * geste, et `TeamsFormed` à la pose seule (#97), et la diffusion reste un effet
 * de bord découplé (doc/01-architecture.md §4.2). Ce sont **ses** évènements,
 * pas ceux de Core : Teams ignore qu'un mur existe, et les écouteurs de Core
 * les traduisent pour le vidéoprojecteur (doc/07-temps-reel.md §3).
 *
 * **Aucune garde de phase.** `PublishRound` protège un tour d'une phase close
 * parce qu'un tour porte un `phase_id` ; une équipe porte `event_id` et pas de
 * `phase_id`, donc la saisir hors de la phase des matchs d'équipe ne la
 * rattache à rien de faux. Et le commissaire doit pouvoir corriger le dimanche matin, quand
 * quelqu'un ne s'est pas réveillé.
 */
final readonly class ComposeTeams
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TeamRepository $teams,
        private TeamMemberRepository $members,
        private ParticipantRepository $participants,
        private RankingReaderInterface $rankings,
        private MessageBusInterface $bus,
        private TeamRoundRepository $rounds,
        private Randomizer $random = new Randomizer(),
    ) {
    }

    /**
     * Créer une équipe nommée, sans capitaine (#283).
     *
     * Les joueurs se sont groupés entre eux et ont choisi un nom ; le desk le
     * tape. L'équipe prend le rang suivant, donc la couleur suivante, et
     * c'est l'ordre de création qui fixe les paires de la rotation.
     *
     * Elle s'ajoute **à côté** des équipes existantes, y compris celles d'un
     * draft : un groupe arrivé en retard se nomme et joue. La seule borne est
     * le premier tour d'équipes publié — au-delà, la rotation a commencé sur
     * un nombre d'équipes, et une de plus changerait les paires des tours à
     * venir sous les yeux de la salle.
     *
     * La naissance des équipes (`TeamsFormed`) se dit quand la deuxième est
     * posée : c'est là qu'il y a deux camps, et que le mur peut les montrer.
     *
     * @throws InvalidTeam nom vide, trop long ou déjà pris ; vote du slogan ;
     *                     tour déjà publié
     */
    public function createNamed(Event $event, string $name): Team
    {
        $name = self::cleanName($name);

        if ($event->slogansAreFrozen()) {
            throw new InvalidTeam('Le vote du slogan est ouvert : les équipes ne changent plus.');
        }

        if (!$this->acceptsNewTeams($event)) {
            throw new InvalidTeam('Le premier tour d\'équipes est publié : les équipes ne changent plus de nombre.');
        }

        $existing = $this->teams->ofEvent($event);
        self::assertFree($name, $existing, null);

        $seed = 1 + \array_reduce($existing, static fn (int $max, Team $team): int => \max($max, $team->getSeed()), 0);
        $team = Team::named($event, $name, $seed);
        $this->entityManager->persist($team);

        $this->announce($event);

        if (2 === \count($existing) + 1) {
            $this->bus->dispatch(new TeamsFormed($event->getId()));
        }

        return $team;
    }

    /** Tant qu'aucun tour d'équipes n'est publié, une équipe peut encore naître. */
    public function acceptsNewTeams(Event $event): bool
    {
        return [] === $this->rounds->of($event);
    }

    /**
     * Les capitaines proposés au commissaire, dans l'ordre des slots.
     *
     * Le classement donne l'ordre, le roster donne la population : un forfait
     * ou un spectateur ne laisse pas un trou, le suivant remonte capitaine.
     *
     * @param int $size la taille d'équipe choisie au desk, dont le nombre
     *                  d'équipes se déduit
     *
     * @return list<?Participant> une case par équipe, vide là où le
     *                            classement s'épuise
     */
    public function proposedCaptains(Event $event, int $size): array
    {
        $eligible = [];

        foreach ($this->participants->players($event) as $player) {
            $eligible[$player->getId()->toRfc4122()] = $player;
        }

        $ranked = \array_map(
            static fn (RankedPlayer $row): string => $row->participantId,
            $this->rankings->individual($event),
        );

        return \array_map(
            static fn (?string $id): ?Participant => null === $id ? null : $eligible[$id],
            CaptainProposal::of($ranked, \array_keys($eligible), TeamFormation::teamsFor(\count($eligible), $size)),
        );
    }

    /**
     * Poser les équipes et leurs capitaines.
     *
     * Le geste ne se répète pas : recharger la page ne doit pas fabriquer
     * autant d'équipes de plus. Le capitaine devient membre de son équipe —
     * MVP-21 crédite « chaque membre » du vainqueur, et un capitaine hors de
     * sa liste ne toucherait pas sa prime.
     *
     * Trois refus, dans l'ordre où ils se corrigent : la partie est trop peu
     * peuplée pour que le dimanche se joue ; il faut deux camps ; et l'effectif
     * ne remplit pas tant d'équipes à deux joueurs. Le dernier est le minimum
     * de l'organisateur, tenu là où il est tenable — après la pose, les
     * effectifs se signalent sur l'écran mais aucun geste ne se refuse, sans
     * quoi le commissaire ne pourrait plus sortir celui qui ne s'est pas
     * réveillé (ADR-015).
     *
     * @param list<Participant> $captains
     */
    public function create(Event $event, array $captains): void
    {
        if ([] !== $this->teams->ofEvent($event)) {
            throw new InvalidTeam('Les équipes de cette partie sont déjà constituées.');
        }

        $players = \count($this->participants->players($event));
        $most = TeamFormation::mostTeams($players);

        if (0 === $most) {
            throw new InvalidTeam(\sprintf('Il faut au moins %d joueurs dans la partie pour former des équipes, et il y en a %d. Le dimanche ne se joue pas à si peu.', TeamFormation::MINIMUM_PLAYERS, $players));
        }

        if (\count($captains) < TeamFormation::MINIMUM_TEAMS) {
            throw new InvalidTeam(\sprintf('Il faut au moins %d capitaines pour former les équipes, et tu en as désigné %d.', TeamFormation::MINIMUM_TEAMS, \count($captains)));
        }

        if (\count($captains) > $most) {
            throw new InvalidTeam(\sprintf('%d joueurs ne remplissent que %d équipes de %d, et tu as désigné %d capitaines.', $players, $most, TeamFormation::MINIMUM_SIZE, \count($captains)));
        }

        $seen = [];

        foreach ($captains as $captain) {
            $id = $captain->getId()->toRfc4122();

            if (isset($seen[$id])) {
                throw new InvalidTeam(\sprintf('%s ne peut pas être capitaine de deux équipes.', $captain->getNickname()));
            }

            $seen[$id] = true;
        }

        foreach ($captains as $slot => $captain) {
            $team = new Team($event, $captain, $slot + 1);
            $this->entityManager->persist($team);
            $this->entityManager->persist(new TeamMember($team, $captain));
        }

        $this->announce($event);

        // Un second fait, et non un drapeau sur le premier : celui-ci dit la
        // naissance des camps, et c'est lui qui fait changer le mur de vue
        // (#97). Après `announce()`, donc après le `flush` : ce qui l'écoute
        // lit une base déjà écrite (doc/01-architecture.md §4.2).
        $this->bus->dispatch(new TeamsFormed($event->getId()));
    }

    /**
     * Affecter un joueur — ou l'en sortir, avec `null`.
     *
     * Déplacer plutôt que refuser : le geste du commissaire debout dans la
     * salle est « en fait, Malo est chez Zoé », pas « retire-le d'abord ».
     * L'ancienne appartenance est donc défaite, ce que la contrainte
     * `uniq_team_member_participant` exige de toute façon.
     *
     * Un capitaine, lui, ne change pas de camp : son équipe porte son nom, et
     * « l'équipe d'Alice » sans Alice, qui jouerait en face, n'a pas de sens.
     * Il peut en sortir, et y revenir.
     *
     * @throws InvalidTeam si un capitaine est envoyé dans l'équipe d'un autre
     */
    public function assign(Event $event, Participant $participant, ?Team $team): void
    {
        // Pendant et après le vote du slogan (#280), les équipes ne bougent
        // plus : un joueur déplacé donnerait ses points au slogan de sa
        // nouvelle équipe, ou voterait pour le sien.
        if ($event->slogansAreFrozen()) {
            throw new InvalidTeam('Le vote du slogan est ouvert : les équipes ne changent plus.');
        }

        foreach ($this->teams->ofEvent($event) as $own) {
            if (null !== $own->getCaptainId() && $own->getCaptainId() === $participant->getId()->toRfc4122() && null !== $team && $own !== $team) {
                throw new InvalidTeam(\sprintf('%s est capitaine de %s : un capitaine ne passe pas dans une autre équipe.', $participant->getNickname(), $own->getName()));
            }
        }

        $current = $this->members->of($event, $participant);

        if ($current?->getTeam() === $team) {
            return;
        }

        if (null !== $current) {
            // Y compris un capitaine : le dimanche matin, quelqu'un ne s'est
            // pas réveillé, et le commissaire doit pouvoir le sortir. Son
            // équipe garde son nom et son `captain_id` — la salle a appris
            // « l'équipe d'Alice » la veille, et le mur cesse simplement
            // d'afficher la mention « cap. ». Changer de capitaine est un
            // geste que le MVP n'a pas.
            $this->entityManager->remove($current);
            $this->entityManager->flush();
        }

        if (null !== $team) {
            $this->entityManager->persist(new TeamMember($team, $participant));
        }

        $this->announce($event, [$participant->getId()->toRfc4122()]);
    }

    /**
     * Renommer une équipe sur sa carte (#295) : elle garde ses joueurs, son
     * rang et sa couleur.
     *
     * Deux bornes. Le vote du slogan, comme pour tout geste de composition ;
     * et le premier tour publié : les matchs, leurs marchés et le mur portent
     * alors le nom, et un camp de marché ne se renomme pas sous les mises.
     *
     * @throws InvalidTeam nom vide, trop long ou déjà pris ; vote du slogan ;
     *                     tour déjà publié
     */
    public function rename(Event $event, Team $team, string $name): void
    {
        if ($event->slogansAreFrozen()) {
            throw new InvalidTeam('Le vote du slogan est ouvert : les équipes ne changent plus.');
        }

        if (!$this->acceptsNewTeams($event)) {
            throw new InvalidTeam('Le premier tour d\'équipes est publié : les noms des équipes ne changent plus.');
        }

        $name = self::cleanName($name);
        self::assertFree($name, $this->teams->ofEvent($event), $team);

        $team->rename($name);
        $this->announce($event, \array_map(
            static fn (TeamMember $member): string => $member->getParticipant()->getId()->toRfc4122(),
            $this->members->byTeam($event)[$team->getId()->toRfc4122()] ?? [],
        ));
    }

    /**
     * « Répartir au hasard » (#295) : les joueurs actifs encore sans équipe
     * vont dans les plus petites équipes, au hasard, à un joueur près
     * ({@see TeamSpread}).
     *
     * Un capitaine sorti de son équipe y retourne d'abord : il ne passe pas
     * dans une autre. Une seule annonce à la fin, comme un seul geste.
     *
     * @throws InvalidTeam vote du slogan ouvert, ou aucune équipe
     */
    public function spread(Event $event): void
    {
        if ($event->slogansAreFrozen()) {
            throw new InvalidTeam('Le vote du slogan est ouvert : les équipes ne changent plus.');
        }

        $teams = $this->teams->ofEvent($event);

        if ([] === $teams) {
            throw new InvalidTeam('Nomme d\'abord une équipe : il n\'y a nulle part où répartir.');
        }

        $byId = [];
        $sizes = [];
        $members = $this->members->byTeam($event);

        foreach ($teams as $team) {
            $id = $team->getId()->toRfc4122();
            $byId[$id] = $team;
            $sizes[$id] = \count($members[$id] ?? []);
        }

        $membership = $this->members->byParticipant($event);
        $loose = [];
        $placed = [];

        foreach ($this->participants->players($event) as $player) {
            $id = $player->getId()->toRfc4122();

            if (isset($membership[$id])) {
                continue;
            }

            $own = $this->captained($teams, $player);

            if ($own instanceof Team) {
                $this->entityManager->persist(new TeamMember($own, $player));
                ++$sizes[$own->getId()->toRfc4122()];
                $placed[] = $id;

                continue;
            }

            $loose[$id] = $player;
        }

        foreach (TeamSpread::of($sizes, \array_keys($loose), $this->random) as $player => $team) {
            $this->entityManager->persist(new TeamMember($byId[$team], $loose[$player]));
            $placed[] = $player;
        }

        if ([] !== $placed) {
            $this->announce($event, $placed);
        }
    }

    /**
     * Où ce joueur peut aller, d'une touche (#295) : les équipes, sauf la
     * sienne, et « Sans équipe » (`''`) s'il en a une. Un capitaine ne
     * s'offre que la sienne, ou la sortie. Rien pendant le vote du slogan.
     *
     * @param list<Team> $teams
     *
     * @return list<string> les identifiants des cibles, `''` pour la sortie
     */
    public function targets(Event $event, array $teams, Participant $player): array
    {
        if ($event->slogansAreFrozen()) {
            return [];
        }

        $current = $this->members->of($event, $player)?->getTeam()->getId()->toRfc4122() ?? '';
        $own = $this->captained($teams, $player)?->getId()->toRfc4122();
        $targets = '' === $current ? [] : [''];

        foreach ($teams as $team) {
            $id = $team->getId()->toRfc4122();

            if ($id !== $current && (null === $own || $id === $own)) {
                $targets[] = $id;
            }
        }

        return $targets;
    }

    /**
     * L'équipe dont ce joueur est le capitaine, s'il l'est.
     *
     * @param list<Team> $teams
     */
    private function captained(array $teams, Participant $player): ?Team
    {
        foreach ($teams as $team) {
            if ($team->getCaptainId() === $player->getId()->toRfc4122()) {
                return $team;
            }
        }

        return null;
    }

    /**
     * Le nom tel qu'on le range : espaces resserrés, ni vide ni trop long.
     *
     * @throws InvalidTeam
     */
    private static function cleanName(string $name): string
    {
        $name = \trim((string) \preg_replace('/\s+/u', ' ', $name));

        if ('' === $name) {
            throw new InvalidTeam('Donne un nom à l\'équipe.');
        }

        if (\mb_strlen($name) > Team::NAME_MAX_LENGTH) {
            throw new InvalidTeam(\sprintf('Le nom d\'une équipe tient en %d caractères au plus.', Team::NAME_MAX_LENGTH));
        }

        return $name;
    }

    /**
     * Personne d'autre ne porte ce nom, casse comprise.
     *
     * @param list<Team> $teams
     *
     * @throws InvalidTeam
     */
    private static function assertFree(string $name, array $teams, ?Team $renamed): void
    {
        foreach ($teams as $team) {
            if ($team !== $renamed && \mb_strtolower($team->getName()) === \mb_strtolower($name)) {
                throw new InvalidTeam(\sprintf('Une équipe s\'appelle déjà « %s ».', $team->getName()));
            }
        }
    }

    /**
     * La composition a bougé, et la salle peut l'apprendre.
     *
     * @param list<string> $moved les joueurs dont l'équipe, ou son nom, vient
     *                            de changer : leur téléphone se recharge
     */
    private function announce(Event $event, array $moved = []): void
    {
        $this->entityManager->flush();

        $this->bus->dispatch(new TeamsComposed($event->getId(), $moved));
    }
}
