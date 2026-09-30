<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Betting\Persistence\LedgerGuard;
use App\Module\Betting\Service\Wallet;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Event\ParticipantJoined;
use App\Module\Core\Service\RestartEvent;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Entity\Duel;
use App\Module\Duels\Service\GenerateRound;
use App\Module\Duels\Service\PublishRound;
use App\Module\Duels\Service\RecordLeg;
use App\Shared\Config\BetclashConfig;
use App\Shared\Config\EventRules;
use App\Shared\Config\InvalidRules;
use App\Tests\Support\ChoosesTheGameOfTheRound;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Une partie joue selon **ses** règles, et non selon `betclash.yaml` (#171) :
 * c'est ce qui permettra à l'assistant de l'organisateur de régler barème et
 * jetons partie par partie.
 */
final class EventRulesTest extends KernelTestCase
{
    use ChoosesTheGameOfTheRound;
    use StartsTheGame;

    private Event $event;

    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        foreach (LedgerGuard::install() as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $this->event = self::getContainer()->get(OlympiadeFixtures::class)->load();
    }

    #[TestDox('Une partie née des fixtures porte les règles de betclash.yaml')]
    public function testAGameBornFromTheFixturesCarriesTheRulesOfTheYaml(): void
    {
        self::assertEquals(
            self::getContainer()->get(BetclashConfig::class)->defaultRules,
            $this->reloaded()->getRules(),
        );
    }

    #[TestDox('Une partie à 50 jetons et 2 manches gagnantes crédite 50 jetons et règle un duel à 2–0 sur son propre barème')]
    public function testAGameWithItsOwnRulesCreditsAndSettlesByThem(): void
    {
        $this->event->changeRules($this->houseRules());
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $alice = $this->player('Alice');
        $this->player('Bob');
        self::assertSame(50, $this->balance($alice));

        self::startTheGame($this->event);
        $duel = $this->theOnlyDuel();
        self::assertSame(2, $duel->getLegsToWin());

        $this->records($duel, $alice);
        $this->records($duel, $alice);

        self::assertSame(DuelStatus::Settled, $duel->getStatus());
        self::assertSame(7, $duel->getPointsA());
        self::assertSame(0, $duel->getPointsB());
        // 50 au départ, et les 12 jetons que ce barème-là verse au vainqueur.
        self::assertSame(62, $this->balance($alice));
    }

    #[TestDox("Les règles d'une partie lancée ne changent plus")]
    public function testTheRulesOfARunningGameDoNotChangeAnymore(): void
    {
        $this->player('Alice');
        $this->player('Bob');
        self::startTheGame($this->event);

        $this->expectException(InvalidRules::class);

        $this->event->changeRules($this->houseRules());
    }

    #[TestDox('Les règles ne changent plus dès qu\'un joueur est entré : il a déjà touché sa cagnotte')]
    public function testTheRulesDoNotChangeOnceAPlayerHasJoined(): void
    {
        $this->player('Alice');

        $this->expectException(InvalidRules::class);

        $this->event->changeRules($this->houseRules());
    }

    #[TestDox('La relance garde les règles de la partie qu\'elle remplace')]
    public function testTheRestartKeepsTheRulesOfTheGameItReplaces(): void
    {
        $this->event->changeRules($this->houseRules());
        $this->player('Alice');
        $this->player('Bob');
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $restart = self::getContainer()->get(RestartEvent::class)($this->event);

        self::assertSame(50, $restart->getRules()->betting->startingTokens);
        self::assertSame(2, $restart->getRules()->duels->legsToWin);
    }

    private function houseRules(): EventRules
    {
        $data = self::getContainer()->get(BetclashConfig::class)->defaultRules->toArray();
        $data['duels']['legs_to_win'] = 2;
        $data['duels']['points'] = ['2-0' => 7, '2-1' => 5, '1-2' => 2, '0-2' => 0];
        $data['betting']['starting_tokens'] = 50;
        $data['betting']['rewards']['duel_won'] = 12;

        return EventRules::fromArray($data);
    }

    private function theOnlyDuel(): Duel
    {
        $preview = self::getContainer()->get(GenerateRound::class)($this->event, self::nextGameId($this->event));
        $duels = self::getContainer()->get(PublishRound::class)($this->event, $preview)->getDuels();
        self::assertCount(1, $duels);

        return $duels[0];
    }

    private function records(Duel $duel, Participant $winner): void
    {
        self::getContainer()->get(RecordLeg::class)($duel, $winner, $winner);
    }

    private function balance(Participant $participant): int
    {
        return self::getContainer()->get(Wallet::class)->balance($participant);
    }

    private function reloaded(): Event
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $event = $entityManager->find(Event::class, $this->event->getId());
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function player(string $nickname): Participant
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $participant = new Participant($this->event, Nickname::fromString($nickname), 'renard', ParticipantRole::Player);
        $entityManager->persist($participant);
        $entityManager->flush();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new ParticipantJoined($participant->getId(), $this->event->getId(), ParticipantRole::Player),
        );

        return $participant;
    }
}
