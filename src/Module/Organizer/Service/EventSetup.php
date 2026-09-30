<?php

declare(strict_types=1);

namespace App\Module\Organizer\Service;

use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\EventRepository;
use App\Module\Organizer\Domain\EventDetails;
use App\Module\Organizer\Domain\Exception\InvalidSetup;
use App\Module\Organizer\Domain\GamesMode;
use App\Module\Organizer\Domain\PhasePlan;
use App\Module\Organizer\Domain\Programme;
use App\Module\Organizer\Domain\SetupStep;
use App\Shared\Config\BetclashConfig;
use App\Shared\Config\EventRules;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Ce que l'assistant écrit, étape par étape (#172). Chaque geste enregistre
 * le brouillon : l'organisateur peut partir et reprendre où il en était.
 *
 * Tout se modifie tant que personne n'est entré dans la partie, comme ses
 * règles (`Event::changeRules()`, ADR-039).
 */
final readonly class EventSetup
{
    private const string VOTE_ON_ALL_GAMES = 'all_games';

    /**
     * Les clés de `Titles\Domain\TitleKey` que le mode des jeux touche, que
     * ce module ne peut pas importer (doc/01-architecture.md §3.4).
     */
    private const string CREATOR_TITLE = 'best_creator';

    private const string ABSOLUTE_CHAMPION_TITLE = 'absolute_champion';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private EventRepository $events,
        private BetclashConfig $config,
        private SluggerInterface $slugger,
    ) {
    }

    /** Le premier « Continuer » : le brouillon naît, avec le programme et les règles par défaut. */
    public function create(User $owner, EventDetails $details): Event
    {
        $event = new Event(
            $details->name,
            $details->subtitle,
            $this->freeSlug($details->name),
            $this->config->event->timezone,
            $details->startsAt,
            $details->endsAt,
            $this->freeCode(),
            $this->config->defaultRules,
        );
        $event->describe($details->name, $details->subtitle, $details->venue, $details->startsAt, $details->endsAt);
        $event->giveTo($owner);
        $event->reachSetupStep(SetupStep::Format->value);

        $this->entityManager->wrapInTransaction(function () use ($event, $details): void {
            $this->entityManager->persist($event);
            $this->write($event, Programme::byDefault($details->startsAt, $details->endsAt));
        });

        return $event;
    }

    public function describe(Event $event, EventDetails $details): void
    {
        $this->refuseUnlessEditable($event);
        $event->describe($details->name, $details->subtitle, $details->venue, $details->startsAt, $details->endsAt);
        $this->entityManager->flush();
    }

    /**
     * Le programme remplace celui d'avant, d'un bloc. Aucune phase n'a
     * encore servi (rien ne s'active avant le lancement), donc rien ne
     * dépend d'elles.
     */
    public function reshape(Event $event, Programme $programme): void
    {
        $this->refuseUnlessEditable($event);

        $this->entityManager->wrapInTransaction(function () use ($event, $programme): void {
            foreach ($event->getPhases()->toArray() as $phase) {
                $this->entityManager->remove($phase);
            }

            $event->getPhases()->clear();
            // Les suppressions d'abord : Doctrine insère avant de supprimer,
            // et `uniq_core_phase_position` refuserait deux phases 1.
            $this->entityManager->flush();

            $this->write($event, $programme);
        });
    }

    public function changeRules(Event $event, EventRules $rules): void
    {
        $this->refuseUnlessEditable($event);
        $event->changeRules($rules);
        $this->entityManager->flush();
    }

    public function gamesModeOf(Event $event): GamesMode
    {
        return $this->programmeOf($event)->has(PhaseKind::Vote) ? GamesMode::Players : GamesMode::Organizer;
    }

    /**
     * L'organisateur choisit qui fait le catalogue (#173). Sans vote, le
     * programme perd sa phase de vote et les règles le titre de meilleur
     * créateur ; avec, ils les retrouvent, le vote juste avant la cérémonie
     * et le titre juste avant celui de champion absolu.
     */
    public function chooseGamesMode(Event $event, GamesMode $mode): void
    {
        $programme = $this->programmeOf($event);
        $rules = $event->getRules();

        // On remet toujours la partie d'aplomb, même sans changement de
        // mode : un vote retiré à l'étape 2 laisse sinon un titre de
        // créateur que personne ne pourra gagner.
        if (GamesMode::Organizer === $mode) {
            $rules = $rules->withoutTitle(self::CREATOR_TITLE);
        } else {
            $rules = $rules->withTitle(self::CREATOR_TITLE, self::ABSOLUTE_CHAMPION_TITLE);
        }

        if ((GamesMode::Players === $mode) !== $programme->has(PhaseKind::Vote)) {
            $this->reshape($event, GamesMode::Organizer === $mode ? $programme->without(PhaseKind::Vote) : $programme->add(PhaseKind::Vote, $this->voteTimeBefore($programme)));
        }

        $this->changeRules($event, $rules);
    }

    /**
     * « Ouvrir le lobby » (#175) : la partie devient joignable par son code.
     * Ce qui manque encore, c'est le récap qui le juge, avant.
     */
    public function openLobby(Event $event): void
    {
        if (EventStatus::Draft !== $event->getStatus()) {
            return;
        }

        $event->open();
        $this->entityManager->flush();
    }

    public function reach(Event $event, SetupStep $step): void
    {
        $event->reachSetupStep($step->value);
        $this->entityManager->flush();
    }

    /** Une partie où quelqu'un est déjà entré ne se modifie plus d'ici. */
    public function isEditable(Event $event): bool
    {
        return EventStatus::Draft === $event->getStatus()
            || (EventStatus::Open === $event->getStatus() && $event->getParticipants()->isEmpty());
    }

    /**
     * Le programme tel que la base le tient, pour que l'étape 2 le montre.
     */
    public function programmeOf(Event $event): Programme
    {
        return new Programme(\array_values(\array_map(
            static fn (Phase $phase): PhasePlan => new PhasePlan($phase->getKind(), $phase->getLabel(), $phase->getStartsAt()),
            $event->getPhases()->toArray(),
        )));
    }

    /** Un vote remis au programme se tient une heure avant la cérémonie, si elle a une heure. */
    private function voteTimeBefore(Programme $programme): ?\DateTimeImmutable
    {
        return \array_reverse($programme->phases)[0]->startsAt?->modify('-1 hour');
    }

    private function write(Event $event, Programme $programme): void
    {
        foreach ($programme->phases as $index => $plan) {
            // Un seul vote, sur tout le catalogue (ADR-035). La valeur est
            // celle de `Games\Domain\VoteScope::AllGames`, que ce module ne
            // peut pas importer (doc/01-architecture.md §3.4).
            $settings = PhaseKind::Vote === $plan->kind ? ['scope' => self::VOTE_ON_ALL_GAMES] : [];
            $this->entityManager->persist(new Phase($event, $index + 1, $plan->kind, $plan->label, $plan->startsAt, $settings));
        }

        $this->entityManager->flush();
    }

    private function refuseUnlessEditable(Event $event): void
    {
        if (!$this->isEditable($event)) {
            throw new InvalidSetup('Des joueurs sont déjà entrés dans la partie : elle ne se modifie plus d\'ici.');
        }
    }

    private function freeSlug(string $name): string
    {
        $base = \mb_substr($this->slugger->slug($name)->lower()->toString(), 0, Event::SLUG_MAX_LENGTH - 4);
        $base = '' === $base ? 'partie' : $base;
        $slug = $base;

        for ($n = 2; null !== $this->events->findOneBySlug($slug); ++$n) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }

    private function freeCode(): JoinCode
    {
        do {
            $code = JoinCode::random();
        } while (null !== $this->events->findOneByJoinCode($code));

        return $code;
    }
}
