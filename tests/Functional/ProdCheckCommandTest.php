<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Command\ProdCheckCommand;
use App\Tests\Support\ASaneProductionEnvironment;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * La vérification de mise en production (MVP-25, #26), vue depuis le terminal
 * de celui qui installe : elle lit l'environnement que l'application utilisera
 * vraiment, et son code de sortie commande l'entrypoint de l'image.
 */
final class ProdCheckCommandTest extends KernelTestCase
{
    use ASaneProductionEnvironment;

    /**
     * L'environnement du processus, à remettre en place : il suit les cas suivants.
     *
     * @var array<mixed>
     */
    private array $environment;

    /**
     * Idem pour `$_SERVER` : c'est là que Dotenv pose aussi les variables, et
     * la commande doit les y voir.
     *
     * @var array<mixed>
     */
    private array $server;

    private Application $application;

    /** Le chemin de la table d'imports compilée, que ce test pose lui-même. */
    private ?string $compiled = null;

    /** Ce que la table d'imports contenait avant, s'il y avait déjà une image compilée. */
    private ?string $compiledBefore = null;

    /**
     * Le noyau est monté **avant** que les cas ne touchent à `$_ENV` : poser
     * `APP_ENV=prod` d'abord ferait booter un noyau de production ici.
     */
    protected function setUp(): void
    {
        $this->environment = $_ENV;
        $this->server = $_SERVER;
        $this->application = new Application(self::bootKernel());
    }

    protected function tearDown(): void
    {
        $_ENV = $this->environment;
        $_SERVER = $this->server;

        if (null !== $this->compiled) {
            if (null === $this->compiledBefore) {
                \unlink($this->compiled);
            } else {
                \file_put_contents($this->compiled, $this->compiledBefore);
            }

            $this->compiled = null;
            $this->compiledBefore = null;
        }

        parent::tearDown();
    }

    #[TestDox("Sur les valeurs d'exemple du dépôt, la commande échoue et nomme les fautives")]
    public function testOnTheRepositorySamplesTheCommandFailsAndNamesTheOffenders(): void
    {
        $_ENV['BETCLASH_STAFF_PASSWORD'] = 'change-moi';
        $_ENV['MERCURE_JWT_SECRET'] = '!ChangeThisMercureHubJWTSecretKey!';

        $tester = $this->check();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        $display = $tester->getDisplay();
        self::assertStringContainsString('BETCLASH_STAFF_PASSWORD', $display);
        self::assertStringContainsString('MERCURE_JWT_SECRET', $display);
    }

    #[TestDox('Sur une installation renseignée, la commande réussit')]
    public function testOnAConfiguredInstallationTheCommandSucceeds(): void
    {
        $this->giveASaneEnvironment();

        $tester = $this->check();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    #[TestDox('Une variable posée dans $_SERVER seul est vue : la commande ne lit pas getenv()')]
    public function testAVariableSetInServerOnlyIsSeen(): void
    {
        $this->giveASaneEnvironment();

        // Dotenv pose les variables dans `$_ENV` **et** `$_SERVER`, sans jamais
        // appeler `putenv()` : une commande qui lirait `getenv()` ne verrait
        // rien ici, et déclarerait l'installation vide donc dangereuse.
        unset($_ENV['BETCLASH_MASTER_TOKEN']);
        $_SERVER['BETCLASH_MASTER_TOKEN'] = 'un-vrai-jeton-de-mur';
        self::assertFalse(\getenv('BETCLASH_MASTER_TOKEN'));

        $tester = $this->check();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    private function check(): CommandTester
    {
        $tester = new CommandTester($this->application->find(ProdCheckCommand::NAME));
        $tester->execute([]);

        return $tester;
    }

    /**
     * Ce que l'installateur aura posé : de vrais secrets, une adresse publique
     * en HTTPS, et des assets compilés. La table d'imports vit dans un
     * répertoire que git ignore : elle peut manquer ici comme en intégration
     * continue, ou déjà contenir le résultat d'un `asset-map:compile` local. Le
     * test la pose donc toujours lui-même, et remet ensuite ce qu'il a trouvé —
     * sinon son verdict dépendrait de la machine qui le joue.
     */
    private function giveASaneEnvironment(): void
    {
        $_ENV = \array_merge($_ENV, self::aSaneProductionEnvironment());

        /** @var array<string, mixed> $declared */
        $declared = require \dirname(__DIR__, 2).'/importmap.php';
        $compiled = [];
        foreach (\array_keys($declared) as $name) {
            $compiled[$name] = ['path' => '/assets/'.$name, 'type' => 'js'];
        }

        $path = \dirname(__DIR__, 2).'/public/assets/importmap.json';
        $this->compiledBefore = \is_file($path) ? (string) \file_get_contents($path) : null;

        if (!\is_dir(\dirname($path))) {
            \mkdir(\dirname($path), 0o777, true);
        }
        \file_put_contents($path, \json_encode($compiled, \JSON_THROW_ON_ERROR));
        $this->compiled = $path;
    }
}
