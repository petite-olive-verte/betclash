<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Realtime;

use App\Shared\Realtime\Topic;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Les canaux Mercure du MVP : leur forme, et lesquels sont privés
 * (doc/07-temps-reel.md §2).
 */
#[CoversClass(Topic::class)]
final class TopicTest extends TestCase
{
    private Uuid $evenement;

    protected function setUp(): void
    {
        $this->evenement = Uuid::v7();
    }

    public function testChaqueCanalEstPrefixeParLEvenement(): void
    {
        $prefixe = '/event/'.$this->evenement->toRfc4122();
        $duel = Uuid::v7();

        self::assertSame($prefixe.'/lobby', Topic::lobby($this->evenement));
        self::assertSame($prefixe.'/state', Topic::state($this->evenement));
        self::assertSame($prefixe.'/ranking', Topic::ranking($this->evenement));
        self::assertSame($prefixe.'/duel/'.$duel->toRfc4122(), Topic::duel($this->evenement, $duel));
        self::assertSame($prefixe.'/market/'.$duel->toRfc4122(), Topic::market($this->evenement, $duel));
        self::assertSame($prefixe.'/participant/'.$duel->toRfc4122(), Topic::participant($this->evenement, $duel));
    }

    public function testSeulLeCanalDUnParticipantEstPrive(): void
    {
        $participant = Uuid::v7();

        self::assertTrue(Topic::isPrivate(Topic::participant($this->evenement, $participant)));
        self::assertFalse(Topic::isPrivate(Topic::lobby($this->evenement)));
        self::assertFalse(Topic::isPrivate(Topic::duel($this->evenement, $participant)));
    }

    public function testLesSelecteursPublicsCouvrentToutDuelEtToutMarche(): void
    {
        $prefixe = '/event/'.$this->evenement->toRfc4122();

        self::assertSame([
            $prefixe.'/lobby',
            $prefixe.'/state',
            $prefixe.'/ranking',
            $prefixe.'/duel/{duelId}',
            $prefixe.'/market/{marketId}',
        ], Topic::publicSelectors($this->evenement));
    }

    public function testAucunSelecteurPublicNOuvreUnCanalPrive(): void
    {
        foreach (Topic::publicSelectors($this->evenement) as $selecteur) {
            self::assertFalse(Topic::isPrivate($selecteur));
        }
    }
}
