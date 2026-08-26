<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Realtime;

use App\Shared\Realtime\Publish;
use App\Shared\Realtime\Topic;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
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
    private array $published = [];

    private Publish $publish;

    private Uuid $event;

    protected function setUp(): void
    {
        $this->published = [];
        $this->event = Uuid::v7();

        $hub = new MockHub(
            'http://localhost/.well-known/mercure',
            new StaticTokenProvider('jeton-de-publication'),
            function (Update $update): string {
                $this->published[] = $update;

                return 'id-'.\count($this->published);
            },
        );

        $this->publish = new Publish($hub, new Environment(new ArrayLoader([
            'cagnottes.html.twig' => '<turbo-stream action="replace" target="{{ cible }}"><template>{{ montant }}</template></turbo-stream>',
        ])));
    }

    #[TestDox('Le fragment est rendu puis poussé sur le topic')]
    public function testTheFragmentIsRenderedThenPushedOnTheTopic(): void
    {
        $this->publish->stream(Topic::lobby($this->event), 'cagnottes.html.twig', [
            'cible' => 'lobby',
            'montant' => 100,
        ]);

        self::assertCount(1, $this->published);
        self::assertSame([Topic::lobby($this->event)], $this->published[0]->getTopics());
        self::assertSame(
            '<turbo-stream action="replace" target="lobby"><template>100</template></turbo-stream>',
            $this->published[0]->getData(),
        );
    }

    #[TestDox('Un canal public est poussé en clair')]
    public function testAPublicChannelIsPushedInTheClear(): void
    {
        $this->publish->stream(Topic::lobby($this->event), 'cagnottes.html.twig', ['cible' => 'lobby', 'montant' => 0]);

        self::assertFalse($this->published[0]->isPrivate());
    }

    #[TestDox("Le canal d'un participant est poussé en privé")]
    public function testAParticipantsChannelIsPushedPrivately(): void
    {
        $this->publish->stream(
            Topic::participant($this->event, Uuid::v7()),
            'cagnottes.html.twig',
            ['cible' => 'solde', 'montant' => 95],
        );

        self::assertTrue($this->published[0]->isPrivate());
    }
}
