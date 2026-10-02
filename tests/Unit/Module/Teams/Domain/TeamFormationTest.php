<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Teams\Domain;

use App\Module\Teams\Domain\TeamFormation;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Combien d'équipes une taille choisie donne, pour l'effectif du moment (#137).
 *
 * L'organisateur règle la **taille** d'une équipe ; le nombre d'équipes s'en
 * déduit. Deux règles se croisent : la taille dit combien de joueurs chacune
 * vise, et le minimum de deux joueurs par équipe plafonne leur nombre. Sous
 * quatre joueurs, la phase du dimanche ne se joue pas du tout.
 *
 * Aucune base : deux nombres entrent, un nombre sort.
 */
final class TeamFormationTest extends TestCase
{
    #[TestDox('La taille choisie donne le nombre d\'équipes, et le reste fait une équipe plus petite')]
    public function testTheChosenSizeGivesTheNumberOfTeams(): void
    {
        // La table de l'issue #137, à quatre joueurs par équipe.
        self::assertSame(6, TeamFormation::teamsFor(24, 4));
        self::assertSame(6, TeamFormation::teamsFor(23, 4));
        self::assertSame(6, TeamFormation::teamsFor(22, 4));
        self::assertSame(6, TeamFormation::teamsFor(21, 4));
    }

    #[TestDox('Le minimum de deux joueurs par équipe plafonne leur nombre')]
    public function testTheMinimumOfTwoPlayersPerTeamCapsTheirNumber(): void
    {
        // Cinq joueurs en équipes de deux donneraient trois équipes, dont une
        // à un seul joueur. Il n'en reste que deux : trois joueurs et deux.
        self::assertSame(2, TeamFormation::teamsFor(5, 2));
        self::assertSame(2, TeamFormation::mostTeams(5));
    }

    #[TestDox('Une taille plus grande que l\'effectif laisse deux équipes, jamais une seule')]
    public function testASizeLargerThanTheRosterStillLeavesTwoTeams(): void
    {
        // Une équipe unique n'affronte personne : le round robin du dimanche
        // n'aurait aucun match à poser.
        self::assertSame(2, TeamFormation::teamsFor(6, 12));
    }

    #[TestDox('Sous quatre joueurs, aucune équipe ne se forme')]
    public function testBelowFourPlayersNoTeamIsFormed(): void
    {
        self::assertSame(0, TeamFormation::teamsFor(3, 2));
        self::assertSame(0, TeamFormation::mostTeams(3));
        self::assertSame(0, TeamFormation::largestSize(3));
        self::assertSame(0, TeamFormation::teamsFor(0, 4));
    }

    #[TestDox('À quatre joueurs, le dimanche se joue : deux équipes de deux, quelle que soit la taille demandée')]
    public function testWithFourPlayersSundayIsPlayedAsTwoTeamsOfTwo(): void
    {
        self::assertSame(2, TeamFormation::teamsFor(4, 2));
        self::assertSame(2, TeamFormation::teamsFor(4, 4));
        self::assertSame(2, TeamFormation::mostTeams(4));
        self::assertSame(2, TeamFormation::largestSize(4));
        self::assertSame([2], TeamFormation::sizeChoices(4));
    }

    #[TestDox('La plus grande taille proposable laisse deux équipes')]
    public function testTheLargestOfferedSizeLeavesTwoTeams(): void
    {
        self::assertSame(12, TeamFormation::largestSize(24));
        self::assertSame(2, TeamFormation::teamsFor(24, 12));

        // Sept joueurs : des équipes de quatre en laissent deux, l'une de
        // quatre et l'autre de trois. Le plafond n'est pas la moitié tronquée.
        self::assertSame(4, TeamFormation::largestSize(7));
        self::assertSame(2, TeamFormation::teamsFor(7, 4));
        self::assertSame(3, TeamFormation::largestSize(5));
    }

    #[TestDox('Une taille que la salle ne porte pas est ramenée à la plus grande qui tienne')]
    public function testASizeTheRoomCannotHoldIsBroughtBackToTheLargestThatFits(): void
    {
        // Le fichier propose des équipes de quatre ; à cinq joueurs, la plus
        // grande taille qui laisse deux équipes est trois. C'est elle que le
        // desk montre, plutôt qu'un réglage que la salle ne porte pas.
        self::assertSame(3, TeamFormation::clampSize(5, 4));
        self::assertSame(4, TeamFormation::clampSize(24, 4));
        self::assertSame(2, TeamFormation::clampSize(24, 1));

        // Sous le seuil, la taille ne veut plus rien dire : la section ne
        // propose aucune case, et c'est le minimum qui sort.
        self::assertSame(2, TeamFormation::clampSize(3, 4));
    }

    #[TestDox('Les tailles proposées vont du minimum à la plus grande qui tienne')]
    public function testTheOfferedSizesRunFromTheMinimumToTheLargestThatFits(): void
    {
        self::assertSame([2, 3, 4], TeamFormation::sizeChoices(7));

        // Jamais vide, même sous le seuil : l'écran n'y montre alors aucun
        // sélecteur.
        self::assertSame([2], TeamFormation::sizeChoices(3));
    }

    #[TestDox('Une taille sous le minimum de deux est ramenée à deux')]
    public function testASizeBelowTheMinimumOfTwoIsRaisedToTwo(): void
    {
        // Personne ne joue le dimanche tout seul : une équipe de un n'existe
        // pas, et la valeur qui la demanderait vaut celle qui l'approche.
        self::assertSame(TeamFormation::teamsFor(24, 2), TeamFormation::teamsFor(24, 1));
        self::assertSame(12, TeamFormation::teamsFor(24, 2));
    }
}
