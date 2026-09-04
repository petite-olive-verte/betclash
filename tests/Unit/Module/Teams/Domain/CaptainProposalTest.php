<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Teams\Domain;

use App\Module\Teams\Domain\CaptainProposal;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Les capitaines proposés au commissaire, calculés sans base (MVP-20).
 *
 * La règle tient en une phrase : **le classement donne l'ordre, le roster
 * donne la population**. Le classement individuel est trié, mais il retient
 * les forfaits et ignore les spectateurs ; c'est donc lui qu'on parcourt, et
 * la liste des joueurs composables qui décide de qui a le droit d'y être.
 *
 * Une proposition, jamais une décision : le commissaire écrase chaque case
 * avant de valider. C'est pourquoi un trou est une réponse acceptable — mieux
 * vaut une case vide qu'un capitaine inventé.
 */
final class CaptainProposalTest extends TestCase
{
    #[TestDox('Les N premiers du classement mènent les N équipes')]
    public function testTheTopRankedLeadTheTeams(): void
    {
        $proposal = CaptainProposal::of(['alice', 'bob', 'chloe', 'david'], ['alice', 'bob', 'chloe', 'david'], 4);

        self::assertSame(['alice', 'bob', 'chloe', 'david'], $proposal);
    }

    #[TestDox('Un classé qui ne peut pas mener est sauté, et le suivant remonte capitaine')]
    public function testARankedPlayerWhoCannotLeadIsSkippedAndTheNextMovesUp(): void
    {
        // Bob est deuxième au classement mais forfait : il y garde ses points
        // et son historique, sans pouvoir mener quoi que ce soit le dimanche.
        $proposal = CaptainProposal::of(
            ['alice', 'bob', 'chloe', 'david', 'eva'],
            ['alice', 'chloe', 'david', 'eva'],
            4,
        );

        self::assertSame(['alice', 'chloe', 'david', 'eva'], $proposal);
    }

    #[TestDox('Un classement trop court laisse des cases vides, sans repêcher un non-classé')]
    public function testAShortRankingLeavesEmptySlotsWithoutFishingForAnUnrankedPlayer(): void
    {
        // Eva est composable mais n'a réglé aucun duel : elle n'est pas au
        // classement, et le ticket pré-remplit « depuis le classement ».
        $proposal = CaptainProposal::of(['alice', 'bob'], ['alice', 'bob', 'eva'], 4);

        self::assertSame(['alice', 'bob', null, null], $proposal);
    }

    #[TestDox('Il y a toujours autant de cases que d\'équipes à mener')]
    public function testThereAreAlwaysAsManySlotsAsTeamsToLead(): void
    {
        // L'écran pose une case par équipe : une liste courte l'obligerait à
        // deviner laquelle manque.
        self::assertCount(4, CaptainProposal::of(['alice'], ['alice'], 4));
        self::assertCount(3, CaptainProposal::of(['alice', 'bob', 'chloe', 'david'], ['alice', 'bob', 'chloe', 'david'], 3));
    }

    #[TestDox('Un classement vide ne propose personne')]
    public function testAnEmptyRankingProposesNobody(): void
    {
        self::assertSame([null, null, null, null], CaptainProposal::of([], ['alice', 'bob'], 4));
    }

    #[TestDox('Personne d\'éligible ne propose personne, même avec un classement fourni')]
    public function testNobodyEligibleProposesNobody(): void
    {
        self::assertSame([null, null, null, null], CaptainProposal::of(['alice', 'bob'], [], 4));
    }
}
