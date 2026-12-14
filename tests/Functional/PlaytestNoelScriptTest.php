<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Command\PlaytestCommand;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le script qui ouvre les fenêtres de l'Olympiade de Noël (#292).
 *
 * Comme `PlaytestScriptTest`, il joue le script en mode à blanc
 * (`PLAYTEST_DRY_RUN=1`), contre une doublure de console qui rend le contrat
 * `--format=shell` : les clés de la commande, puis une ligne `PLAYER=` par
 * joueur.
 */
final class PlaytestNoelScriptTest extends TestCase
{
    private const string CODE = 'NOE123';

    private string $workspace;

    protected function setUp(): void
    {
        $workspace = \sys_get_temp_dir().'/playtest-noel-'.\bin2hex(\random_bytes(4));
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

    #[TestDox('Le script demande l\'Olympiade de Noël à huit joueurs par défaut')]
    public function testTheScriptAsksForEightPlayersByDefault(): void
    {
        $this->playtest([]);

        self::assertSame("betclash:playtest --noel --joueurs=8 --format=shell\n", \file_get_contents($this->workspace.'/calls'));
    }

    #[TestDox('La fenêtre du commissaire s\'ouvre en premier, puis une fenêtre par joueur, chacune sur son lien')]
    public function testOneWindowPerPlayerOnItsOwnLink(): void
    {
        $opened = $this->opened($this->playtest(['8']));

        self::assertCount(9, $opened);
        self::assertStringContainsString($this->arbitre(), $opened[0]);
        self::assertStringContainsString('/master?t=', $opened[0]);
        self::assertStringContainsString('/desk/direction', $opened[0]);

        foreach ($this->players() as $index => [, , $link]) {
            self::assertStringContainsString("'".$link."'", $opened[$index + 1]);
            self::assertStringContainsString('joueur'.($index + 1), $opened[$index + 1]);
        }
    }

    #[TestDox('Le résumé rappelle les gestes à la main : un clic par fenêtre joueur, puis le mot de passe')]
    public function testTheSummaryRecallsTheManualSteps(): void
    {
        $output = $this->playtest(['8']);

        self::assertStringContainsString('« Reprendre ma place »', $output);
        self::assertStringContainsString('« Nouveau lien »', $output);
    }

    #[TestDox('Un effectif refusé par la commande : le script rend son message et sort en erreur')]
    public function testARefusedHeadcountIsShownAndFails(): void
    {
        [$status, $output] = $this->launch(['10']);

        self::assertSame(1, $status);
        self::assertStringContainsString('multiple de 4', $output);
        self::assertSame([], $this->opened($output));
    }

    #[TestDox("Le mode à blanc n'écrit rien sur le disque")]
    public function testTheDryRunWritesNothingToDisk(): void
    {
        $this->playtest(['8']);

        self::assertDirectoryDoesNotExist(\dirname(__DIR__, 2).'/var/playtest/'.self::CODE);
    }

    #[TestDox('Sans Chrome, le script le dit et imprime le lien de chaque joueur')]
    public function testWithoutChromeTheScriptPrintsTheLinks(): void
    {
        [$status, $output] = $this->launch(['8'], ['PLAYTEST_CHROME' => '/nulle/part']);

        self::assertSame(0, $status);
        self::assertStringContainsString('/nulle/part', $output);
        self::assertStringContainsString($this->players()[0][2], $output);
        self::assertSame([], $this->opened($output));
    }

    #[TestDox('Le résumé donne le lien de chaque joueur, avec son pseudo et son équipe')]
    public function testTheSummaryGivesEachPlayersLink(): void
    {
        $output = $this->playtest(['8']);

        foreach ($this->players() as [$team, $nickname, $link]) {
            self::assertStringContainsString($nickname.' ('.$team.')  '.$link, $output);
        }

        self::assertStringContainsString('BETCLASH_STAFF_PASSWORD', $output);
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
     * @param list<string> $arguments
     */
    private function playtest(array $arguments): string
    {
        [$status, $output] = $this->launch($arguments);

        self::assertSame(0, $status, $output);

        return $output;
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     *
     * @return array{int, string} le code de sortie et la sortie
     */
    private function launch(array $arguments, array $environment = ['PLAYTEST_DRY_RUN' => '1']): array
    {
        $exported = '';

        foreach ($environment as $name => $value) {
            $exported .= $name.'='.\escapeshellarg($value).' ';
        }

        $command = \sprintf(
            'cd %s && %sPLAYTEST_CONSOLE=%s bin/playtest-noel %s 2>&1',
            \escapeshellarg(\dirname(__DIR__, 2)),
            $exported,
            \escapeshellarg($this->console()),
            \implode(' ', \array_map(\escapeshellarg(...), $arguments)),
        );

        $output = [];
        $status = 0;
        \exec($command, $output, $status);

        return [$status, \implode("\n", $output)];
    }

    /**
     * Les joueurs que rend la doublure : leur équipe, leur pseudo, leur lien.
     * Un lien de reprise porte des `&`, que le script ne doit pas casser.
     *
     * @return list<array{string, string, string}>
     */
    private function players(): array
    {
        $players = [];

        foreach (['Les Lutins' => ['Alice', 'Malo'], 'Les Rennes' => ['Bob', 'Lou'], 'Les Étoiles' => ['Zoé', 'Lina'], 'Les Sapins' => ['Paul', 'Rose']] as $team => $nicknames) {
            foreach ($nicknames as $nickname) {
                $players[] = [$team, $nickname, \sprintf('http://localhost:8000/e/%s/recovery?participant=%s&nonce=ab&_expiration=99&_hash=x%%2By', self::CODE, \strtolower($nickname))];
            }
        }

        return $players;
    }

    private function arbitre(): string
    {
        return 'http://localhost:8000/e/'.self::CODE.'/recovery?participant=arbitre&nonce=cd&_expiration=99&_hash=z';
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
            'ARBITRE_URL' => $this->arbitre(),
            'MASTER_URL' => 'http://localhost:8000/e/'.self::CODE.'/master?t=jeton',
            'STAFF_URL' => 'http://localhost:8000/e/'.self::CODE.'/staff',
            'DESK_URL' => 'http://localhost:8000/e/'.self::CODE.'/desk',
            'DIRECTION_URL' => 'http://localhost:8000/e/'.self::CODE.'/desk/direction',
        ];

        $lines = [];

        foreach (PlaytestCommand::SHELL_KEYS as $key) {
            $lines[] = $key.'='.$values[$key];
        }

        foreach ($this->players() as [$team, $nickname, $link]) {
            $lines[] = 'PLAYER='.$team.'|'.$nickname.'|'.$link;
        }

        $stub = $this->workspace.'/console';
        \file_put_contents($stub, \sprintf(
            // Comme la commande, la doublure refuse un effectif inégal : son
            // message part sur la sortie standard, et elle sort en erreur.
            "#!/usr/bin/env bash\necho \"\$@\" >> %s\nif [ \"\$3\" = '--joueurs=10' ]; then\n  echo ' [ERROR] Un effectif multiple de 4, entre 4 et 20.'\n  exit 1\nfi\nif [ \"\$1\" = 'betclash:playtest' ]; then\n  cat <<'KEYS'\n%s\nKEYS\nfi\n",
            \escapeshellarg($this->workspace.'/calls'),
            \implode("\n", $lines),
        ));
        \chmod($stub, 0o755);

        return $stub;
    }
}
