<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Core\Domain;

use App\Module\Core\Domain\Feedback;
use App\Module\Core\Domain\FeedbackContext;
use App\Module\Core\Domain\FeedbackIssue;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le ticket qu'un retour de joueur dépose sur GitHub (#249) : un titre qu'on
 * reconnaît, des labels que le serveur seul choisit, et un texte de joueur qui
 * ne peut rien déclencher.
 */
final class FeedbackIssueTest extends TestCase
{
    #[TestDox('Un bug devient un ticket « [Retour] » étiqueté bug et retour joueur')]
    public function testABugBecomesARetourTicketLabelledBug(): void
    {
        $issue = FeedbackIssue::compose(Feedback::fromForm('bug', 'Ma mise n\'apparaît pas dans Moi', ''), $this->context());

        self::assertSame('[Retour] Ma mise n\'apparaît pas dans Moi', $issue->title);
        self::assertSame(['bug', 'retour joueur'], $issue->labels);
    }

    #[TestDox('Une idée est étiquetée enhancement')]
    public function testAnIdeaIsLabelledEnhancement(): void
    {
        $issue = FeedbackIssue::compose(Feedback::fromForm('idea', 'Un mode nuit pour le mur', ''), $this->context());

        self::assertSame(['enhancement', 'retour joueur'], $issue->labels);
    }

    #[TestDox('Le texte du joueur part dans un bloc de code dont aucune suite d\'accents graves ne sort')]
    public function testThePlayerTextSitsInACodeBlockItCannotEscape(): void
    {
        $details = "J'ai misé 10 sur @zoe, voir #12\n\n````\n<!-- caché -->\nfin";

        $issue = FeedbackIssue::compose(Feedback::fromForm('bug', 'Ma mise', $details), $this->context());

        self::assertStringContainsString("`````text\nMa mise\n\n".$details."\n`````", $issue->body);
    }

    #[TestDox('Le titre tient en 120 caractères, sur une seule ligne')]
    public function testTheTitleFitsOnOneLineOf120Characters(): void
    {
        $summary = "La cote\naffichée ".\str_repeat('change sans arrêt ', 10);

        $issue = FeedbackIssue::compose(Feedback::fromForm('bug', $summary, ''), $this->context());

        self::assertSame(120, \mb_strlen($issue->title));
        self::assertStringStartsWith('[Retour] La cote affichée change', $issue->title);
        self::assertStringEndsWith('…', $issue->title);
    }

    #[TestDox('Le ticket porte la partie, sa phase, le joueur, son téléphone et l\'heure, sans rien rendre de ce qu\'ils contiennent')]
    public function testTheTicketCarriesTheContextInsideACodeBlock(): void
    {
        $issue = FeedbackIssue::compose(Feedback::fromForm('bug', 'Ma mise', ''), $this->context());

        self::assertStringContainsString(<<<'TEXT'
            ```text
            Partie     Olympiade de Camille · K7PM3X · 0199b2a4-0000-7000-8000-000000000001
            Phase      Duels du samedi
            Joueur     Bob · Joueur
            Téléphone  Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)
            Envoyé     10/10/2026 14:32 (Europe/Paris)
            ```
            TEXT, $issue->body);
    }

    #[TestDox('Le pied du ticket dit comment le confier à Sandcastle sans lui donner le texte du joueur')]
    public function testTheFooterSaysHowToHandItToSandcastle(): void
    {
        $issue = FeedbackIssue::compose(Feedback::fromForm('idea', 'Un mode nuit', ''), $this->context());

        self::assertStringContainsString('ouvre une issue neuve, réécrite', $issue->body);
    }

    private function context(): FeedbackContext
    {
        return new FeedbackContext(
            eventName: 'Olympiade de Camille',
            joinCode: 'K7PM3X',
            eventId: '0199b2a4-0000-7000-8000-000000000001',
            phase: 'Duels du samedi',
            nickname: 'Bob',
            role: 'Joueur',
            userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)',
            sentAt: new \DateTimeImmutable('2026-10-10 14:32:00', new \DateTimeZone('Europe/Paris')),
        );
    }
}
