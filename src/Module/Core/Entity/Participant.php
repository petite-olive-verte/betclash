<?php

declare(strict_types=1);

namespace App\Module\Core\Entity;

use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\ParticipantStatus;
use App\Module\Core\Domain\RecoveryCode;
use App\Module\Core\Repository\ParticipantRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Une personne dans un évènement : pseudo, avatar, rôle. Elle porte les points
 * et les jetons. La session anonyme suffit pour jouer ; un compte ne sert qu'à
 * garder son historique (#194).
 */
#[ORM\Entity(repositoryClass: ParticipantRepository::class)]
#[ORM\Table(name: 'core_participant')]
#[ORM\Index(name: 'idx_core_participant_user', columns: ['user_id'])]
#[ORM\UniqueConstraint(name: 'uniq_core_participant_nickname', columns: ['event_id', 'nickname'])]
#[ORM\UniqueConstraint(name: 'uniq_core_participant_nickname_key', columns: ['event_id', 'nickname_key'])]
class Participant
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Event::class, inversedBy: 'participants')]
    #[ORM\JoinColumn(name: 'event_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\Column(length: 24)]
    private string $nickname;

    /** Le pseudo sans casse ni accents : c'est lui qui porte l'unicité. */
    #[ORM\Column(name: 'nickname_key', length: 32)]
    private string $nicknameKey;

    #[ORM\Column(length: 32)]
    private string $avatar;

    #[ORM\Column(length: 16, enumType: ParticipantRole::class)]
    private ParticipantRole $role;

    #[ORM\Column(length: 16, enumType: ParticipantStatus::class)]
    private ParticipantStatus $status = ParticipantStatus::Active;

    #[ORM\Column(name: 'joined_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $joinedAt;

    #[ORM\Column(name: 'last_seen_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $lastSeenAt;

    /**
     * Le jeton du dernier lien de reprise donné par le commissaire, s'il n'a
     * pas encore servi (MVP-19, doc/13-tickets.md §1).
     *
     * Il rend le lien **à usage unique** : la signature seule le laisserait
     * rejouer autant de fois qu'on veut pendant ses dix minutes, et un QR
     * s'attrape en photo par-dessus une épaule. Demander un nouveau lien
     * écrase celui-ci ; le consommer l'efface.
     */
    #[ORM\Column(name: 'recovery_nonce', length: 32, nullable: true)]
    private ?string $recoveryNonce = null;

    /**
     * L'empreinte du code de reprise à 4 chiffres (#192, ADR-044). Vide pour
     * un participant entré avant : « Afficher », dans ses paramètres, lui en
     * tire un.
     */
    #[ORM\Column(name: 'recovery_code_hash', length: 72, nullable: true)]
    private ?string $recoveryCodeHash = null;

    /**
     * Le compte auquel le joueur a rattaché sa partie (« Garder mon
     * historique », #194, ADR-046). Il ne donne aucun droit dans la partie :
     * ni desk, ni reprise de session. Il garde.
     */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $account = null;

    /**
     * Quand ce spectateur a demandé à jouer (#264), tant que le greffier n'a
     * pas répondu. Le retardataire d'une partie lancée entre dans le public :
     * c'est le desk qui le fait entrer dans l'appariement.
     */
    #[ORM\Column(name: 'play_requested_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $playRequestedAt = null;

    public function __construct(
        Event $event,
        Nickname $nickname,
        string $avatar,
        ParticipantRole $role,
    ) {
        $this->id = Uuid::v7();
        $this->event = $event;
        $this->nickname = $nickname->value;
        $this->nicknameKey = $nickname->key;
        $this->avatar = $avatar;
        $this->role = $role;
        $this->joinedAt = new \DateTimeImmutable();
        $this->lastSeenAt = $this->joinedAt;
        $event->addParticipant($this);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getNickname(): string
    {
        return $this->nickname;
    }

    public function getNicknameKey(): string
    {
        return $this->nicknameKey;
    }

    public function getAvatar(): string
    {
        return $this->avatar;
    }

    /**
     * Le joueur change de pseudo ou d'avatar depuis ses paramètres (#188).
     * L'unicité du pseudo dans la partie est vérifiée par `EditProfile`, et
     * tenue par l'index unique de la clé.
     *
     * Les camps des marchés déjà ouverts gardent l'ancien nom : c'est sous
     * celui-là que la salle a parié.
     */
    public function editProfile(Nickname $nickname, string $avatar): void
    {
        $this->nickname = $nickname->value;
        $this->nicknameKey = $nickname->key;
        $this->avatar = $avatar;
    }

    public function getRole(): ParticipantRole
    {
        return $this->role;
    }

    public function setRole(ParticipantRole $role): void
    {
        $this->role = $role;
    }

    /**
     * Un spectateur demande à jouer (#264). Sans effet pour qui joue déjà, a
     * déjà demandé, ou a quitté la partie : le bouton ne s'offre pas à eux,
     * et un double appui ne repousse pas sa place dans la file.
     */
    public function askToPlay(): void
    {
        if ($this->canBeAdmitted() && null === $this->playRequestedAt) {
            $this->playRequestedAt = new \DateTimeImmutable();
        }
    }

    public function wantsToPlay(): bool
    {
        return null !== $this->playRequestedAt;
    }

    public function getPlayRequestedAt(): ?\DateTimeImmutable
    {
        return $this->playRequestedAt;
    }

    /**
     * Le greffier peut-il faire jouer ce participant ? Un spectateur encore
     * dans la partie, qu'il l'ait demandé ou non : un joueur joue déjà, et un
     * forfait ne revient pas par ce chemin.
     */
    public function canBeAdmitted(): bool
    {
        return ParticipantRole::Spectator === $this->role && ParticipantStatus::Active === $this->status;
    }

    /**
     * Le greffier valide : le spectateur devient joueur, et entre dans
     * l'appariement du prochain tour généré. Un tour déjà publié ne change
     * pas — c'est `GenerateRound` qui lit les joueurs, pas la publication.
     */
    public function admitToPlay(): void
    {
        $this->role = ParticipantRole::Player;
        $this->playRequestedAt = null;
    }

    /** Le greffier ne valide pas : il reste dans le public. */
    public function declineToPlay(): void
    {
        $this->playRequestedAt = null;
    }

    public function getStatus(): ParticipantStatus
    {
        return $this->status;
    }

    public function getJoinedAt(): \DateTimeImmutable
    {
        return $this->joinedAt;
    }

    public function getLastSeenAt(): \DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function seen(): void
    {
        $this->lastSeenAt = new \DateTimeImmutable();
    }

    /**
     * Le commissaire demande un lien de reprise pour ce joueur. Le jeton rendu
     * n'est valable que jusqu'au prochain, ou jusqu'à son usage.
     */
    public function openRecovery(): string
    {
        return $this->recoveryNonce = \bin2hex(\random_bytes(16));
    }

    /**
     * Ce jeton est-il celui du lien en cours ? C'est ce que l'écran de
     * confirmation regarde : un lien mort se dit tout de suite, et non après
     * que le joueur a appuyé.
     */
    public function awaitsRecovery(string $nonce): bool
    {
        return null !== $this->recoveryNonce && \hash_equals($this->recoveryNonce, $nonce);
    }

    /** Le lien a servi : il ne resservira pas. */
    public function consumeRecovery(string $nonce): bool
    {
        if (!$this->awaitsRecovery($nonce)) {
            return false;
        }

        $this->recoveryNonce = null;

        return true;
    }

    public function getAccount(): ?User
    {
        return $this->account;
    }

    /** Rattacher sa partie à un compte (#194). Un autre compte la reprend. */
    public function keepWith(User $account): void
    {
        $this->account = $account;
    }

    /**
     * Un code de reprise neuf (#192) : l'ancien ne vaut plus. Le code en clair
     * n'est rendu qu'ici, pour être montré une fois.
     */
    public function drawRecoveryCode(): string
    {
        $code = RecoveryCode::draw();
        $this->recoveryCodeHash = RecoveryCode::hash($code);

        return $code;
    }

    /** Ce code tapé est-il le bon ? Faux tant qu'aucun code n'a été tiré. */
    public function hasRecoveryCode(string $typed): bool
    {
        return null !== $this->recoveryCodeHash && RecoveryCode::matches($typed, $this->recoveryCodeHash);
    }

    /**
     * Forfait : le participant garde ses points, ses jetons et son historique,
     * mais il ne joue plus et ne mise plus.
     *
     * Ses duels en suspens sont **annulés**, et aucun joker n'est refabriqué
     * pour prendre sa place — celui qu'il tenait en joker est emporté comme les
     * siens (#135). Le tour est déjà publié : sa file ne se renumérote pas après
     * coup. L'adversaire se retrouve sans duel ce tour-ci, et le tour suivant se
     * recompose sans le partant (MVP-19, doc/08-appariement-suisse.md §6).
     */
    public function withdraw(): void
    {
        $this->status = ParticipantStatus::Withdrawn;
        $this->playRequestedAt = null;
    }
}
