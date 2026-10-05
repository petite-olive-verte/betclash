<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Core\Service;

use App\Module\Core\Domain\Exception\FeedbackNotFiled;
use App\Module\Core\Domain\Feedback;
use App\Module\Core\Domain\FeedbackContext;
use App\Module\Core\Service\FileFeedback;
use App\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Le dépôt d'un retour sur GitHub (#249, ADR-050), vu du journal : ce qu'on
 * ne peut pas dire au joueur doit pouvoir s'y relire.
 */
final class FileFeedbackTest extends TestCase
{
    #[TestDox('GitHub muet jusqu\'au délai : le texte du joueur reste dans le journal, en erreur')]
    public function testASilentGitHubLeavesThePlayerTextInTheLog(): void
    {
        $logger = new RecordingLogger();
        $ticket = $this->file('Operation timed out after 4000 milliseconds with 0 bytes received', $logger);

        self::assertNull($ticket);
        self::assertCount(1, $logger->lines);
        self::assertStringStartsWith('[error]', $logger->lines[0]);
        self::assertStringContainsString('[Retour] Ma mise n\'apparaît pas', $logger->lines[0]);
        self::assertStringContainsString('Misé 10 sur Zoé.', $logger->lines[0]);
    }

    #[TestDox('La durée totale du client natif compte aussi comme un délai')]
    public function testTheNativeClientMaxDurationAlsoCountsAsATimeout(): void
    {
        self::assertNull($this->file('Max duration was reached for "https://api.github.com/repos".', new RecordingLogger()));
    }

    #[TestDox('Une connexion qui expire n\'a pas atteint GitHub : le retour n\'est pas parti')]
    public function testAConnectionThatTimesOutNeverReachedGitHub(): void
    {
        $this->expectException(FeedbackNotFiled::class);

        $this->file('Connection timed out after 4001 milliseconds', new RecordingLogger());
    }

    private function file(string $failure, RecordingLogger $logger): ?int
    {
        $github = new MockHttpClient(new MockResponse('', ['error' => $failure]), 'https://api.github.com');
        $file = new FileFeedback($github, 'jeton', 'petite-olive-verte/betclash', \sys_get_temp_dir().'/betclash-feedback-test.lock', $logger);

        return $file(Feedback::fromForm('bug', 'Ma mise n\'apparaît pas', 'Misé 10 sur Zoé.'), new FeedbackContext(
            eventName: 'Olympiade',
            joinCode: 'K7PM3X',
            eventId: '0199b2a4-0000-7000-8000-000000000001',
            phase: null,
            nickname: 'Bob',
            role: 'Joueur',
            userAgent: 'Mozilla/5.0',
            sentAt: new \DateTimeImmutable('2026-10-10 14:32:00'),
        ));
    }
}
