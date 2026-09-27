<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Betting\Domain;

use App\Module\Betting\Domain\CampCommitment;
use App\Module\Betting\Domain\Exception\InvalidBet;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le camp qu'un parieur tient sur un marché (doc/06-paris-et-cotes.md §5,
 * MVP-10b).
 *
 * La règle tient ici, sans base : on parie sur quelqu'un, on ne parie pas sur
 * les deux. Elle s'énonce « aucun **autre** camp tenu », et c'est cette
 * formulation — plutôt que « un seul camp » — qui répond juste dans les trois
 * situations, y compris celle, héritée, d'un parieur déjà présent des deux
 * côtés.
 */
final class CampCommitmentTest extends TestCase
{
    #[TestDox('Sans mise posée, tous les camps sont ouverts')]
    public function testWithoutABetEveryCampIsOpen(): void
    {
        $commitment = CampCommitment::fromCamps([]);

        self::assertTrue($commitment->isEmpty());
        self::assertTrue($commitment->allows('alice'));
        self::assertTrue($commitment->allows('bob'));
        self::assertNull($commitment->soleCamp());
        self::assertSame([], $commitment->labels());
        self::assertSame(0, $commitment->betCount());
    }

    #[TestDox("Le camp tenu reste ouvert, l'autre se ferme")]
    public function testTheBackedCampStaysOpenAndTheOtherCloses(): void
    {
        $commitment = CampCommitment::fromCamps(['alice' => ['label' => 'Alice', 'bets' => 1]]);

        self::assertFalse($commitment->isEmpty());
        self::assertTrue($commitment->allows('alice'));
        self::assertFalse($commitment->allows('bob'));
        self::assertSame('alice', $commitment->soleCamp());
        self::assertSame(['Alice'], $commitment->labels());
        self::assertSame(1, $commitment->betCount());
        self::assertSame('Tu as déjà misé sur Alice. Retire ta mise pour changer de camp.', $commitment->advice());
    }

    #[TestDox('Renforcer son camp ne change pas le camp tenu')]
    public function testReinforcingOnesCampDoesNotChangeTheBackedCamp(): void
    {
        // Trois mises sur Alice : c'est toujours un seul camp, et le nombre de
        // mises sert à accorder le refus (« retire tes mises »).
        $commitment = CampCommitment::fromCamps(['alice' => ['label' => 'Alice', 'bets' => 3]]);

        self::assertSame('alice', $commitment->soleCamp());
        self::assertSame(3, $commitment->betCount());
        self::assertSame('Tu as déjà misé sur Alice. Retire tes mises pour changer de camp.', $commitment->advice());
        self::assertTrue($commitment->allows('alice'));
        self::assertFalse($commitment->allows('bob'));
    }

    #[TestDox('Deux camps tenus ferment tout, et seul un retrait rouvre')]
    public function testTwoBackedCampsCloseEverything(): void
    {
        // Un état que la garde ne produit plus, mais que des mises antérieures
        // peuvent porter : chaque camp en est un « autre » pour l'autre, donc
        // plus rien ne se pose. Le retrait est la seule sortie, et elle ramène
        // vers la règle.
        $commitment = CampCommitment::fromCamps([
            'alice' => ['label' => 'Alice', 'bets' => 1],
            'bob' => ['label' => 'Bob', 'bets' => 2],
        ]);

        self::assertFalse($commitment->allows('alice'));
        self::assertFalse($commitment->allows('bob'));
        self::assertFalse($commitment->allows('chloe'));
        self::assertNull($commitment->soleCamp());
        self::assertSame(['Alice', 'Bob'], $commitment->labels());
        self::assertSame(3, $commitment->betCount());
        self::assertSame('Tu as déjà misé sur Alice et Bob. Retire tes mises pour changer de camp.', $commitment->advice());
    }

    #[TestDox('Un camp tenu porte au moins une mise')]
    public function testABackedCampCarriesAtLeastOneBet(): void
    {
        $this->expectException(InvalidBet::class);

        CampCommitment::fromCamps(['alice' => ['label' => 'Alice', 'bets' => 0]]);
    }
}
