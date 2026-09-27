<?php

declare(strict_types=1);

namespace App\Command;

use App\Shared\Ops\ProductionReadiness;
use App\Shared\Ops\ReadinessFinding;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Ce que l'entrypoint de l'image de production lance avant de servir la
 * première requête (MVP-25, #26) : un code de sortie non nul et le conteneur
 * ne sert rien.
 *
 * Elle lit l'environnement **effectif** dans `$_ENV` et `$_SERVER` — là où
 * Dotenv fusionne le `.env` versionné et les vraies variables du conteneur, et
 * là même où le processeur d'environnement de Symfony va chercher ce que
 * résolvent les `%env(…)%` de `config/packages/`. Surtout pas `getenv()` :
 * Dotenv n'appelle pas `putenv()`, donc `getenv()` ne verrait presque rien et
 * déclarerait vide une installation renseignée.
 */
#[AsCommand(
    name: self::NAME,
    description: "Vérifie qu'une installation de production peut servir sans danger",
)]
final class ProdCheckCommand extends Command
{
    public const string NAME = 'betclash:prod:check';

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $style = new SymfonyStyle($input, $output);

        $sample = ProductionReadiness::sampleOf(self::read($this->projectDir.'/.env'));

        $findings = ProductionReadiness::inspect(
            effective: $this->effective(\array_keys($sample)),
            sample: $sample,
            declaredImports: $this->declaredImports(),
            compiledImports: $this->compiledImports(),
        );

        $blocking = \array_values(\array_filter($findings, static fn (ReadinessFinding $f): bool => $f->blocking()));
        $warnings = \array_values(\array_filter($findings, static fn (ReadinessFinding $f): bool => !$f->blocking()));

        if ([] !== $warnings) {
            $style->warning(\array_map(static fn (ReadinessFinding $f): string => $f->message, $warnings));
        }

        if ([] === $blocking) {
            $style->success('Cette installation peut servir.');

            return self::SUCCESS;
        }

        $style->error(\array_map(static fn (ReadinessFinding $f): string => $f->message, $blocking));
        $style->comment('Renseigne ces variables dans le fichier passé à « docker compose --env-file », puis relance.');

        return self::FAILURE;
    }

    /**
     * @param list<string> $declared
     *
     * @return array<string, string>
     */
    private function effective(array $declared): array
    {
        $effective = [];

        foreach ([...$declared, ...ProductionReadiness::MERCURE_HUB_KEYS] as $name) {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? null;

            if (\is_string($value)) {
                $effective[$name] = $value;
            }
        }

        return $effective;
    }

    /** @return list<string> */
    private function declaredImports(): array
    {
        /** @var array<string, mixed> $importmap */
        $importmap = require $this->projectDir.'/importmap.php';

        return \array_keys($importmap);
    }

    /**
     * La table d'imports que `asset-map:compile` écrit dans l'image, ou `null`
     * si elle manque — l'application répondrait alors 200 partout, sans une
     * ligne de JavaScript.
     *
     * @return array<string, mixed>|null
     */
    private function compiledImports(): ?array
    {
        $path = $this->projectDir.'/public/assets/importmap.json';

        if (!\is_file($path)) {
            return null;
        }

        /** @var array<string, mixed> $compiled */
        $compiled = \json_decode(self::read($path), true, 512, \JSON_THROW_ON_ERROR);

        return $compiled;
    }

    private static function read(string $path): string
    {
        $contents = \file_get_contents($path);

        if (false === $contents) {
            throw new \RuntimeException(\sprintf('Fichier illisible : %s.', $path));
        }

        return $contents;
    }
}
