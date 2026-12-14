<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Command\PlaytestCommand;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le script qui ouvre les fenêtres (MVP-27b, #118).
 *
 * Il tourne sur le Mac, jamais dans le conteneur : PHP y vit, mais aucune
 * fenêtre ne s'y ouvre. Son mode à blanc (`PLAYTEST_DRY_RUN=1`) imprime les
 * commandes `open` au lieu de les lancer — c'est ce qui le rend testable ici,
 * sans Chrome et sans Docker.
 *
 * La console est injectée par `PLAYTEST_CONSOLE` : le cas pose une doublure
 * qui imprime le contrat `CLE=valeur`, dont les clés sont lues sur la commande
 * elle-même. Les deux bouts du contrat n'ont ainsi qu'une source.
 *
 * Il vit dans la suite fonctionnelle, faute de mieux : il lance un
 * sous-processus `bash`, ce qui n'est pas le domaine pur auquel
 * `phpunit.dist.xml` réserve la suite unitaire.
 */
final class PlaytestScriptTest extends TestCase
{
    private const string CODE = 'ABC123';

    /** L'URL de reprise porte quatre paramètres : c'est elle qui casse un `eval`. */
    private const string ARBITRE_URL = 'http://localhost:8000/e/ABC123/recovery?participant=0199&nonce=ab12&_expiration=99&_hash=x%2By';

    private string $workspace;

    protected function setUp(): void
    {
        $workspace = \sys_get_temp_dir().'/playtest-'.\bin2hex(\random_bytes(4));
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

    #[TestDox('Le mode à blanc imprime une fenêtre par joueur, plus celle du commissaire')]
    public function testTheDryRunPrintsOneWindowPerPlayerPlusTheCommissioners(): void
    {
        $opened = $this->opened($this->playtest(['3', 'lobby']));

        self::assertCount(4, $opened);

        $profiles = [];

        foreach ($opened as $line) {
            \preg_match("#--user-data-dir=([^']+)#", $line, $matches);
            $profile = $matches[1] ?? '';

            self::assertNotSame('', $profile);
            $profiles[] = $profile;
        }

        // Trois onglets d'un même Chrome partagent le cookie de session : sans
        // profils distincts, on verrait trois fois le même participant.
        self::assertSame($profiles, \array_unique($profiles));

        foreach ($profiles as $profile) {
            self::assertStringStartsWith('/', $profile);
            self::assertStringContainsString(self::CODE, $profile);
        }
    }

    #[TestDox('Sans argument, le script ouvre cinq fenêtres de joueurs : six joueurs avec Arbitre')]
    public function testWithoutArgumentsTheScriptOpensFivePlayerWindows(): void
    {
        $opened = $this->opened($this->playtest([]));

        self::assertCount(6, $opened);
    }

    #[TestDox('Zéro fenêtre de joueur : seule celle du commissaire s\'ouvre, sans erreur')]
    public function testZeroPlayerWindowsOpensOnlyTheCommissioners(): void
    {
        self::assertCount(1, $this->opened($this->playtest(['0', 'lobby'])));
    }

    #[TestDox("Cinq fenêtres tiennent dans la largeur de l'écran, en se chevauchant")]
    public function testFivePlayerWindowsFitTheWidthOfTheScreen(): void
    {
        $opened = $this->opened($this->playtest(['5', 'lobby'], ['PLAYTEST_DRY_RUN' => '1', 'PLAYTEST_LARGEUR' => '1512']));

        // Un écran de 1512 points, des fenêtres de 400 : le pas tombe à 278, et
        // la dernière s'arrête au bord.
        self::assertSame([0, 278, 556, 834, 1112], $this->columns(\array_slice($opened, 1)));
    }

    #[TestDox('Trois fenêtres gardent leur écart : elles tiennent côte à côte')]
    public function testThreePlayerWindowsStaySideBySide(): void
    {
        $opened = $this->opened($this->playtest(['3', 'lobby'], ['PLAYTEST_DRY_RUN' => '1', 'PLAYTEST_LARGEUR' => '1512']));

        self::assertSame([0, 420, 840], $this->columns(\array_slice($opened, 1)));
    }

    #[TestDox("La fenêtre du commissaire s'ouvre en premier, sur le lien Arbitre et sur le mur")]
    public function testTheCommissionersWindowOpensFirstOnTheArbitreLinkAndTheWall(): void
    {
        $opened = $this->opened($this->playtest(['3', 'lobby']));

        // Le lien de reprise ne vaut que dix minutes : il s'ouvre avant que
        // les joueurs ne s'inscrivent, pas après.
        self::assertStringContainsString(self::ARBITRE_URL, $opened[0]);
        self::assertStringContainsString('/e/'.self::CODE.'/master', $opened[0]);
    }

    #[TestDox("Les fenêtres joueurs s'ouvrent sur le formulaire d'entrée")]
    public function testThePlayerWindowsOpenOnTheJoinForm(): void
    {
        $opened = $this->opened($this->playtest(['2', 'lobby']));

        self::assertCount(3, $opened);
        self::assertStringContainsString('/j/'.self::CODE, $opened[1]);
        self::assertStringContainsString('/j/'.self::CODE, $opened[2]);
    }

    #[TestDox("Un stade autre que le lobby fait appeler la commande d'avancée")]
    public function testAStageOtherThanTheLobbyCallsTheAdvanceCommand(): void
    {
        $this->playtest(['3', 'tour1']);

        $calls = (string) \file_get_contents($this->workspace.'/calls');

        self::assertStringContainsString('betclash:playtest:avance '.self::CODE, $calls);
        self::assertStringContainsString('--stade=tour1', $calls);

        // Trois fenêtres, et Arbitre : il est joueur, donc déjà compté dans
        // l'effectif avant que la première fenêtre ne s'inscrive.
        self::assertStringContainsString('--joueurs=4', $calls);
    }

    #[TestDox('Le script rappelle la seule étape manuelle : le mot de passe du desk')]
    public function testTheScriptRecallsTheOnlyManualStep(): void
    {
        $output = $this->playtest(['3', 'lobby']);

        self::assertStringContainsString('/e/'.self::CODE.'/staff', $output);
        self::assertStringContainsString('BETCLASH_STAFF_PASSWORD', $output);
    }

    #[TestDox('Le mode à blanc imprime la commande telle quelle, drapeaux compris')]
    public function testTheDryRunPrintsTheCommandAsItStands(): void
    {
        $opened = $this->opened($this->playtest(['1', 'lobby']));

        // Une paraphrase finirait par diverger de ce que le script lance : les
        // drapeaux sont posés une fois, et les deux chemins lisent la même liste.
        self::assertStringContainsString("'--no-first-run'", $opened[0]);
        self::assertStringContainsString("'--no-default-browser-check'", $opened[0]);
        self::assertStringContainsString("'--window-size=400,860'", $opened[1]);

        // La ligne doit être rejouable telle quelle : l'URL de reprise porte des
        // « & », et sans citation la moitié partirait en tâche de fond.
        self::assertStringContainsString("'".self::ARBITRE_URL."'", $opened[0]);
    }

    #[TestDox("Le mode à blanc n'écrit rien sur le disque")]
    public function testTheDryRunWritesNothingToDisk(): void
    {
        $this->playtest(['3', 'lobby']);

        self::assertDirectoryDoesNotExist(\dirname(__DIR__, 2).'/var/playtest/'.self::CODE);
    }

    #[TestDox("Sans Chrome, le script le dit, imprime les URL et la commande d'avancée")]
    public function testWithoutChromeTheScriptSaysSoAndPrintsTheUrls(): void
    {
        $output = $this->playtest(['3', 'tour1'], ['PLAYTEST_CHROME' => '/nulle/part']);

        self::assertStringContainsString('/nulle/part', $output);
        self::assertStringContainsString('/j/'.self::CODE, $output);
        self::assertStringContainsString('betclash:playtest:avance '.self::CODE, $output);
        self::assertSame([], $this->opened($output));
        self::assertDirectoryDoesNotExist(\dirname(__DIR__, 2).'/var/playtest/'.self::CODE);
    }

    /**
     * L'abscisse de chaque fenêtre, dans l'ordre d'ouverture.
     *
     * @param list<string> $opened
     *
     * @return list<int>
     */
    private function columns(array $opened): array
    {
        return \array_map(
            static function (string $line): int {
                self::assertSame(1, \preg_match('#--window-position=(\d+),#', $line, $matches));

                return (int) $matches[1];
            },
            $opened,
        );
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
        $console = $this->console();
        $root = \dirname(__DIR__, 2);

        $exported = '';

        foreach ($environment as $name => $value) {
            $exported .= $name.'='.\escapeshellarg($value).' ';
        }

        $command = \sprintf(
            'cd %s && %sPLAYTEST_CONSOLE=%s bin/playtest %s 2>&1',
            \escapeshellarg($root),
            $exported,
            \escapeshellarg($console),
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
            'ARBITRE_URL' => self::ARBITRE_URL,
            'MASTER_URL' => 'http://localhost:8000/e/'.self::CODE.'/master?t=jeton%20hostile%20%26%20suite',
            'STAFF_URL' => 'http://localhost:8000/e/'.self::CODE.'/staff',
            'DESK_URL' => 'http://localhost:8000/e/'.self::CODE.'/desk',
            'DIRECTION_URL' => 'http://localhost:8000/e/'.self::CODE.'/desk/direction',
        ];

        $lines = [];

        foreach (PlaytestCommand::SHELL_KEYS as $key) {
            self::assertArrayHasKey($key, $values);
            $lines[] = $key.'='.$values[$key];
        }

        $stub = $this->workspace.'/console';
        \file_put_contents($stub, \sprintf(
            "#!/usr/bin/env bash\necho \"\$@\" >> %s\nif [ \"\$1\" = 'betclash:playtest' ]; then\n  cat <<'KEYS'\n%s\nKEYS\nfi\n",
            \escapeshellarg($this->workspace.'/calls'),
            \implode("\n", $lines),
        ));
        \chmod($stub, 0o755);

        return $stub;
    }
}
