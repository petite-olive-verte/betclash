<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Realtime;

use App\Shared\Realtime\Publish;
use App\Shared\Realtime\Topic;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Le serveur pousse un fragment HTML rendu une seule fois, jamais de l'état à
 * recalculer côté client (doc/07-temps-reel.md §3).
 */
#[CoversClass(Publish::class)]
final class PublishTest extends TestCase
{
    /**
     * @var list<Update>
     */
    private array $publiees = [];

    private Publish $publish;

    private Uuid $evenement;

    protected function setUp(): void
    {
        $this->publiees = [];
        $this->evenement = Uuid::v7();

        $hub = new MockHub(
            'http://localhost/.well-known/mercure',
            new StaticTokenProvider('jeton-de-publication'),
            function (Update $update): string {
                $this->publiees[] = $update;

                return 'id-'.\count($this->publiees);
            },
        );

        $this->publish = new Publish($hub, new Environment(new ArrayLoader([
            'cagnottes.html.twig' => '<turbo-stream action="replace" target="{{ cible }}"><template>{{ montant }}</template></turbo-stream>',
        ])));
    }

    public function testLeFragmentEstRenduPuisPousseSurLeTopic(): void
    {
        $this->publish->stream(Topic::lobby($this->evenement), 'cagnottes.html.twig', [
            'cible' => 'lobby',
            'montant' => 100,
        ]);

        self::assertCount(1, $this->publiees);
        self::assertSame([Topic::lobby($this->evenement)], $this->publiees[0]->getTopics());
        self::assertSame(
            '<turbo-stream action="replace" target="lobby"><template>100</template></turbo-stream>',
            $this->publiees[0]->getData(),
        );
    }

    public function testUnCanalPublicEstPousseEnClair(): void
    {
        $this->publish->stream(Topic::lobby($this->evenement), 'cagnottes.html.twig', ['cible' => 'lobby', 'montant' => 0]);

        self::assertFalse($this->publiees[0]->isPrivate());
    }

    public function testLeCanalDUnParticipantEstPousseEnPrive(): void
    {
        $this->publish->stream(
            Topic::participant($this->evenement, Uuid::v7()),
            'cagnottes.html.twig',
            ['cible' => 'solde', 'montant' => 95],
        );

        self::assertTrue($this->publiees[0]->isPrivate());
    }
}
