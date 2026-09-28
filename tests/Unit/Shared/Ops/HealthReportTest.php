<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Ops;

use App\Shared\Ops\HealthReport;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Ce que `/health` répond, réduit à sa décision : deux sondes, un verdict, un
 * code (MVP-28, #29). La route n'ajoute rien à ce qui se lit ici.
 */
final class HealthReportTest extends TestCase
{
    #[TestDox('Deux sondes qui passent font une installation qui sert')]
    public function testTwoPassingProbesMakeAServingInstallation(): void
    {
        $report = HealthReport::of(['database' => true, 'mercure' => true]);

        self::assertTrue($report->isHealthy());
        self::assertSame(200, $report->statusCode());
        self::assertSame(
            ['status' => 'ok', 'checks' => ['database' => 'ok', 'mercure' => 'ok']],
            $report->payload(),
        );
    }

    #[TestDox('Une seule sonde tombée suffit à refuser de dire que tout va bien')]
    public function testASingleFailedProbeIsEnoughToRefuseTheAllClear(): void
    {
        $report = HealthReport::of(['database' => true, 'mercure' => false]);

        self::assertFalse($report->isHealthy());
        self::assertSame(503, $report->statusCode());
        self::assertSame(
            ['status' => 'down', 'checks' => ['database' => 'ok', 'mercure' => 'ko']],
            $report->payload(),
        );
    }

    #[TestDox('La charge utile nomme la sonde fautive, et elle seule')]
    public function testThePayloadNamesTheFailingProbeAndOnlyIt(): void
    {
        $report = HealthReport::of(['database' => false, 'mercure' => true]);

        self::assertFalse($report->isHealthy());
        self::assertSame(503, $report->statusCode());
        self::assertSame(
            ['status' => 'down', 'checks' => ['database' => 'ko', 'mercure' => 'ok']],
            $report->payload(),
        );
    }

    #[TestDox('Les deux sondes tombées ne donnent pas un verdict plus grave')]
    public function testBothFallenProbesDoNotGiveAWorseVerdict(): void
    {
        $report = HealthReport::of(['database' => false, 'mercure' => false]);

        self::assertFalse($report->isHealthy());
        self::assertSame(503, $report->statusCode());
        self::assertSame(
            ['status' => 'down', 'checks' => ['database' => 'ko', 'mercure' => 'ko']],
            $report->payload(),
        );
    }
}
