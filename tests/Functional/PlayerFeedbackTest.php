<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Tests\Support\GitHubStub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * « Un bug, une idée ? » (#249, artboards « Joueur · Entrée retours », « Retour,
 * saisie », « Retour, envoyé ») : le téléphone dépose un ticket dans le dépôt
 * GitHub du projet. GitHub est remplacé par `GitHubStub`.
 */
final class PlayerFeedbackTest extends WebTestCase
{
    private KernelBrowser $client;

    private string $code;

    /** Le jeton d'origine, quand un cas l'a vidé. */
    private ?string $token = null;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        GitHubStub::forget();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
    }

    #[TestDox('Envoyer dépose un ticket étiqueté dans le dépôt, et le téléphone en montre le numéro')]
    public function testSendingFilesALabelledTicketAndShowsItsNumber(): void
    {
        $this->joins('Bob');
        GitHubStub::answers(201, ['number' => 142]);

        $this->sends('bug', 'Ma mise n\'apparaît pas dans Moi', 'J\'ai misé 10 sur Zoé.');

        self::assertResponseRedirects('/e/'.$this->code.'/retour/envoye');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.feedback-sent', 'C\'est noté');
        self::assertSelectorTextContains('.feedback-sent', '#142');

        $request = GitHubStub::lastRequest();
        self::assertSame('POST', $request['method']);
        self::assertSame('https://api.github.com/repos/petite-olive-verte/betclash/issues', $request['url']);
        self::assertContains('Authorization: Bearer test-github-token', $request['headers']);
        self::assertSame('[Retour] Ma mise n\'apparaît pas dans Moi', $request['json']['title']);
        self::assertSame(['bug', 'retour joueur'], $request['json']['labels']);
        self::assertIsString($request['json']['body']);
        self::assertStringContainsString('Bob · Joueur', $request['json']['body']);
    }

    #[TestDox('GitHub qui refuse rend la feuille, le texte intact, en 503')]
    public function testARefusalFromGitHubGivesTheSheetBackWithTheText(): void
    {
        $this->joins('Bob');
        GitHubStub::answers(502, ['message' => 'Bad Gateway']);

        $this->sends('idea', 'Un mode nuit', 'Pour le mur.');

        self::assertResponseStatusCodeSame(503);
        self::assertSelectorTextContains('[role="alert"]', 'pas parti');
        self::assertInputValueSame('summary', 'Un mode nuit');
        self::assertSelectorTextSame('textarea[name="details"]', 'Pour le mur.');
        self::assertCheckboxChecked('kind', 'idea');
    }

    #[TestDox('GitHub muet jusqu\'au délai : « C\'est noté » sans numéro, pour que personne ne renvoie')]
    public function testASilentGitHubSaysNotedWithoutANumber(): void
    {
        $this->joins('Bob');
        GitHubStub::timesOut();

        $this->sends('bug', 'Ma mise', '');

        self::assertResponseRedirects('/e/'.$this->code.'/retour/envoye');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.feedback-sent', 'C\'est noté');
        self::assertSelectorNotExists('.feedback-sent__ticket');
    }

    #[TestDox('GitHub injoignable (DNS, connexion refusée) : rien n\'est parti, la feuille revient en 503')]
    public function testAnUnreachableGitHubGivesTheSheetBack(): void
    {
        $this->joins('Bob');
        GitHubStub::isUnreachable();

        $this->sends('bug', 'Ma mise', '');

        self::assertResponseStatusCodeSame(503);
        self::assertInputValueSame('summary', 'Ma mise');
    }

    #[TestDox('Un ticket créé dont la réponse ne se lit pas dit quand même « C\'est noté », sans numéro')]
    public function testACreatedTicketWithAnUnreadableAnswerStillSaysNoted(): void
    {
        $this->joins('Bob');
        GitHubStub::answersRaw(201, 'pas du JSON');

        $this->sends('bug', 'Ma mise', '');

        self::assertResponseRedirects('/e/'.$this->code.'/retour/envoye');
        $this->client->followRedirect();
        self::assertSelectorNotExists('.feedback-sent__ticket');
    }

    #[TestDox('Un envoi qui trouve la place prise ne compte pas dans les 3 du quart d\'heure')]
    public function testASendThatFindsTheLockTakenDoesNotCount(): void
    {
        $this->joins('Bob');
        $lock = \fopen(self::getContainer()->getParameter('kernel.project_dir').'/var/feedback.lock', 'c');
        self::assertNotFalse($lock);
        \flock($lock, \LOCK_EX);

        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $this->sends('bug', 'Ma mise', '');
            self::assertResponseStatusCodeSame(503);
            self::assertSelectorTextContains('[role="alert"]', 'Un autre message part');
        }

        \flock($lock, \LOCK_UN);
        \fclose($lock);
        $this->sends('bug', 'Ma mise', '');

        self::assertResponseRedirects('/e/'.$this->code.'/retour/envoye');
    }

    #[TestDox('« C\'est noté » ramène à la partie, et la feuille ouverte depuis « Moi » s\'y referme')]
    public function testTheSentPageLeadsBackToTheGameAndTheSheetClosesOnMe(): void
    {
        $this->joins('Bob');

        $this->client->request('GET', '/e/'.$this->code.'/retour');
        self::assertSelectorExists('a.feedback__close[href="/e/'.$this->code.'/me"]');

        $this->sends('bug', 'Ma mise', '');
        $this->client->followRedirect();
        self::assertSelectorExists('a.feedback-sent__back[href="/e/'.$this->code.'"]');
    }

    #[TestDox('Une phrase vide est refusée, et rien ne part')]
    public function testAnEmptySummaryIsRefused(): void
    {
        $this->joins('Bob');

        $this->sends('bug', '   ', 'Le détail seul ne suffit pas.');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', 'une phrase');
        self::assertSame(0, GitHubStub::requestCount());
    }

    #[TestDox('Au-delà de 3 envois par quart d\'heure, le téléphone attend, et GitHub ne reçoit rien de plus')]
    public function testBeyondThreeSendsAQuarterHourThePhoneWaits(): void
    {
        $this->joins('Bob');
        self::getContainer()->get('limiter.retour_joueur_global')->create('betclash')->reset();

        for ($sent = 0; $sent < 3; ++$sent) {
            $this->sends('bug', 'Retour '.$sent, '');
            self::assertResponseRedirects();
        }

        $this->sends('bug', 'Un de trop', '');

        self::assertResponseStatusCodeSame(429);
        self::assertSame(3, GitHubStub::requestCount());
    }

    #[TestDox('Sans jeton GitHub, la feuille n\'existe pas')]
    public function testWithoutATokenTheSheetDoesNotExist(): void
    {
        $this->joins('Bob');
        $this->withoutToken();

        $this->client->request('GET', '/e/'.$this->code.'/retour');

        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('« Moi » porte en pied « Un bug, une idée ? », et Paramètres sa ligne : ils mènent à la feuille et y reviennent')]
    public function testMeAndSettingsLeadToTheSheet(): void
    {
        $this->joins('Bob');

        $this->client->request('GET', '/e/'.$this->code.'/me');
        self::assertSelectorExists('a.feedback-entry[href="/e/'.$this->code.'/retour"]');

        $this->client->request('GET', '/e/'.$this->code.'/settings');
        self::assertSelectorExists('a.feedback-entry[href="/e/'.$this->code.'/retour?depuis=settings"]');

        $this->client->request('GET', '/e/'.$this->code.'/retour?depuis=settings');
        self::assertSelectorExists('a.feedback__close[href="/e/'.$this->code.'/settings"]');
    }

    #[TestDox('Sans jeton GitHub, ni « Moi » ni Paramètres ne proposent de retour')]
    public function testWithoutATokenNoEntryShows(): void
    {
        $this->joins('Bob');
        $this->withoutToken();

        $this->client->request('GET', '/e/'.$this->code.'/me');
        self::assertSelectorNotExists('.feedback-entry');

        $this->client->request('GET', '/e/'.$this->code.'/settings');
        self::assertSelectorNotExists('.feedback-entry');
    }

    #[TestDox('Un téléphone qui n\'a pas rejoint la partie est renvoyé à son entrée')]
    public function testAPhoneThatHasNotJoinedIsSentToTheEntrance(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/retour');

        self::assertResponseRedirects('/j/'.$this->code);
    }

    protected function tearDown(): void
    {
        if (null !== $this->token) {
            $_ENV['BETCLASH_FEEDBACK_GITHUB_TOKEN'] = $_SERVER['BETCLASH_FEEDBACK_GITHUB_TOKEN'] = $this->token;
        }

        parent::tearDown();
    }

    /** Le jeton se lit à chaque démarrage du noyau : le vider suffit pour les requêtes suivantes. */
    private function withoutToken(): void
    {
        $this->token = \is_string($_ENV['BETCLASH_FEEDBACK_GITHUB_TOKEN'] ?? null) ? $_ENV['BETCLASH_FEEDBACK_GITHUB_TOKEN'] : '';
        $_ENV['BETCLASH_FEEDBACK_GITHUB_TOKEN'] = $_SERVER['BETCLASH_FEEDBACK_GITHUB_TOKEN'] = '';
    }

    private function sends(string $kind, string $summary, string $details): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/retour');
        $this->client->submitForm('Envoyer', ['kind' => $kind, 'summary' => $summary, 'details' => $details]);
    }

    private function joins(string $nickname, string $avatar = 'hibou'): void
    {
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', ['nickname' => $nickname, 'avatar' => $avatar, 'role' => 'player']);
    }
}
