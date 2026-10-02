<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Core\Entity\Participant;
use App\Tests\Support\SpyHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * Les paramètres du téléphone (#188, artboard « Joueur · Paramètres ») : le
 * profil, « réduire les animations », et quitter la partie. Le thème a ses
 * propres cas, dans `ThemeTest`.
 */
final class PlayerSettingsTest extends WebTestCase
{
    private KernelBrowser $client;

    private string $code;

    /** @var array<string, array<Cookie>> */
    private array $phones = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        SpyHub::forget();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->code = self::getContainer()->get(OlympiadeFixtures::class)->load()->getJoinCode()->value;

        self::getContainer()->get('limiter.rejoindre_ip')->create('127.0.0.1')->reset();
    }

    #[TestDox('« Moi » mène aux paramètres, qui disent le profil')]
    public function testMeLeadsToTheSettings(): void
    {
        $this->joins('Alice');

        $this->client->request('GET', '/e/'.$this->code.'/me');
        $this->client->clickLink('');

        self::assertSelectorTextContains('h1', 'Paramètres');
        self::assertSelectorTextContains('.settings__name', 'Alice');
        self::assertSelectorTextContains('.settings__hint', 'Joueur');
    }

    #[TestDox('Le joueur change de pseudo et d\'avatar, et la partie le voit')]
    public function testThePlayerChangesNicknameAndAvatar(): void
    {
        $this->joins('Alice');

        $this->opensTheSettings('Alice');
        $this->client->submitForm('Enregistrer', ['nickname' => 'Alicia', 'avatar' => 'hibou']);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.settings__name', 'Alicia');
        self::assertSame('hibou', $this->participant('Alicia')->getAvatar());

        $this->client->request('GET', '/e/'.$this->code);
        self::assertSelectorTextContains('.identity__nickname', 'Alicia');
    }

    #[TestDox('Un pseudo déjà pris est refusé, et le formulaire reste ouvert')]
    public function testATakenNicknameIsRefused(): void
    {
        $this->joins('Alice');
        $this->joins('Bob', 'crabe');

        $this->opensTheSettings('Bob');
        $this->client->submitForm('Enregistrer', ['nickname' => 'alice', 'avatar' => 'crabe']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#settings-profile .slip__error', 'est déjà dans la partie');
        self::assertSelectorExists('details.settings__edit[open]');
        self::assertSame('Bob', $this->participant('Bob')->getNickname());
    }

    #[TestDox('L\'avatar d\'un autre est grisé, et le prendre est refusé')]
    public function testAnotherPlayersAvatarIsGreyedOutAndRefused(): void
    {
        $this->joins('Alice');
        $this->joins('Bob', 'crabe');

        $this->opensTheSettings('Bob');
        $crawler = $this->client->getCrawler();

        self::assertNotNull($crawler->filter('#avatar-renard')->attr('disabled'));
        self::assertNull($crawler->filter('#avatar-crabe')->attr('disabled'));

        // Le bouton grisé n'arrête qu'un navigateur : le serveur refuse aussi.
        $values = $crawler->selectButton('Enregistrer')->form()->getPhpValues();
        $this->client->request('POST', '/e/'.$this->code.'/settings/profile', ['avatar' => 'renard'] + $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#settings-profile .slip__error', 'Cet avatar est déjà pris');
        self::assertSame('crabe', $this->participant('Bob')->getAvatar());
    }

    #[TestDox('Un pseudo vide est refusé')]
    public function testAnEmptyNicknameIsRefused(): void
    {
        $this->joins('Alice');

        $this->opensTheSettings('Alice');
        $this->client->submitForm('Enregistrer', ['nickname' => '   ', 'avatar' => 'renard']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#settings-profile .slip__error');
    }

    #[TestDox("Garder son propre pseudo n'est pas le prendre à quelqu'un")]
    public function testKeepingOnesOwnNicknameIsAllowed(): void
    {
        $this->joins('Alice');

        $this->opensTheSettings('Alice');
        $this->client->submitForm('Enregistrer', ['nickname' => 'Alice', 'avatar' => 'panda']);

        self::assertResponseRedirects('/e/'.$this->code.'/settings');
        self::assertSame('panda', $this->participant('Alice')->getAvatar());
    }

    #[TestDox('Réduire les animations se pose sur le téléphone, et se retire')]
    public function testReducingMotionIsSetOnThePhone(): void
    {
        $this->joins('Alice');

        $this->opensTheSettings('Alice');
        self::assertSelectorNotExists('body[data-motion]');
        self::assertSelectorTextContains('#settings-display', 'Suit ton réglage système');

        $this->client->submitForm('Réduire les animations');
        $this->client->followRedirect();

        self::assertSelectorExists('body[data-motion="reduce"]');
        self::assertSelectorExists('.toggle--on');

        // Le réglage vaut pour toutes les pages du téléphone.
        $this->client->request('GET', '/e/'.$this->code);
        self::assertSelectorExists('body[data-motion="reduce"]');

        $this->client->request('GET', '/e/'.$this->code.'/settings');
        $this->client->submitForm('Réduire les animations');
        $this->client->followRedirect();

        self::assertSelectorNotExists('body[data-motion]');
    }

    #[TestDox('Quitter la partie ferme la session du téléphone, et garde le joueur dans la partie')]
    public function testLeavingClosesThePhoneSession(): void
    {
        $this->joins('Alice');

        $this->opensTheSettings('Alice');
        $this->client->submitForm('Oui, quitter');

        self::assertResponseRedirects('/j/'.$this->code);

        // Le cookie est retiré, et le même jeton, rejoué, ne vaut plus rien.
        $this->client->getCookieJar()->clear();

        foreach ($this->phones['Alice'] as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }

        $this->client->request('GET', '/e/'.$this->code);
        self::assertResponseRedirects('/j/'.$this->code);

        // Alice est toujours de la partie : ses points et sa cagnotte restent.
        $this->participant('Alice');
    }

    private function opensTheSettings(string $nickname): void
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();

        foreach ($this->phones[$nickname] as $cookie) {
            $jar->set($cookie);
        }

        $this->client->request('GET', '/e/'.$this->code.'/settings');

        self::assertResponseIsSuccessful();
    }

    private function participant(string $nickname): Participant
    {
        $participant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(Participant::class)
            ->findOneBy(['nickname' => $nickname]);

        self::assertInstanceOf(Participant::class, $participant);

        return $participant;
    }

    private function joins(string $nickname, string $avatar = 'renard'): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/j/'.$this->code);
        $this->client->submitForm('Entrer dans la partie', [
            'nickname' => $nickname,
            'avatar' => $avatar,
            'role' => 'player',
        ]);
        $this->client->followRedirect();

        self::assertResponseIsSuccessful();

        $this->phones[$nickname] = $this->client->getCookieJar()->all();
    }
}
