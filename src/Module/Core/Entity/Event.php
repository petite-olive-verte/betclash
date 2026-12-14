<?php

declare(strict_types=1);

namespace App\Module\Core\Entity;

use App\Module\Core\Domain\DeskDay;
use App\Module\Core\Domain\EventMode;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Exception\InvalidDiscard;
use App\Module\Core\Domain\Exception\InvalidPhase;
use App\Module\Core\Domain\Exception\InvalidRestart;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Domain\PhaseStatus;
use App\Module\Core\Domain\StaffPassword;
use App\Module\Core\Domain\Theme;
use App\Module\Core\Repository\EventRepository;
use App\Shared\Config\EventRules;
use App\Shared\Config\InvalidRules;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Une édition d'une rencontre. Racine de tout : chaque table métier porte son
 * identifiant, qui sert de clé de partition aux autorisations et aux topics.
 */
#[ORM\Entity(repositoryClass: EventRepository::class)]
#[ORM\Table(name: 'core_event')]
#[ORM\UniqueConstraint(name: 'uniq_core_event_slug', columns: ['slug'])]
#[ORM\UniqueConstraint(name: 'uniq_core_event_join_code', columns: ['join_code'])]
#[ORM\Index(name: 'idx_core_event_restarted_from', columns: ['restarted_from_id'])]
#[ORM\Index(name: 'idx_core_event_owner', columns: ['owner_user_id'])]
#[ORM\HasLifecycleCallbacks]
class Event
{
    /** La largeur de la colonne : un slug suffixé qui déborde serait tronqué, donc faux. */
    public const int SLUG_MAX_LENGTH = 80;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: 80)]
    private string $name;

    #[ORM\Column(length: 40)]
    private string $edition;

    #[ORM\Column(length: self::SLUG_MAX_LENGTH)]
    private string $slug;

    #[ORM\Column(name: 'join_code', length: 6)]
    private string $joinCode;

    #[ORM\Column(length: 16, enumType: EventStatus::class)]
    private EventStatus $status = EventStatus::Draft;

    /**
     * De quelle soirée la partie part (#298), choisi à sa création et fixé
     * ensuite : l'Olympiade, ou les Jeux de Noël Lyve.
     */
    #[ORM\Column(length: 20, enumType: EventMode::class)]
    private EventMode $mode;

    #[ORM\Column(name: 'starts_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $startsAt;

    #[ORM\Column(name: 'ends_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endsAt;

    #[ORM\Column(length: 40)]
    private string $timezone;

    /** Le lieu, facultatif : « Le jardin de Malo » (#172). */
    #[ORM\Column(length: 80, nullable: true)]
    private ?string $venue = null;

    /**
     * L'étape de l'assistant de création que l'organisateur a atteinte, de 1
     * à 6 (#172). « Reprendre » y ramène un brouillon.
     */
    #[ORM\Column(name: 'setup_step', type: Types::SMALLINT, options: ['default' => 1])]
    private int $setupStep = 1;

    /**
     * Les règles de cette partie (#171), telles que `EventRules::toArray()`
     * les écrit : barèmes, manches, jetons, plafond, titres. Elles se lisent
     * par `getRules()`, jamais ici.
     *
     * @var array<array-key, mixed>
     */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
    private array $rules;

    /** Les règles relues, gardées le temps de la requête : on les lit à chaque manche. */
    private ?EventRules $readRules = null;

    /**
     * Ce que le vidéoprojecteur montre, et le duel qu'il suit le cas échéant
     * (MVP-18). C'est une donnée de la **partie**, et non de la session du
     * desk qui l'a choisie : le mur est un autre navigateur, sans cookie ni
     * participant, et il doit retrouver son réglage après un redémarrage.
     */
    #[ORM\Column(name: 'master_view', length: 16, enumType: MasterView::class)]
    private MasterView $masterView = MasterView::Lobby;

    /**
     * Le mode d'affichage que le commissaire a forcé sur le mur, ou `null`
     * s'il suit l'heure de la partie (#139). Donnée de la **partie** pour la
     * même raison que la vue : une salle tamisée se rattrape depuis le desk, et
     * le réglage doit survivre au redémarrage du vidéoprojecteur.
     */
    #[ORM\Column(name: 'master_theme', length: 8, nullable: true, enumType: Theme::class)]
    private ?Theme $masterTheme = null;

    /** Le duel épinglé depuis le desk, sans clé étrangère : c'est un autre module. */
    #[ORM\Column(name: 'master_focus_duel_id', type: UuidType::NAME, nullable: true)]
    private ?Uuid $masterFocusDuelId = null;

    /**
     * Le match d'équipe auquel le mur est accroché : le verdict que le
     * greffier vient de confirmer, tenu jusqu'à « Match suivant » (ADR-030).
     * Jumelle de l'épingle du duel, et sans clé étrangère pour la même raison.
     */
    #[ORM\Column(name: 'master_focus_match_id', type: UuidType::NAME, nullable: true)]
    private ?Uuid $masterFocusMatchId = null;

    /**
     * Le mot de passe commissaire de cette partie (#246), choisi par son
     * organisateur. En clair, pour qu'il le relise et le dicte le jour J :
     * un mot de passe de salle se transmet à voix haute. Nul, la partie
     * s'ouvre avec celui du serveur, `BETCLASH_STAFF_PASSWORD`.
     */
    #[ORM\Column(name: 'staff_password', length: 255, nullable: true)]
    private ?string $staffPassword = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /**
     * La partie que celle-ci relance, s'il y en a une (#147).
     *
     * C'est la **lignée**, et c'est elle qui garde l'archive adressable : la
     * relance lui prend son code de partie, et sans ce lien son nouveau code
     * n'existerait plus que le temps d'un affichage. La section Direction
     * remonte la chaîne pour le dire au commissaire.
     */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'restarted_from_id', nullable: true, onDelete: 'SET NULL')]
    private ?self $restartedFrom = null;

    /**
     * L'organisateur, dont le compte a créé la partie (#170). Commissaire de
     * droit. `null` pour une partie montée par `seed` ou `playtest` tant que
     * personne ne l'a rattachée (`betclash:event:owner`).
     */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'owner_user_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $owner = null;

    /** @var Collection<int, Phase> */
    #[ORM\OneToMany(targetEntity: Phase::class, mappedBy: 'event', cascade: ['persist'])]
    #[ORM\OrderBy(['position' => Criteria::ASC])]
    private Collection $phases;

    /** @var Collection<int, Participant> */
    #[ORM\OneToMany(targetEntity: Participant::class, mappedBy: 'event', cascade: ['persist'])]
    private Collection $participants;

    public function __construct(
        string $name,
        string $edition,
        string $slug,
        string $timezone,
        \DateTimeImmutable $startsAt,
        ?\DateTimeImmutable $endsAt,
        JoinCode $joinCode,
        EventRules $rules,
        EventMode $mode = EventMode::Olympiade,
    ) {
        $this->id = Uuid::v7();
        $this->mode = $mode;
        $this->name = $name;
        $this->edition = $edition;
        $this->slug = $slug;
        $this->timezone = $timezone;
        $this->startsAt = $startsAt;
        $this->endsAt = $endsAt;
        $this->joinCode = $joinCode->value;
        $this->rules = $rules->toArray();
        $this->readRules = $rules;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
        $this->phases = new ArrayCollection();
        $this->participants = new ArrayCollection();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getMode(): EventMode
    {
        return $this->mode;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getEdition(): string
    {
        return $this->edition;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function getJoinCode(): JoinCode
    {
        return JoinCode::fromString($this->joinCode);
    }

    public function getStatus(): EventStatus
    {
        return $this->status;
    }

    /**
     * La partie est-elle lancée ?
     *
     * La question que trois modules posent avant d'écrire quoi que ce soit qui
     * touche aux points ou aux jetons (MVP-19b, #96), et que le desk pose avant
     * d'afficher un formulaire. `Core\Domain\Launch` en tire la phrase.
     */
    public function isRunning(): bool
    {
        return EventStatus::Running === $this->status;
    }

    /**
     * La partie accueille-t-elle encore des joueurs (#264) ? Ouverte, ou
     * lancée : avant, il n'y a pas de salle ; après, plus de tour à jouer.
     * C'est la question que pose le spectateur qui demande à jouer, et le
     * desk qui le fait jouer.
     */
    public function welcomesPlayers(): bool
    {
        return \in_array($this->status, [EventStatus::Open, EventStatus::Running], true);
    }

    /**
     * La partie est-elle terminée ? Oui dès que sa cérémonie s'est ouverte
     * (#170) : rien ne rend une partie `finished` aujourd'hui (voir
     * `stepAside()`), et il n'y a plus rien à piloter une fois les titres
     * lancés.
     */
    public function isOver(): bool
    {
        if (EventStatus::Finished === $this->status) {
            return true;
        }

        foreach ($this->phases as $phase) {
            if (PhaseKind::Ceremony === $phase->getKind() && PhaseStatus::Pending !== $phase->getStatus()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Les règles de cette partie, et non celles de `betclash.yaml` : c'est
     * elles qu'on lit pour régler un duel, créditer des jetons ou ouvrir un
     * marché (#171).
     */
    public function getRules(): EventRules
    {
        return $this->readRules ??= EventRules::fromArray($this->rules);
    }

    /**
     * L'organisateur change les règles de sa partie. Tant que personne n'y
     * est entré seulement : un barème qui change en cours de partie
     * fausserait des points déjà versés, et une cagnotte de départ changée
     * après les premières entrées en donnerait deux dans la même salle.
     *
     * @throws InvalidRules si la partie est lancée, ou si des joueurs y sont déjà entrés
     */
    public function changeRules(EventRules $rules): void
    {
        if (EventStatus::Draft !== $this->status && (EventStatus::Open !== $this->status || !$this->participants->isEmpty())) {
            throw new InvalidRules('Des joueurs sont déjà entrés dans la partie : ses règles ne changent plus.');
        }

        $this->rules = $rules->toArray();
        $this->readRules = $rules;
    }

    public function getVenue(): ?string
    {
        return $this->venue;
    }

    /**
     * L'organisateur renomme sa partie ou la déplace (#172). Le slug ne
     * suit pas : c'est une adresse, et elle a pu circuler.
     */
    public function describe(string $name, string $edition, ?string $venue, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt): void
    {
        $this->name = $name;
        $this->edition = $edition;
        $this->venue = $venue;
        $this->startsAt = $startsAt;
        $this->endsAt = $endsAt;
    }

    public function getSetupStep(): int
    {
        return $this->setupStep;
    }

    /** L'assistant est allé jusque-là ; revenir en arrière ne l'oublie pas. */
    public function reachSetupStep(int $step): void
    {
        $this->setupStep = \max($this->setupStep, $step);
    }

    public function getStartsAt(): \DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function getEndsAt(): ?\DateTimeImmutable
    {
        return $this->endsAt;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function getMasterView(): MasterView
    {
        return $this->masterView;
    }

    public function getMasterTheme(): ?Theme
    {
        return $this->masterTheme;
    }

    /** `null` rend le mur à l'heure de la partie. */
    public function forceMasterTheme(?Theme $theme): void
    {
        $this->masterTheme = $theme;
    }

    public function getMasterFocusDuelId(): ?Uuid
    {
        return $this->masterFocusDuelId;
    }

    public function getMasterFocusMatchId(): ?Uuid
    {
        return $this->masterFocusMatchId;
    }

    /**
     * On pose la vue du mur. L'épingle, elle, ne bouge pas.
     *
     * Deux mains appellent : le commissaire, depuis l'onglet « Écran » de son
     * desk, et la partie elle-même quand un moment du programme s'ouvre
     * (MVP-18b, ADR-020).
     */
    public function project(MasterView $view): void
    {
        $this->masterView = $view;
    }

    /**
     * Le commissaire demande à la vue « duel » de suivre celui-ci — ou, avec
     * `null`, de reprendre le duel du moment.
     *
     * L'épingle **survit** au passage par une autre vue : projeter le
     * classement trente secondes puis revenir au duel ne doit pas obliger à
     * réépingler. Une épingle devenue caduque ne coince rien non plus — la
     * règle d'élection ne l'honore que tant que le duel reste projetable.
     *
     * Elle ne survit pas au **coup d'envoi** du duel suivant, qui rend la main
     * à la règle d'élection : c'est un choix manuel, et un choix manuel tient
     * jusqu'au moment suivant (MVP-18b, ADR-020).
     */
    public function follow(?Uuid $duelId): void
    {
        $this->masterView = MasterView::Duel;
        $this->masterFocusDuelId = $duelId;
    }

    /**
     * Le mur s'accroche à ce match-là — le verdict qu'on vient de confirmer,
     * ou celui du moment avec `null`.
     *
     * C'est la jumelle de `follow()` pour le dimanche. Elle en diffère sur un
     * point : il n'y a pas d'épingle du commissaire côté match, donc une seule
     * main écrit ici, celle du greffier (ADR-030).
     */
    public function followMatch(?Uuid $matchId): void
    {
        $this->masterView = MasterView::TeamMatch;
        $this->masterFocusMatchId = $matchId;
    }

    /**
     * Le greffier rend le mur à la file : l'accroche tombe, la vue ne bouge
     * pas.
     *
     * C'est ce qui sépare « Duel suivant » d'un choix de vue. Si le
     * commissaire a posé le classement entre-temps, relâcher le verdict ne
     * doit pas lui reprendre le mur (ADR-030).
     */
    public function releaseDuel(): void
    {
        $this->masterFocusDuelId = null;
    }

    /** Le même geste, côté dimanche. */
    public function releaseMatch(): void
    {
        $this->masterFocusMatchId = null;
    }

    /** Le mur est-il accroché à ce duel-là ? */
    public function isFocusedOnDuel(Uuid $duelId): bool
    {
        return $this->masterFocusDuelId?->equals($duelId) ?? false;
    }

    /** Le mur est-il accroché à ce match-là ? */
    public function isFocusedOnMatch(Uuid $matchId): bool
    {
        return $this->masterFocusMatchId?->equals($matchId) ?? false;
    }

    /** Cette vue-là est-elle déjà celle du mur ? */
    public function projects(MasterView $view): bool
    {
        return $view === $this->masterView;
    }

    /** Le mur montre-t-il déjà le duel du moment, sans épingle pour le retenir ? */
    public function followsTheDuelOfTheMoment(): bool
    {
        return MasterView::Duel === $this->masterView && null === $this->masterFocusDuelId;
    }

    /** Le même prédicat, côté dimanche. */
    public function followsTheMatchOfTheMoment(): bool
    {
        return MasterView::TeamMatch === $this->masterView && null === $this->masterFocusMatchId;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Ouvre le lobby : à partir de là, on rejoint par le code.
     */
    public function open(): void
    {
        if (EventStatus::Draft !== $this->status) {
            throw new \DomainException(\sprintf('Un évènement « %s » ne s\'ouvre pas.', $this->status->value));
        }

        $this->status = EventStatus::Open;
    }

    /**
     * Lancer la partie : la première phase du programme devient active, et
     * tout ce qui touche aux points et aux jetons s'ouvre
     * (doc/03-flow-partie.md §1).
     *
     * Les deux prérequis qu'on garde du §1 : deux participants au moins, et un
     * programme. Le troisième — un catalogue de duel assez fourni — n'est pas
     * vérifié ici : depuis #99, le nombre de tours **est** le nombre de jeux de
     * duel au catalogue, l'onglet « Les jeux » du desk l'affiche avant le
     * lancement, et `GenerateRound` refuse avec un message lisible le jour où
     * il n'en reste plus.
     */
    public function start(): void
    {
        if (EventStatus::Open !== $this->status) {
            throw new InvalidPhase(\sprintf('Une partie « %s » ne se lance pas.', $this->status->value));
        }

        if ($this->participants->count() < 2) {
            throw new InvalidPhase('Il faut au moins deux participants pour lancer la partie.');
        }

        $first = $this->phaseAt(1);

        if (!$first instanceof Phase) {
            throw new InvalidPhase('Le programme de cette partie ne compte aucune phase.');
        }

        $this->status = EventStatus::Running;
        $first->activate();
    }

    /**
     * La partie s'efface au profit de sa relance (#147).
     *
     * Elle passe `archived` et rend son code de partie, que la partie neuve
     * reprendra : les téléphones, le mur et le desk gardent ainsi leur
     * adresse, et c'est toute la promesse « personne ne retape rien ». Son
     * slug est suffixé pour la même raison inversée — le slug canonique reste
     * sur la partie vivante, que `betclash:seed` résout par lui.
     *
     * Les deux index uniques sont **totaux** et non différés : c'est
     * l'appelant qui doit vider l'unité de travail avant d'insérer la partie
     * neuve, comme `ChangePhase` le fait pour `uniq_core_phase_active`.
     *
     * C'est un écart à doc/03-flow-partie.md §1, qui ne déclare `archived` que
     * depuis `finished` : rien ne rend une partie `finished` aujourd'hui, et
     * ouvrir ce chemin rendrait desk, mur et téléphones introuvables. Cette
     * archive n'a rien à révoquer non plus — ses sessions ont déjà déménagé
     * vers la partie neuve.
     */
    public function stepAside(JoinCode $code, string $slug): void
    {
        $this->refuseRestartUnlessLive();

        $this->status = EventStatus::Archived;
        $this->joinCode = $code->value;
        $this->slug = $slug;
    }

    /**
     * L'organisateur supprime une partie qu'il n'a pas lancée (#253,
     * ADR-051) : elle passe en archive, invisible de « Mes évènements » et des
     * téléphones, sans rien effacer. Elle garde son code : en prendre un neuf
     * libérerait l'ancien, et un vieux QR mènerait chez quelqu'un d'autre.
     *
     * @throws InvalidDiscard si la partie a été lancée ou n'est plus en circulation
     */
    public function discard(): void
    {
        $this->refuseDiscardUnlessUnlaunched();

        $this->status = EventStatus::Archived;
    }

    /**
     * La garde de `discard()`, que l'écran pose avant toute écriture, comme
     * `refuseRestartUnlessLive()` pour la relance. Une partie lancée, même
     * terminée, ne se supprime pas : c'est l'Olympiade qu'on protège.
     *
     * @throws InvalidDiscard si la partie a été lancée ou n'est plus en circulation
     */
    public function refuseDiscardUnlessUnlaunched(): void
    {
        if (!\in_array($this->status, [EventStatus::Draft, EventStatus::Open], true)) {
            throw new InvalidDiscard(EventStatus::Archived === $this->status ? 'Cette partie est déjà supprimée.' : 'Une partie lancée ne se supprime pas.');
        }
    }

    /**
     * La partie se prête-t-elle encore à une relance ?
     *
     * La garde vit ici pour ne dépendre d'aucun écran, et `stepAside()`
     * l'applique de toute façon. Mais son appelant doit pouvoir la poser
     * **avant** d'ouvrir sa transaction : une exception qui remonte d'un
     * `wrapInTransaction` ferme le gestionnaire d'entités, et le desk qui
     * rattrape ce refus pour en faire un message relit ensuite la partie pour
     * rendre sa page — il n'obtiendrait qu'un incident.
     *
     * @throws InvalidRestart si la partie n'est ni ouverte ni lancée
     */
    public function refuseRestartUnlessLive(): void
    {
        if (!\in_array($this->status, [EventStatus::Open, EventStatus::Running], true)) {
            throw new InvalidRestart(\sprintf('Une partie « %s » ne se relance pas.', $this->status->label()));
        }
    }

    /** Cette partie est la relance de celle-là, et elle en garde l'organisateur et son mot de passe commissaire. */
    public function restarts(self $previous): void
    {
        $this->owner = $previous->owner;
        $this->staffPassword = $previous->staffPassword;
        $this->restartedFrom = $previous;
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function getStaffPassword(): ?string
    {
        return $this->staffPassword;
    }

    public function changeStaffPassword(StaffPassword $password): void
    {
        $this->staffPassword = $password->value;
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->owner?->getId()->equals($user->getId()) ?? false;
    }

    /** La partie passe à ce compte : c'est lui qui la retrouve dans « Mes évènements ». */
    public function giveTo(User $owner): void
    {
        $this->owner = $owner;
    }

    public function getRestartedFrom(): ?self
    {
        return $this->restartedFrom;
    }

    /**
     * Les parties que celle-ci a remplacées, de la plus récente à la plus
     * ancienne. C'est ce que la section Direction affiche pour que le code
     * d'une archive reste lisible à toute profondeur.
     *
     * @return list<self>
     */
    public function lineage(): array
    {
        $lineage = [];

        for ($previous = $this->restartedFrom; $previous instanceof self; $previous = $previous->restartedFrom) {
            $lineage[] = $previous;
        }

        return $lineage;
    }

    /**
     * La partie joue-t-elle des duels ? Sans eux (les Jeux de Noël Lyve,
     * #298), ni draft, ni grille, ni classement individuel : les écrans
     * taisent ce qui s'y rapporte.
     */
    public function playsDuels(): bool
    {
        return $this->hasPhase(PhaseKind::Duels);
    }

    /** La partie a-t-elle un vote du meilleur jeu ? */
    public function votesForBestGame(): bool
    {
        return $this->hasPhase(PhaseKind::Vote);
    }

    /** Le programme compte-t-il une phase de ce type ? */
    public function hasPhase(PhaseKind $kind): bool
    {
        foreach ($this->phases as $phase) {
            if ($kind === $phase->getKind()) {
                return true;
            }
        }

        return false;
    }

    /** La phase que le lancement ouvrira. */
    public function getFirstPhase(): ?Phase
    {
        return $this->phaseAt(1);
    }

    /** La phase en cours, s'il y en a une. */
    public function getActivePhase(): ?Phase
    {
        foreach ($this->phases as $phase) {
            if ($phase->isActive()) {
                return $phase;
            }
        }

        return null;
    }

    /** La phase qui suit celle-ci dans le programme, s'il en reste une. */
    public function getPhaseAfter(Phase $phase): ?Phase
    {
        return $this->phaseAt($phase->getPosition() + 1);
    }

    private function phaseAt(int $position): ?Phase
    {
        foreach ($this->phases as $phase) {
            if ($position === $phase->getPosition()) {
                return $phase;
            }
        }

        return null;
    }

    /**
     * Le jour de l'espace commissaire (#257), lu sur les phases atteintes.
     * Une partie lancée reste au samedi tant que la phase des équipes n'a pas
     * commencé, et au dimanche ensuite, vote et cérémonie compris. La phase
     * Slogans (#279), active, est déjà un jour d'équipes : on y compose les
     * équipes et on lit leurs slogans.
     *
     * @phpstan-impure il se relit sur les phases, que `Phase::activate()` et
     *                 `Phase::close()` changent sans passer par la partie
     */
    public function deskDay(): DeskDay
    {
        if (\in_array($this->status, [EventStatus::Draft, EventStatus::Open], true)) {
            return DeskDay::BeforeLaunch;
        }

        return $this->hasReached(PhaseKind::TeamMatches) || PhaseKind::Slogans === $this->getActivePhase()?->getKind() ? DeskDay::Sunday : DeskDay::Saturday;
    }

    /**
     * Un vote (du meilleur jeu ou du slogan), ou à défaut la cérémonie, a-t-il
     * commencé ? La remise des prix se prépare.
     *
     * @phpstan-impure pour la même raison que `deskDay()`
     */
    public function hasReachedTheVote(): bool
    {
        return $this->hasReached(PhaseKind::Vote) || $this->hasReached(PhaseKind::SloganVote) || $this->hasReached(PhaseKind::Ceremony);
    }

    /**
     * La partie a-t-elle une phase Slogans ? Le desk n'en montre la section
     * qu'alors (#279).
     */
    public function writesSlogans(): bool
    {
        return $this->hasPhase(PhaseKind::Slogans);
    }

    /**
     * Les slogans s'écrivent-ils ? Dès l'ouverture de leur phase, tant que la
     * partie tourne (#279), et jusqu'à l'ouverture de leur vote (#280).
     *
     * @phpstan-impure pour la même raison que `deskDay()`
     */
    public function takesSlogans(): bool
    {
        return $this->isRunning() && $this->hasReached(PhaseKind::Slogans) && !$this->slogansAreFrozen();
    }

    /**
     * Le vote du slogan est-il ouvert, ou passé ? Les slogans sont figés : on
     * vote sur ce qui est écrit (#280).
     *
     * @phpstan-impure pour la même raison que `deskDay()`
     */
    public function slogansAreFrozen(): bool
    {
        return $this->hasReached(PhaseKind::SloganVote);
    }

    private function hasReached(PhaseKind $kind): bool
    {
        foreach ($this->phases as $phase) {
            if ($kind === $phase->getKind() && PhaseStatus::Pending !== $phase->getStatus()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Collection<int, Phase>
     */
    public function getPhases(): Collection
    {
        return $this->phases;
    }

    public function addPhase(Phase $phase): void
    {
        if (!$this->phases->contains($phase)) {
            $this->phases->add($phase);
        }
    }

    /**
     * @return Collection<int, Participant>
     */
    public function getParticipants(): Collection
    {
        return $this->participants;
    }

    public function addParticipant(Participant $participant): void
    {
        if (!$this->participants->contains($participant)) {
            $this->participants->add($participant);
        }
    }

    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
