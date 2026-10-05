<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\EventRepository;
use App\Module\Core\Security\ThemeCookie;
use App\Shared\Realtime\Topic;
use App\Tests\Support\Avatars;
use App\Tests\Support\SpyHub;
use App\Tests\Support\SteerableClock;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Clair le jour, sombre la nuit, et le joueur qui en décide autrement (#139).
 *
 * Tout se lit sur l'attribut que le serveur pose sur `<body>` : c'est lui qui
 * sert la palette, et c'est le seul endroit où le mode s'observe sans fouiller
 * dans le service qui l'a calculé.
 */
final class ThemeTest extends WebTestCase
{
    private KernelBrowser $client;

    private const string PASSWORD = 'change-moi';

    private string $code;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        SpyHub::forget();
        SteerableClock::forget();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
    }

    #[TestDox("Le jour, l'écran du joueur est clair")]
    public function testByDayThePlayerScreenIsLight(): void
    {
        $this->joins('Alice');
        $this->atTheTimeOfTheEvent('2026-10-10 14:00:00');

        $this->opens('/e/'.$this->code.'/settings');

        self::assertSame('light', $this->themeOfTheBody());
    }

    #[TestDox("La nuit, l'écran du joueur est sombre")]
    public function testByNightThePlayerScreenIsDark(): void
    {
        $this->joins('Alice');
        $this->atTheTimeOfTheEvent('2026-10-10 20:30:00');

        $this->opens('/e/'.$this->code.'/settings');

        self::assertSame('dark', $this->themeOfTheBody());
    }

    #[TestDox("Une page d'avant l'entrée suit le même défaut")]
    public function testAPageBeforeEntryFollowsTheSameDefault(): void
    {
        $this->atTheTimeOfTheEvent('2026-10-10 14:00:00');

        $this->client->request('GET', '/j/'.$this->code);

        self::assertResponseIsSuccessful();
        self::assertSame('light', $this->themeOfTheBody());
    }

    #[TestDox("L'écran porte les prochaines bascules, pour se remettre à l'heure tout seul")]
    public function testTheScreenCarriesTheNextSwitchovers(): void
    {
        $this->joins('Alice');
        $this->atTheTimeOfTheEvent('2026-10-10 14:00:00');

        $this->opens('/e/'.$this->code.'/settings');

        $switches = $this->switchesOfTheBody();

        self::assertNotSame([], $switches);
        self::assertSame('dark', $switches[0]['brings']);
        self::assertSame(
            (new \DateTimeImmutable('2026-10-10 19:00:00', new \DateTimeZone('Europe/Paris')))->getTimestamp() * 1000,
            $switches[0]['at'],
        );
    }

    #[TestDox('La page Paramètres propose les trois choix, et marque celui qui tient')]
    public function testTheMePageOffersTheThreeChoicesAndMarksTheOneThatHolds(): void
    {
        $this->joins('Alice');
        $this->atTheTimeOfTheEvent('2026-10-10 14:00:00');

        $this->opens('/e/'.$this->code.'/settings');

        self::assertSelectorTextContains('#settings-display', 'Clair');
        self::assertSelectorTextContains('#settings-display', 'Sombre');
        self::assertSelectorTextContains('#settings-display', 'Auto');
        self::assertSelectorExists('#settings-display [aria-pressed="true"]');
    }

    #[TestDox('Le joueur qui choisit sombre en plein jour obtient sombre')]
    public function testThePlayerWhoChoosesDarkInBroadDaylightGetsDark(): void
    {
        $this->joins('Alice');
        $this->atTheTimeOfTheEvent('2026-10-10 14:00:00');
        $this->opens('/e/'.$this->code.'/settings');

        $this->chooses('Sombre');

        self::assertSame('dark', $this->themeOfTheBody());
        self::assertSame([], $this->switchesOfTheBody());
    }

    #[TestDox('Son choix le suit sur les autres pages du téléphone')]
    public function testHisChoiceFollowsHimOnTheOtherPagesOfThePhone(): void
    {
        $this->joins('Alice');
        $this->atTheTimeOfTheEvent('2026-10-10 14:00:00');
        $this->opens('/e/'.$this->code.'/settings');
        $this->chooses('Sombre');

        $this->opens('/e/'.$this->code.'/rankings');

        self::assertSame('dark', $this->themeOfTheBody());
    }

    #[TestDox("Rendre la main à l'heure de la partie efface le choix")]
    public function testHandingBackToTheTimeOfTheEventErasesTheChoice(): void
    {
        $this->joins('Alice');
        $this->atTheTimeOfTheEvent('2026-10-10 14:00:00');
        $this->opens('/e/'.$this->code.'/settings');
        $this->chooses('Sombre');

        $this->chooses('Auto');

        self::assertSame('light', $this->themeOfTheBody());
        self::assertNotSame([], $this->switchesOfTheBody());
    }

    #[TestDox("Le choix part dans un cookie du serveur, et rendre la main l'efface")]
    public function testTheChoiceLeavesInAServerCookieAndHandingBackErasesIt(): void
    {
        $this->joins('Alice');
        $this->atTheTimeOfTheEvent('2026-10-10 14:00:00');
        $this->opens('/e/'.$this->code.'/settings');

        $this->client->submitForm('Sombre');

        $posed = $this->themeCookie();

        self::assertSame('dark', $posed->getValue());
        // Personne côté client n'a besoin de le lire : c'est le serveur qui
        // pose l'attribut, dès le premier octet du rendu.
        self::assertTrue($posed->isHttpOnly());
        self::assertSame(Cookie::SAMESITE_LAX, $posed->getSameSite());
        // Toutes les pages du téléphone, et non la seule page Paramètres.
        self::assertSame('/', $posed->getPath());
        // Le joueur le retrouve le lendemain.
        self::assertGreaterThan(
            (new \DateTimeImmutable('+1 day'))->getTimestamp(),
            $posed->getExpiresTime(),
        );

        $this->client->followRedirect();
        $this->client->submitForm('Auto');

        $cleared = $this->themeCookie();

        // Une date déjà passée : c'est ainsi qu'un cookie se retire.
        self::assertSame('', $cleared->getValue());
        self::assertLessThan((new \DateTimeImmutable())->getTimestamp(), $cleared->getExpiresTime());
    }

    #[TestDox('Le desk suit le choix fait sur la page Paramètres, sans réglage à lui')]
    public function testTheDeskFollowsTheChoiceMadeOnTheMePage(): void
    {
        $this->joins('Alice');
        $this->atTheTimeOfTheEvent('2026-10-10 20:30:00');
        $this->opens('/e/'.$this->code.'/settings');

        $this->chooses('Clair');

        $this->takesTheDesk();
        $this->opens('/e/'.$this->code.'/desk/screen');

        // Celui qui tient le desk est un joueur : il n'a qu'un réglage à tenir.
        self::assertSame('light', $this->themeOfTheBody());
    }

    #[TestDox("Le cookie du téléphone qui tient le desk n'atteint jamais le mur")]
    public function testTheCookieOfThePhoneHoldingTheDeskNeverReachesTheWall(): void
    {
        $this->joins('Alice');
        $this->atTheTimeOfTheEvent('2026-10-10 20:30:00');

        // Le greffier règle **son** téléphone en clair, depuis ses paramètres.
        $this->opens('/e/'.$this->code.'/settings');
        $this->chooses('Clair');

        // Puis il pose une vue au mur : c'est **sa** requête, avec son cookie,
        // qui fait republier le fragment que le vidéoprojecteur remplace.
        $this->takesTheDesk();
        $this->opens('/e/'.$this->code.'/desk/screen');
        $this->client->submitForm('La grille du tour');
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        // Sa page, à lui, reste claire.
        self::assertSame('light', $this->themeOfTheBody());

        $published = SpyHub::on(Topic::state($this->event()->getId()));

        self::assertNotSame([], $published);

        // Le fragment poussé à la salle, lui, porte l'heure de la partie : un
        // greffier en mode clair ne bascule pas le mur en saisissant une manche.
        self::assertStringContainsString(
            'data-theme-mode-value="dark"',
            \end($published)->getData(),
        );
    }

    #[TestDox('Un réglage sans jeton est refusé')]
    public function testASettingWithoutATokenIsRejected(): void
    {
        $this->joins('Alice');
        $this->opens('/e/'.$this->code.'/settings');

        $this->client->request('POST', '/e/'.$this->code.'/settings/theme', ['theme' => 'dark']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#settings-display', 'Le formulaire a expiré');
    }

    #[TestDox("Le mur suit l'heure de la partie, et ne lit aucun cookie")]
    public function testTheWallFollowsTheTimeOfTheEventAndReadsNoCookie(): void
    {
        $this->joins('Alice');
        $this->atTheTimeOfTheEvent('2026-10-10 20:30:00');
        $this->opens('/e/'.$this->code.'/settings');
        $this->chooses('Clair');

        // Le même navigateur, le même cookie : le mur n'en veut pas.
        $this->opens($this->wall());

        self::assertSame('dark', $this->themeOfTheBody());
    }

    #[TestDox('Le commissaire force le mur, et le forçage passe avant l\'heure')]
    public function testTheCommissionerForcesTheWallAndTheForcingComesBeforeTheHour(): void
    {
        $this->joins('Alice');
        $this->atTheTimeOfTheEvent('2026-10-10 14:00:00');

        $this->forces('Sombre');

        $this->opens($this->wall());

        self::assertSame('dark', $this->themeOfTheBody());
        self::assertSame([], $this->switchesOfTheBody());
    }

    #[TestDox("Rendre le mur à l'heure de la partie défait le forçage")]
    public function testHandingTheWallBackToTheTimeOfTheEventUndoesTheForcing(): void
    {
        $this->joins('Alice');
        $this->atTheTimeOfTheEvent('2026-10-10 14:00:00');
        $this->forces('Sombre');

        $this->forces("L'heure de la partie");

        $this->opens($this->wall());

        self::assertSame('light', $this->themeOfTheBody());
    }

    #[TestDox('Le desk remontre le mode qu\'il a posé sur le mur')]
    public function testTheDeskShowsAgainTheModeItPutOnTheWall(): void
    {
        $this->joins('Alice');
        $this->atTheTimeOfTheEvent('2026-10-10 20:30:00');

        $this->forces('Clair');

        $this->client->request('GET', '/e/'.$this->code.'/desk/screen');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#screen-theme [aria-pressed="true"]');
        self::assertSelectorTextContains('#screen-theme .screen-mode--current', 'Clair');

        // Et le mur le porte, alors que l'heure dit sombre.
        $this->opens($this->wall());

        self::assertSame('light', $this->themeOfTheBody());
    }

    #[TestDox('Un mode qui n\'existe pas est refusé, jamais traduit en silence')]
    public function testAModeThatDoesNotExistIsRefusedNeverSilentlyTranslated(): void
    {
        $this->joins('Alice');
        $this->opens('/e/'.$this->code.'/settings');

        $token = $this->client->getCrawler()->filter('#settings-display input[name="_csrf_token"]')->attr('value') ?? '';

        $this->client->request('POST', '/e/'.$this->code.'/settings/theme', [
            '_csrf_token' => $token,
            'theme' => 'sepia',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#settings-display', 'Ce mode d\'affichage n\'existe pas');
    }

    #[TestDox('Le desk refuse aussi un mode qui n\'existe pas, et garde le mur en place')]
    public function testTheDeskAlsoRefusesAModeThatDoesNotExistAndKeepsTheWallInPlace(): void
    {
        $this->joins('Alice');
        $this->atTheTimeOfTheEvent('2026-10-10 14:00:00');
        $this->forces('Sombre');

        $this->client->request('POST', '/e/'.$this->code.'/desk/screen/theme', [
            '_csrf_token' => $this->deskToken(),
            'theme' => 'sepia',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.field__error', 'Ce mode n\'existe pas');

        // Et le forçage d'avant tient : un refus ne défait rien.
        $this->opens($this->wall());

        self::assertSame('dark', $this->themeOfTheBody());
    }

    #[TestDox('Le mur déjà projeté reçoit de quoi reposer son mode')]
    public function testTheWallAlreadyProjectedReceivesWhatItNeedsToResetItsMode(): void
    {
        $this->joins('Alice');
        $this->atTheTimeOfTheEvent('2026-10-10 14:00:00');

        $this->forces('Sombre');

        $published = SpyHub::on(Topic::state($this->event()->getId()));

        self::assertNotSame([], $published);

        $stream = \end($published)->getData();

        self::assertStringContainsString('master-view', $stream);
        self::assertStringContainsString('data-theme-mode-value="dark"', $stream);
    }

    /** Le cookie de préférence que la réponse vient de poser. */
    private function themeCookie(): Cookie
    {
        foreach ($this->client->getResponse()->headers->getCookies() as $cookie) {
            if (ThemeCookie::NAME === $cookie->getName()) {
                return $cookie;
            }
        }

        self::fail('La réponse ne pose aucun cookie « '.ThemeCookie::NAME.' ».');
    }

    private function deskToken(): string
    {
        $this->client->request('GET', '/e/'.$this->code.'/desk/screen');

        self::assertResponseIsSuccessful();

        return $this->client->getCrawler()->filter('#screen-theme input[name="_csrf_token"]')->attr('value') ?? '';
    }

    private function event(): Event
    {
        $event = self::getContainer()->get(EventRepository::class)->findOneByJoinCode(JoinCode::fromString($this->code));

        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function wall(): string
    {
        return '/e/'.$this->code.'/master?t=jeton-de-l-ecran-maitre';
    }

    private function forces(string $label): void
    {
        $this->takesTheDesk();

        $this->client->request('GET', '/e/'.$this->code.'/desk/screen');
        self::assertResponseIsSuccessful();

        $this->client->submitForm($label);
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
    }

    private function takesTheDesk(): void
    {
        $this->client->request('GET', '/e/'.$this->code.'/staff');
        $this->client->submitForm('Entrer comme commissaire', ['password' => self::PASSWORD]);
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
    }

    private function chooses(string $label): void
    {
        $this->client->submitForm($label);
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
    }

    private function atTheTimeOfTheEvent(string $instant): void
    {
        SteerableClock::at($instant);
    }

    private function themeOfTheBody(): string
    {
        return $this->client->getCrawler()->filter('body')->attr('data-theme') ?? '';
    }

    /**
     * @return list<array{at: int, brings: string}>
     */
    private function switchesOfTheBody(): array
    {
        $raw = $this->client->getCrawler()->filter('body')->attr('data-theme-switches-value') ?? '[]';
        $switches = \json_decode($raw, true);

        self::assertIsArray($switches);

        return \array_map(
            static function (mixed $switch): array {
                self::assertIsArray($switch);
                self::assertArrayHasKey('at', $switch);
                self::assertArrayHasKey('brings', $switch);
                self::assertIsInt($switch['at']);
                self::assertIsString($switch['brings']);

                return ['at' => $switch['at'], 'brings' => $switch['brings']];
            },
            \array_values($switches),
        );
    }

    private function opens(string $url): void
    {
        $this->client->request('GET', $url);

        self::assertResponseIsSuccessful();
    }

    private function joins(string $nickname, string $role = 'player'): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => Avatars::next(),
            'role' => $role,
        ]);
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();
    }
}
