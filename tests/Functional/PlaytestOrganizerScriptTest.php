<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Command\PlaytestAwaitCommand;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le script qui rejoue le parcours de l'organisateur depuis l'inscription.
 *
 * Comme `PlaytestScriptTest` : le mode à blanc imprime les commandes `open`,
 * et la console est une doublure qui rend le contrat de
 * `betclash:playtest:attend` sans attendre personne.
 */
final class PlaytestOrganizerScriptTest extends TestCase
{
    private const string CODE = 'ABC123';

    private string $workspace;

    protected function setUp(): void
    {
        $workspace = \sys_get_temp_dir().'/playtest-organisateur-'.\bin2hex(\random_bytes(4));
        \mkdir($workspace);
        $this->workspace = $workspace;
    }

    protected function tearDown(): void
    {
        $files = \glob($this->workspace.'/*');

        foreach (false === $files ? [] : $files as $file) {
            \unlink($file);
        }

        \rmdir($this->workspace);
    }

    #[TestDox("La fenêtre de l'organisateur s'ouvre en premier, sur la connexion et la boîte Mailpit")]
    public function testTheOrganizersWindowOpensFirstOnTheLoginPageAndTheMailbox(): void
    {
        $opened = $this->opened($this->playtest(['2']));

        self::assertStringContainsString("'http://localhost:8000/connexion'", $opened[0]);
        self::assertStringContainsString("'http://localhost:8026'", $opened[0]);
    }

    #[TestDox("Le lobby ouvert, le mur rejoint le profil de l'organisateur et chaque joueur a sa fenêtre")]
    public function testOnceTheLobbyIsOpenTheWallAndThePlayerWindowsOpen(): void
    {
        $opened = $this->opened($this->playtest(['3']));

        self::assertCount(5, $opened);
        self::assertStringContainsString('/e/'.self::CODE.'/master', $opened[1]);
        self::assertSame($this->profile($opened[0]), $this->profile($opened[1]));

        // Trois onglets d'un même Chrome partagent le cookie de session : sans
        // profils distincts, on verrait trois fois le même participant.
        $profiles = \array_map($this->profile(...), \array_slice($opened, 2));
        self::assertSame($profiles, \array_unique($profiles));

        foreach (\array_slice($opened, 2) as $line) {
            self::assertStringContainsString("'http://localhost:8000/j/".self::CODE."'", $line);
        }
    }

    #[TestDox("Le script attend le lobby par la commande d'attente, en sortie machine")]
    public function testTheScriptWaitsForTheLobbyThroughTheAwaitCommand(): void
    {
        $this->playtest(['2']);

        self::assertStringContainsString(
            'betclash:playtest:attend --format=shell',
            (string) \file_get_contents($this->workspace.'/calls'),
        );
    }

    #[TestDox('Sans Chrome, le script le dit, attend quand même et imprime les URL')]
    public function testWithoutChromeTheScriptSaysSoAndPrintsTheUrls(): void
    {
        $output = $this->playtest(['3'], ['PLAYTEST_CHROME' => '/nulle/part']);

        self::assertStringContainsString('/nulle/part', $output);
        self::assertStringContainsString('http://localhost:8000/connexion', $output);
        self::assertStringContainsString('/j/'.self::CODE, $output);
        self::assertSame([], $this->opened($output));
    }

    private function profile(string $line): string
    {
        self::assertSame(1, \preg_match("#--user-data-dir=([^']+)#", $line, $matches));

        return $matches[1];
    }

    /**
     * Les commandes `open` qu'un vrai Mac aurait lancées, dans l'ordre.
     *
     * @return list<string>
     */
    private function opened(string $output): array
    {
        return \array_values(\array_filter(
            \explode("\n", $output),
            static fn (string $line): bool => \str_contains($line, 'open -na'),
        ));
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     */
    private function playtest(array $arguments, array $environment = ['PLAYTEST_DRY_RUN' => '1']): string
    {
        $exported = '';

        foreach ($environment as $name => $value) {
            $exported .= $name.'='.\escapeshellarg($value).' ';
        }

        $command = \sprintf(
            'cd %s && %sPLAYTEST_CONSOLE=%s bin/playtest-organisateur %s 2>&1',
            \escapeshellarg(\dirname(__DIR__, 2)),
            $exported,
            \escapeshellarg($this->console()),
            \implode(' ', \array_map(\escapeshellarg(...), $arguments)),
        );

        $output = [];
        $status = 0;
        \exec($command, $output, $status);

        self::assertSame(0, $status, \implode("\n", $output));

        return \implode("\n", $output);
    }

    /**
     * La doublure de `bin/console` : elle note ce qu'on lui demande, et rend
     * le contrat `--format=shell` tel que la commande l'imprime.
     */
    private function console(): string
    {
        $values = [
            'CODE' => self::CODE,
            'JOIN_URL' => 'http://localhost:8000/j/'.self::CODE,
            'MASTER_URL' => 'http://localhost:8000/e/'.self::CODE.'/master?t=jeton%20hostile%20%26%20suite',
            'ORGANIZER_URL' => 'http://localhost:8000/evenements/'.self::CODE,
        ];

        $lines = [];

        foreach (PlaytestAwaitCommand::SHELL_KEYS as $key) {
            self::assertArrayHasKey($key, $values);
            $lines[] = $key.'='.$values[$key];
        }

        $stub = $this->workspace.'/console';
        \file_put_contents($stub, \sprintf(
            "#!/usr/bin/env bash\necho \"\$@\" >> %s\nif [ \"\$1\" = 'betclash:playtest:attend' ]; then\n  cat <<'KEYS'\n%s\nKEYS\nfi\n",
            \escapeshellarg($this->workspace.'/calls'),
            \implode("\n", $lines),
        ));
        \chmod($stub, 0o755);

        return $stub;
    }
}
