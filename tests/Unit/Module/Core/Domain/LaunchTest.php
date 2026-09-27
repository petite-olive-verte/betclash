<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Core\Domain;

use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Launch;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Ce que l'état de la partie interdit au desk tant qu'elle n'est pas lancée
 * (MVP-19b, #96, doc/03-flow-partie.md §1).
 *
 * Une règle, deux phrasés : à une partie `open` on dit le geste qui manque, à
 * une partie finie on dit son état — parce que « pas encore lancée » et
 * « déjà terminée » ne se corrigent pas pareil.
 */
final class LaunchTest extends TestCase
{
    #[TestDox("Une partie lancée n'oppose aucun obstacle")]
    public function testAStartedGameRaisesNoObstacle(): void
    {
        self::assertNull(Launch::obstacle(EventStatus::Running, 'de générer un tour'));
    }

    #[TestDox('Une partie ouverte renvoie le desk vers la direction, en nommant le geste')]
    public function testAnOpenGameSendsTheDeskToTheDirection(): void
    {
        self::assertSame(
            'La partie n\'est pas lancée : lance-la depuis la direction avant de générer un tour.',
            Launch::obstacle(EventStatus::Open, 'de générer un tour'),
        );
    }

    #[TestDox("Le geste appartient à l'appelant : chaque desk nomme le sien")]
    public function testEachDeskNamesItsOwnGesture(): void
    {
        self::assertSame(
            'La partie n\'est pas lancée : lance-la depuis la direction avant de poser les matchs d\'équipe.',
            Launch::obstacle(EventStatus::Open, 'de poser les matchs d\'équipe'),
        );
    }

    #[TestDox("Une partie terminée nomme son état, sans renvoyer vers un bouton qui n'existe plus")]
    public function testAFinishedGameNamesItsStatus(): void
    {
        self::assertSame(
            'Une partie terminée ne permet pas de générer un tour.',
            Launch::obstacle(EventStatus::Finished, 'de générer un tour'),
        );
    }

    #[TestDox('Les autres états se disent de la même façon')]
    public function testTheOtherStatusesSpeakTheSameWay(): void
    {
        self::assertSame(
            'Une partie en préparation ne permet pas de générer un tour.',
            Launch::obstacle(EventStatus::Draft, 'de générer un tour'),
        );
        self::assertSame(
            'Une partie archivée ne permet pas de générer un tour.',
            Launch::obstacle(EventStatus::Archived, 'de générer un tour'),
        );
    }
}
