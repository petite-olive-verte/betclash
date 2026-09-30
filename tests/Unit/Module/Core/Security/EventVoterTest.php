<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Core\Security;

use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Entity\Event;
use App\Module\Core\Security\EventVoter;
use App\Module\Core\Security\ParticipantIdentity;
use App\Tests\Support\UsesTheEditionRules;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Uid\Uuid;

/**
 * Les droits se jugent toujours par évènement : une session d'une autre partie
 * ne vaut rien ici, et seul le téléphone du desk est staff
 * (doc/04-flow-utilisateurs.md §2).
 */
final class EventVoterTest extends TestCase
{
    use UsesTheEditionRules;

    #[TestDox('Un participant de la partie est participant mais pas staff')]
    public function testAGameParticipantIsParticipantButNotStaff(): void
    {
        $event = self::event();
        $token = self::token(self::identity($event, staff: false));

        self::assertSame(VoterInterface::ACCESS_GRANTED, (new EventVoter())->vote($token, $event, [EventVoter::PARTICIPANT]));
        self::assertSame(VoterInterface::ACCESS_DENIED, (new EventVoter())->vote($token, $event, [EventVoter::STAFF]));
    }

    #[TestDox('Une session promue tient le desk')]
    public function testAPromotedSessionHoldsTheDesk(): void
    {
        $event = self::event();
        $token = self::token(self::identity($event, staff: true));

        self::assertSame(VoterInterface::ACCESS_GRANTED, (new EventVoter())->vote($token, $event, [EventVoter::STAFF]));
    }

    #[TestDox("Une session d'une autre partie n'a aucun droit")]
    public function testASessionFromAnotherGameHasNoRight(): void
    {
        $token = self::token(self::identity(self::event(), staff: true));

        self::assertSame(VoterInterface::ACCESS_DENIED, (new EventVoter())->vote($token, self::event(), [EventVoter::PARTICIPANT]));
        self::assertSame(VoterInterface::ACCESS_DENIED, (new EventVoter())->vote($token, self::event(), [EventVoter::STAFF]));
    }

    #[TestDox("Sans identité de participant, on n'entre pas")]
    public function testWithoutAParticipantIdentityThereIsNoEntry(): void
    {
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            (new EventVoter())->vote(new NullToken(), self::event(), [EventVoter::PARTICIPANT]),
        );
    }

    #[TestDox('Le voter ne se prononce pas sur un autre sujet')]
    public function testTheVoterAbstainsOnAnotherSubject(): void
    {
        $event = self::event();

        self::assertSame(
            VoterInterface::ACCESS_ABSTAIN,
            (new EventVoter())->vote(self::token(self::identity($event, staff: true)), 'olympiade', [EventVoter::PARTICIPANT]),
        );
    }

    private static function event(): Event
    {
        return new Event(
            "Olympiade de l'adresse",
            'Édition 2',
            'olympiade-'.\bin2hex(\random_bytes(4)),
            'Europe/Paris',
            new \DateTimeImmutable('2026-10-10 10:00:00'),
            null,
            JoinCode::random(),
            self::theEditionRules(),
        );
    }

    private static function identity(Event $event, bool $staff): ParticipantIdentity
    {
        return new ParticipantIdentity(Uuid::v7(), $event->getId(), 'Bob', 'renard', $staff);
    }

    private static function token(ParticipantIdentity $identity): TokenInterface
    {
        return new PostAuthenticationToken($identity, 'main', $identity->getRoles());
    }
}
