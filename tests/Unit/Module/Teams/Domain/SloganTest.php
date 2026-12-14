<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Teams\Domain;

use App\Module\Teams\Domain\Exception\InvalidTeam;
use App\Module\Teams\Domain\Slogan;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le slogan d'une équipe, vérifié sans base (#279).
 */
final class SloganTest extends TestCase
{
    #[TestDox('Les espaces se resserrent, et le slogan se garde tel quel')]
    public function testTheSpacesTighten(): void
    {
        self::assertSame('On gagne ensemble', Slogan::from("  On \n gagne\t ensemble  ")->value);
    }

    #[TestDox('Un slogan de 140 caractères passe, accents compris')]
    public function testOneHundredAndFortyCharactersPass(): void
    {
        self::assertSame(140, \mb_strlen(Slogan::from(\str_repeat('é', 140))->value));
    }

    #[TestDox('Un slogan vide, ou d\'espaces seulement, est refusé')]
    public function testAnEmptySloganIsRefused(): void
    {
        $this->expectException(InvalidTeam::class);
        $this->expectExceptionMessage('Écris un slogan.');

        Slogan::from(" \n ");
    }

    #[TestDox('Un slogan de plus de 140 caractères est refusé')]
    public function testATooLongSloganIsRefused(): void
    {
        $this->expectException(InvalidTeam::class);
        $this->expectExceptionMessage('Un slogan tient en 140 caractères au plus.');

        Slogan::from(\str_repeat('é', 141));
    }
}
