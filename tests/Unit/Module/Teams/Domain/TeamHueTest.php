<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Teams\Domain;

use App\Module\Teams\Domain\TeamHue;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

final class TeamHueTest extends TestCase
{
    #[TestDox('Les quatre premiers rangs prennent chacun leur couleur, la cinquième équipe reprend la première')]
    public function testTheFirstFourRanksTakeTheirOwnHueAndTheFifthLoopsBack(): void
    {
        self::assertSame([1, 2, 3, 4, 1, 2], \array_map(TeamHue::of(...), [1, 2, 3, 4, 5, 6]));
    }
}
