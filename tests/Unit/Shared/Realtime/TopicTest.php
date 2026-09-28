<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Realtime;

use App\Shared\Realtime\Topic;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Les canaux Mercure du MVP : leur forme, et lesquels sont privés
 * (doc/07-temps-reel.md §2).
 */
#[CoversClass(Topic::class)]
final class TopicTest extends TestCase
{
    private Uuid $event;

    protected function setUp(): void
    {
        $this->event = Uuid::v7();
    }

    #[TestDox("Chaque canal est préfixé par l'évènement")]
    public function testEveryChannelIsPrefixedByTheEvent(): void
    {
        $prefix = '/event/'.$this->event->toRfc4122();
        $duel = Uuid::v7();

        self::assertSame($prefix.'/lobby', Topic::lobby($this->event));
        self::assertSame($prefix.'/state', Topic::state($this->event));
        self::assertSame($prefix.'/ranking', Topic::ranking($this->event));
        self::assertSame($prefix.'/duel/'.$duel->toRfc4122(), Topic::duel($this->event, $duel));
        self::assertSame($prefix.'/market/'.$duel->toRfc4122(), Topic::market($this->event, $duel));
        self::assertSame($prefix.'/participant/'.$duel->toRfc4122(), Topic::participant($this->event, $duel));
    }

    #[TestDox("Le canal d'un participant est privé, celui de la santé aussi")]
    public function testAParticipantsChannelIsPrivateAndSoIsTheHealthOne(): void
    {
        $participant = Uuid::v7();

        self::assertTrue(Topic::isPrivate(Topic::participant($this->event, $participant)));
        // Hors évènement, donc privé : aucun jeton d'abonnement ne le nomme,
        // et le battement de `/health` n'atteint aucun écran (MVP-28, #29).
        self::assertTrue(Topic::isPrivate(Topic::health()));
        self::assertFalse(Topic::isPrivate(Topic::lobby($this->event)));
        self::assertFalse(Topic::isPrivate(Topic::duel($this->event, $participant)));
    }

    #[TestDox('Les sélecteurs publics couvrent tout duel et tout marché')]
    public function testPublicSelectorsCoverEveryDuelAndEveryMarket(): void
    {
        $prefix = '/event/'.$this->event->toRfc4122();

        self::assertSame([
            $prefix.'/lobby',
            $prefix.'/state',
            $prefix.'/ranking',
            $prefix.'/duel/{duelId}',
            $prefix.'/market/{marketId}',
        ], Topic::publicSelectors($this->event));
    }

    #[TestDox("Aucun sélecteur public n'ouvre un canal privé")]
    public function testNoPublicSelectorOpensAPrivateChannel(): void
    {
        foreach (Topic::publicSelectors($this->event) as $selector) {
            self::assertFalse(Topic::isPrivate($selector));
        }
    }
}
