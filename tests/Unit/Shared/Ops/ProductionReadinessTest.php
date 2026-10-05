<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Ops;

use App\Shared\Ops\ProductionReadiness;
use App\Shared\Ops\ReadinessFinding;
use App\Tests\Support\ASaneProductionEnvironment;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Le garde-fou de la mise en production (MVP-25, #26) : l'image refuse de servir
 * tant qu'un secret vaut encore la valeur d'exemple du dépôt.
 */
final class ProductionReadinessTest extends TestCase
{
    use ASaneProductionEnvironment;

    #[TestDox('Une installation correctement renseignée ne produit aucun constat')]
    public function testAProperlyConfiguredInstallationProducesNoFinding(): void
    {
        self::assertSame([], self::inspect());
    }

    #[TestDox("Un secret resté sur la valeur d'exemple du dépôt est une erreur")]
    public function testASecretLeftOnTheRepositorySampleIsAnError(): void
    {
        $findings = self::inspect(effective: ['BETCLASH_STAFF_PASSWORD' => 'change-moi']);

        self::assertBlocking('BETCLASH_STAFF_PASSWORD', $findings);
    }

    #[TestDox('Une variable sensible absente compte pour non renseignée')]
    public function testAMissingSensitiveVariableCountsAsUnset(): void
    {
        $findings = self::inspect(effective: ['APP_SECRET' => null]);

        self::assertBlocking('APP_SECRET', $findings);
    }

    #[TestDox('Une variable sensible laissée vide est une erreur, pas un silence')]
    public function testASensitiveVariableLeftEmptyIsAnError(): void
    {
        $findings = self::inspect(effective: ['MERCURE_JWT_SECRET' => '']);

        self::assertBlocking('MERCURE_JWT_SECRET', $findings);
        self::assertStringContainsString('renseignée', self::messages($findings));
    }

    #[TestDox("Une variable du .env que personne n'a classée fait échouer la vérification")]
    public function testAnUnclassifiedDotEnvVariableFailsTheCheck(): void
    {
        $findings = self::inspect(sample: ['BETCLASH_NOUVEAUTE' => 'exemple']);

        self::assertBlocking('BETCLASH_NOUVEAUTE', $findings);
        self::assertStringContainsString('classée', self::messages($findings));
    }

    #[TestDox('Toutes les variables du .env versionné sont classées')]
    public function testEveryVariableOfTheCommittedDotEnvIsClassified(): void
    {
        $sample = ProductionReadiness::sampleOf((string) \file_get_contents(__DIR__.'/../../../../.env'));

        $findings = ProductionReadiness::inspect(
            effective: \array_merge(
                \array_map(static fn (string $value): string => $value.'-en-production', $sample),
                ['APP_ENV' => 'prod'],
            ),
            sample: $sample,
            declaredImports: [],
            compiledImports: [],
        );

        self::assertStringNotContainsString('classée', self::messages($findings));
    }

    #[TestDox('Une application qui ne tourne pas en APP_ENV=prod est une erreur')]
    public function testAnApplicationNotRunningInProdEnvironmentIsAnError(): void
    {
        $findings = self::inspect(effective: ['APP_ENV' => 'dev']);

        self::assertBlocking('APP_ENV', $findings);
    }

    #[TestDox('Une clé Mercure différente entre Caddy et Symfony est une erreur')]
    public function testAMercureKeyDifferingBetweenCaddyAndSymfonyIsAnError(): void
    {
        $findings = self::inspect(effective: ['MERCURE_SUBSCRIBER_JWT_KEY' => 'pas-la-meme']);

        self::assertBlocking('MERCURE_SUBSCRIBER_JWT_KEY', $findings);
    }

    #[TestDox("Une image sans table d'imports compilée est une erreur")]
    public function testAnImageWithoutACompiledImportMapIsAnError(): void
    {
        $findings = self::inspect(compiledImports: null);

        self::assertBlocking('importmap.json', $findings);
    }

    #[TestDox('Un paquet distant absent de la table compilée est une erreur')]
    public function testARemotePackageMissingFromTheCompiledImportMapIsAnError(): void
    {
        $findings = self::inspect(
            declaredImports: ['app', '@hotwired/turbo'],
            compiledImports: ['app' => ['path' => '/assets/app-abc.js']],
        );

        self::assertBlocking('@hotwired/turbo', $findings);
    }

    #[TestDox('Une adresse publique en clair est un avertissement, pas un refus')]
    public function testAPlainHttpPublicAddressWarnsWithoutBlocking(): void
    {
        $findings = self::inspect(effective: [
            'DEFAULT_URI' => 'http://203.0.113.10',
            'MERCURE_PUBLIC_URL' => 'http://203.0.113.10/.well-known/mercure',
        ]);

        self::assertNotSame([], $findings);
        foreach ($findings as $finding) {
            self::assertFalse($finding->blocking());
        }
        self::assertStringContainsString('Secure', self::messages($findings));
    }

    #[TestDox('Un mailer qui ne part nulle part est un avertissement : les organisateurs ne recevraient pas leur lien')]
    public function testAMailerThatSendsNowhereWarnsThatOrganizersGetNoLink(): void
    {
        $findings = self::inspect(effective: ['MAILER_DSN' => 'null://null']);

        self::assertCount(1, $findings);
        self::assertFalse($findings[0]->blocking());
        self::assertStringContainsString('MAILER_DSN', self::messages($findings));
    }

    #[TestDox('Sans jeton GitHub, « Un bug, une idée ? » est éteint : un avertissement, pas un refus')]
    public function testAMissingGitHubTokenWarnsThatFeedbackIsOff(): void
    {
        $findings = self::inspect(effective: ['BETCLASH_FEEDBACK_GITHUB_TOKEN' => '']);

        self::assertCount(1, $findings);
        self::assertFalse($findings[0]->blocking());
        self::assertStringContainsString('BETCLASH_FEEDBACK_GITHUB_TOKEN', self::messages($findings));
    }

    /**
     * Une installation saine, dont chaque test ne dérange qu'une pièce.
     *
     * @param array<string, string|null> $effective
     * @param array<string, string>      $sample
     * @param list<string>               $declaredImports
     * @param array<string, mixed>|null  $compiledImports
     *
     * @return list<ReadinessFinding>
     */
    private static function inspect(
        array $effective = [],
        array $sample = [],
        array $declaredImports = [],
        ?array $compiledImports = [],
    ): array {
        return ProductionReadiness::inspect(
            effective: \array_filter(
                \array_merge(self::aSaneProductionEnvironment(), $effective),
                static fn (?string $value): bool => null !== $value,
            ),
            sample: \array_merge(self::SAMPLE, $sample),
            declaredImports: $declaredImports,
            compiledImports: $compiledImports,
        );
    }

    /** Les valeurs d'exemple du dépôt, réduites à ce que les tests dérangent. */
    private const array SAMPLE = [
        'APP_ENV' => 'dev',
        'APP_SECRET' => '',
        'BETCLASH_STAFF_PASSWORD' => 'change-moi',
        'BETCLASH_MASTER_TOKEN' => 'change-moi-aussi',
        'DATABASE_URL' => 'postgresql://betclash:betclash@127.0.0.1:5432/betclash?serverVersion=16&charset=utf8',
        'DEFAULT_URI' => 'http://localhost:8000',
        'MERCURE_URL' => 'http://mercure/.well-known/mercure',
        'MERCURE_PUBLIC_URL' => 'http://localhost:3000/.well-known/mercure',
        'MERCURE_JWT_SECRET' => '!ChangeThisMercureHubJWTSecretKey!',
        'MAILER_DSN' => 'null://null',
        'MAILER_FROM' => 'BetClash <connexion@betclash.app>',
        'BETCLASH_FEEDBACK_GITHUB_TOKEN' => '',
        'BETCLASH_FEEDBACK_GITHUB_REPOSITORY' => 'petite-olive-verte/betclash',
    ];

    /** @param list<ReadinessFinding> $findings */
    private static function assertBlocking(string $needle, array $findings): void
    {
        $blocking = \array_filter($findings, static fn (ReadinessFinding $f): bool => $f->blocking());

        self::assertStringContainsString($needle, self::messages($blocking));
    }

    /** @param iterable<ReadinessFinding> $findings */
    private static function messages(iterable $findings): string
    {
        $messages = [];
        foreach ($findings as $finding) {
            $messages[] = $finding->level->value.' : '.$finding->message;
        }

        return \implode("\n", $messages);
    }
}
