<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Core\Domain\Avatar;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Exception\AvatarAlreadyTaken;
use App\Module\Core\Domain\Exception\NicknameAlreadyTaken;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Session;
use App\Module\Core\Event\ParticipantJoined;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Core\Security\SessionCookie;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Entrer dans la partie : un participant, une session, un évènement de
 * domaine (doc/05-flow-invitation.md §3). La cagnotte de départ, elle, sera
 * créditée par le module Betting qui écoute `ParticipantJoined` (MVP-07).
 *
 * Une partie lancée n'apparie personne d'office : le retardataire qui veut
 * jouer entre dans le public avec une demande, et le greffier le fait entrer
 * dans l'appariement depuis le desk (#264, `PlayRequest::admit()`).
 */
final readonly class JoinEvent
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ParticipantRepository $participants,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @throws NicknameAlreadyTaken si quelqu'un joue déjà sous ce pseudo
     * @throws AvatarAlreadyTaken   si quelqu'un porte déjà cet avatar
     */
    public function __invoke(
        Event $event,
        Nickname $nickname,
        string $avatar,
        ParticipantRole $role,
        ?string $userAgent = null,
    ): JoinResult {
        if (null !== $this->participants->findOneByNickname($event, $nickname)) {
            throw new NicknameAlreadyTaken(\sprintf('« %s » est déjà dans la partie.', $nickname->value));
        }

        // Après le pseudo : un joueur qui revient sous le sien doit lire
        // « C'est toi ? », pas qu'on lui a pris son avatar.
        if (\in_array($avatar, Avatar::unavailable($this->participants->wornAvatars($event)), true)) {
            throw new AvatarAlreadyTaken('Cet avatar est déjà pris. Choisis-en un autre.');
        }

        $late = ParticipantRole::Player === $role && EventStatus::Running === $event->getStatus();

        if ($late) {
            $role = ParticipantRole::Spectator;
        }

        $token = SessionCookie::newToken();
        $code = '';

        try {
            $participant = $this->entityManager->wrapInTransaction(
                static function (EntityManagerInterface $entityManager) use ($event, $nickname, $avatar, $role, $late, $userAgent, $token, &$code): Participant {
                    $participant = new Participant($event, $nickname, $avatar, $role);

                    if ($late) {
                        $participant->askToPlay();
                    }

                    // Le code de reprise naît avec le participant (#192).
                    $code = $participant->drawRecoveryCode();
                    $entityManager->persist($participant);
                    $entityManager->persist(new Session(
                        $participant,
                        SessionCookie::hash($token),
                        null === $userAgent ? null : \mb_substr($userAgent, 0, 120),
                    ));

                    return $participant;
                },
            );
        } catch (UniqueConstraintViolationException $collision) {
            // Deux téléphones ont validé le même pseudo à la même seconde :
            // l'index unique tranche, le second recommence.
            throw new NicknameAlreadyTaken(\sprintf('« %s » est déjà dans la partie.', $nickname->value), previous: $collision);
        }

        $this->bus->dispatch(new ParticipantJoined(
            $participant->getId(),
            $event->getId(),
            $participant->getRole(),
        ));

        return new JoinResult($participant, $token, $code);
    }
}
