<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\DataFixtures\OlympiadeFixtures;
use App\Module\Core\Domain\EmailAddress;
use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\User;
use App\Module\Core\Repository\EventRepository;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Games\Domain\Exception\GameRefused;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use App\Module\Games\Service\AddGame;
use App\Tests\Support\StartsTheGame;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Response;

/**
 * L'assistant de création, étapes 1 à 3 (#172) : l'évènement, le format, les
 * points et les jetons, avec le brouillon enregistré à chaque étape.
 */
final class OrganizerSetupTest extends WebTestCase
{
    use StartsTheGame;

    private KernelBrowser $client;

    private User $camille;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        $entityManager = $this->entityManager();
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->camille = $this->account('camille@exemple.fr');
        $this->client->loginUser($this->camille, 'organizer');
    }

    #[TestDox('Le premier « Continuer » crée un brouillon à son organisateur, avec le programme et les règles par défaut')]
    public function testTheFirstContinueCreatesADraftForItsOrganizer(): void
    {
        $this->client->request('GET', '/evenements/nouveau');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.organizer-steps', 'Points & jetons');

        $this->client->submitForm('Continuer', $this->details('Tournoi de Noël'));

        $draft = $this->draftNamed('Tournoi de Noël');
        self::assertResponseRedirects('/evenements/'.$draft->getJoinCode()->value.'/assistant/format');
        self::assertSame(EventStatus::Draft, $draft->getStatus());
        self::assertTrue($draft->isOwnedBy($this->camille));
        self::assertSame('Le jardin de Malo', $draft->getVenue());
        self::assertSame(PhaseKind::Ceremony, \array_reverse($this->kinds($draft))[0]);
        self::assertSame(100, $draft->getRules()->betting->startingTokens);
        self::assertSame(2, $draft->getSetupStep());
    }

    #[TestDox('Un nom manquant se refuse, et la saisie reste')]
    public function testAMissingNameIsRefusedAndTheInputStays(): void
    {
        $this->client->request('GET', '/evenements/nouveau');
        $this->client->submitForm('Continuer', ['venue' => 'Le jardin de Malo'] + $this->details(''));

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.field__error', 'nom');
        self::assertSelectorExists('input[name="venue"][value="Le jardin de Malo"]');
    }

    #[TestDox("Le brouillon d'un autre compte n'existe pas, vu d'ici")]
    public function testAnotherAccountsDraftDoesNotExistFromHere(): void
    {
        $draft = $this->aDraft();
        $this->client->loginUser($this->account('karim@exemple.fr'), 'organizer');

        $this->client->request('GET', $this->step($draft, 'format'));

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    #[TestDox("L'étape 1 se reprend et s'enregistre")]
    public function testStepOneIsResumedAndSaved(): void
    {
        $draft = $this->aDraft();

        $this->client->request('GET', $this->step($draft, 'evenement'));
        self::assertSelectorExists('input[name="name"][value="Tournoi de Noël"]');
        $this->client->submitForm('Continuer', ['name' => 'Tournoi du Nouvel An', 'subtitle' => 'Édition 1']);

        $draft = $this->reloaded($draft);
        self::assertSame('Tournoi du Nouvel An', $draft->getName());
        self::assertSame('Édition 1', $draft->getEdition());
    }

    #[TestDox('Une phase ajoutée se glisse avant la cérémonie, une phase se retire et se déplace')]
    public function testAPhaseIsAddedRemovedAndMoved(): void
    {
        $draft = $this->aDraft();
        $this->client->request('GET', $this->step($draft, 'format'));

        self::assertSelectorNotExists('select[name="add"] option[value="draft"]');
        self::assertSelectorTextContains('.organizer-phase:nth-child(2) .organizer-chips', 'Le draft d\'abord');

        $this->client->submitForm('Retirer « Matchs d\'équipe »');
        $this->client->followRedirect();
        $this->client->submitForm('Ajouter', ['add' => PhaseKind::TeamMatches->value]);
        $this->client->followRedirect();
        $this->client->submitForm('Monter « Matchs d\'équipe » (3)');

        self::assertSame(
            [PhaseKind::Duels, PhaseKind::TeamMatches, PhaseKind::Vote, PhaseKind::Ceremony],
            $this->kinds($this->reloaded($draft)),
        );
        self::assertSelectorNotExists('button:contains("Retirer « Remise des prix »")');
    }

    #[TestDox('Deux manches gagnantes au lieu de trois redonnent un barème à quatre lignes')]
    public function testTwoLegsToWinInsteadOfThreeGiveAFourLineScale(): void
    {
        $draft = $this->aDraft();
        $this->client->request('GET', $this->step($draft, 'format'));

        $this->client->submitForm('Continuer', ['duel_legs_to_win' => '2']);

        self::assertResponseRedirects($this->step($draft, 'points'));
        $rules = $this->reloaded($draft)->getRules();
        self::assertSame(['2-0', '2-1', '1-2', '0-2'], \array_keys($rules->duels->points));

        $this->client->followRedirect();
        self::assertCount(4, $this->client->getCrawler()->filter('input[name^="duel_points"]'));
    }

    #[TestDox("L'étape 3 enregistre le barème, les jetons et le plafond")]
    public function testStepThreeSavesTheScaleTheTokensAndTheCap(): void
    {
        $draft = $this->aDraft();
        $this->client->request('GET', $this->step($draft, 'points'));

        $this->client->submitForm('Continuer', [
            'duel_points[3-0]' => '5',
            'fixed_match_penalty' => '-4',
            'starting_tokens' => '50',
            'duel_won' => '12',
            'max_stake_percent' => '25',
        ]);

        $rules = $this->reloaded($draft)->getRules();
        self::assertSame(5, $rules->duels->pointsFor(3, 0));
        self::assertSame(-4, $rules->duels->fixedMatchPenalty);
        self::assertSame(50, $rules->betting->startingTokens);
        self::assertSame(12, $rules->betting->rewards->duelWon);
        self::assertSame(0.25, $rules->betting->maxStakeRatio);
    }

    #[TestDox("Les libellés et les heures des phases s'enregistrent et se relisent")]
    public function testPhaseLabelsAndTimesAreSavedAndReadBack(): void
    {
        $draft = $this->aDraft();
        $this->client->request('GET', $this->step($draft, 'format'));

        $this->client->submitForm('Continuer', ['phases[0][label]' => 'Samedi, les duels', 'phases[0][starts_at]' => '2026-12-19T09:30']);
        $this->client->request('GET', $this->step($draft, 'format'));

        self::assertSelectorExists('input[name="phases[0][label]"][value="Samedi, les duels"]');
        self::assertSelectorExists('input[name="phases[0][starts_at]"][value="2026-12-19T09:30"]');
    }

    #[TestDox("L'étape 3 relit ce qu'elle a enregistré")]
    public function testStepThreeReadsBackWhatItSaved(): void
    {
        $draft = $this->aDraft();
        $this->client->request('GET', $this->step($draft, 'points'));
        $this->client->submitForm('Continuer', ['starting_tokens' => '80', 'duel_points[3-1]' => '2']);

        $this->client->request('GET', $this->step($draft, 'points'));

        self::assertSelectorExists('input[name="starting_tokens"][value="80"]');
        self::assertSelectorExists('input[name="duel_points[3-1]"][value="2"]');
    }

    #[TestDox('Une ligne de barème vidée se refuse, et rien ne s\'enregistre')]
    public function testAnEmptiedScaleLineIsRefusedAndNothingIsSaved(): void
    {
        $draft = $this->aDraft();
        $this->client->request('GET', $this->step($draft, 'points'));

        $this->client->submitForm('Continuer', ['duel_points[3-2]' => '', 'starting_tokens' => '80']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.organizer-error', '3 – 2');
        self::assertSame(100, $this->reloaded($draft)->getRules()->betting->startingTokens);
    }

    #[TestDox("Une partie ouverte où personne n'est entré se règle encore")]
    public function testAnOpenGameNobodyEnteredCanStillBeSetUp(): void
    {
        $event = self::getContainer()->get(OlympiadeFixtures::class)->load('olympiade-camille', 'Olympiade de Camille');
        $event->giveTo($this->camille);
        $this->entityManager()->flush();

        $this->client->request('GET', $this->step($event, 'points'));

        self::assertResponseIsSuccessful();
    }

    #[TestDox('Une partie où des joueurs sont entrés ne se modifie plus')]
    public function testAGameWithPlayersInsideCannotBeChangedAnymore(): void
    {
        $event = self::getContainer()->get(OlympiadeFixtures::class)->load('olympiade-camille', 'Olympiade de Camille');
        $event->giveTo($this->camille);
        $participant = new Participant($event, Nickname::fromString('Alice'), 'renard', ParticipantRole::Player);
        $event->addParticipant($participant);
        $this->entityManager()->persist($participant);
        $this->entityManager()->flush();

        $this->client->request('GET', $this->step($event, 'points'));
        self::assertResponseRedirects('/evenements/'.$event->getJoinCode()->value);

        $this->client->request('POST', $this->step($event, 'points'), ['starting_tokens' => '1']);
        self::assertResponseRedirects('/evenements/'.$event->getJoinCode()->value);
        self::assertSame(100, $this->reloaded($event)->getRules()->betting->startingTokens);
    }

    #[TestDox('« Reprendre » ramène un brouillon à son étape')]
    public function testResumeBringsADraftBackToItsStep(): void
    {
        $draft = $this->aDraft();

        $this->client->request('GET', '/evenements');

        $card = $this->client->getCrawler()->filter('.organizer-card');
        self::assertStringContainsString('Étape 2 / 6', $card->text());
        self::assertSame($this->step($draft, 'format'), $card->selectLink('Reprendre')->attr('href'));
    }

    #[TestDox("L'étape 4 ajoute un jeu au catalogue d'un brouillon, et le retire")]
    public function testStepFourAddsAGameToADraftsCatalogueAndRetiresIt(): void
    {
        $draft = $this->aDraftAtTheGames();

        $this->client->submitForm('Ajouter ce jeu', [
            'game[name]' => 'Mölkky',
            'game[format]' => 'duel',
            'game[duration]' => '10',
            'game[material]' => 'Douze quilles numérotées',
            'game[rules]' => 'On fait tomber les quilles.',
            'game[win]' => 'Exactement 50 points.',
        ]);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.organizer-games', 'Mölkky');
        self::assertSelectorTextContains('.organizer-games', '~10 min');

        $this->client->submitForm('Retirer « Mölkky »');
        $this->client->followRedirect();

        self::assertSelectorNotExists('.organizer-game');
        self::assertSame(4, $this->reloaded($draft)->getSetupStep());
    }

    #[TestDox("Un jeu d'équipe s'ajoute aux points et sans paris, et la liste le dit")]
    public function testATeamGameIsAddedWithPointsAndWithoutBets(): void
    {
        $draft = $this->aDraftAtTheGames();

        $this->client->submitForm('Ajouter ce jeu', $this->aGame('Pong-œuf', 'team', 'points', 'no'));
        $this->client->followRedirect();

        self::assertSelectorTextContains('.organizer-game', 'Points');
        self::assertSelectorTextContains('.organizer-game', 'Sans paris');

        $game = $this->gameNamed($draft, 'Pong-œuf');
        self::assertSame(ScoringMode::Points, $game->getScoring());
        self::assertFalse($game->opensBets());
    }

    #[TestDox('Sans choix, un jeu se joue en manches gagnantes, avec paris')]
    public function testWithoutAChoiceAGameIsPlayedInLegsWithBets(): void
    {
        $draft = $this->aDraftAtTheGames();

        $form = $this->aGame('Mölkky', 'duel', '', '');
        unset($form['game[scoring]'], $form['game[betting]']);
        $this->client->submitForm('Ajouter ce jeu', $form);
        $this->client->followRedirect();

        $game = $this->gameNamed($draft, 'Mölkky');
        self::assertSame(ScoringMode::Legs, $game->getScoring());
        self::assertTrue($game->opensBets());
    }

    #[TestDox('Un jeu en 1v1 se joue en manches gagnantes : les points sont refusés')]
    public function testADuelGameIsPlayedInLegsOnly(): void
    {
        $draft = $this->aDraftAtTheGames();

        $this->client->submitForm('Ajouter ce jeu', $this->aGame('Mölkky', 'duel', 'points', 'yes'));

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.organizer-error', 'Un jeu en Duel 1v1 se joue en manches gagnantes.');
        self::assertSame([], self::getContainer()->get(GameRepository::class)->catalogue($this->reloaded($draft)));
    }

    #[TestDox("Un jeu au dernier survivant n'ouvre jamais de paris")]
    public function testALastStandingGameNeverOpensBets(): void
    {
        $draft = $this->aDraftAtTheGames();

        $this->client->submitForm('Ajouter ce jeu', $this->aGame('Bataille des ballons', 'team', 'last_standing', 'yes'));
        $this->client->followRedirect();

        $game = $this->gameNamed($draft, 'Bataille des ballons');
        self::assertSame(ScoringMode::LastStanding, $game->getScoring());
        self::assertFalse($game->opensBets());
    }

    #[TestDox('Le mode de score et les paris d\'un jeu se changent depuis la liste')]
    public function testTheScoringAndBetsOfAGameChangeFromTheList(): void
    {
        $draft = $this->aDraftAtTheGames();

        $this->client->submitForm('Ajouter ce jeu', $this->aGame('Car-ton palet', 'team', 'legs', 'yes'));
        $this->client->followRedirect();

        $id = $this->gameNamed($draft, 'Car-ton palet')->getId()->toRfc4122();
        $this->client->submitForm('Continuer', [
            'settings['.$id.'][scoring]' => 'points',
            'settings['.$id.'][betting]' => 'no',
        ]);

        $game = $this->gameNamed($draft, 'Car-ton palet');
        self::assertSame(ScoringMode::Points, $game->getScoring());
        self::assertFalse($game->opensBets());
    }

    #[TestDox('Un jeu en 1v1 de la liste ne propose pas de mode de score : il se joue en manches gagnantes')]
    public function testADuelGameOfTheListOffersNoScoringChoice(): void
    {
        $draft = $this->aDraftAtTheGames();

        $this->client->submitForm('Ajouter ce jeu', $this->aGame('Pierre-feuille', 'duel', 'legs', 'yes'));
        $crawler = $this->client->followRedirect();

        $id = $this->gameNamed($draft, 'Pierre-feuille')->getId()->toRfc4122();
        self::assertCount(0, $crawler->filter('select[name="settings['.$id.'][scoring]"]'));
        self::assertCount(1, $crawler->filter('select[name="settings['.$id.'][betting]"]'));

        $this->client->submitForm('Continuer', ['settings['.$id.'][betting]' => 'no']);

        $game = $this->gameNamed($draft, 'Pierre-feuille');
        self::assertSame(ScoringMode::Legs, $game->getScoring());
        self::assertFalse($game->opensBets());
    }

    #[TestDox('Un jeu mal saisi se refuse, et la saisie reste')]
    public function testAGameEnteredWrongIsRefusedAndTheInputStays(): void
    {
        $this->aDraftAtTheGames();

        $this->client->submitForm('Ajouter ce jeu', ['game[name]' => 'Mölkky', 'game[format]' => 'duel', 'game[duration]' => 'dix']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorExists('input[name="game[name]"][value="Mölkky"]');
    }

    #[TestDox("Les jeux de l'Olympiade se reprennent d'un geste, sans doublon")]
    public function testTheOlympiadeGamesAreTakenOverInOneGestureWithoutDuplicates(): void
    {
        $this->aDraftAtTheGames();

        $this->client->submitForm('Reprendre les jeux de l\'Olympiade');
        $this->client->followRedirect();
        $this->client->submitForm('Reprendre les jeux de l\'Olympiade');
        $this->client->followRedirect();

        self::assertCount(OlympiadeFixtures::catalogueSize(), $this->client->getCrawler()->filter('.organizer-game'));
    }

    #[TestDox('« Je choisis la liste » retire le vote et le titre de créateur ; « les joueurs proposent » les rend')]
    public function testChoosingTheListRemovesTheVoteAndTheCreatorTitleAndBack(): void
    {
        $draft = $this->aDraftAtTheGames();

        $this->client->submitForm('Continuer', ['games_mode' => 'organizer']);

        $draft = $this->reloaded($draft);
        self::assertNotContains(PhaseKind::Vote, $this->kinds($draft));
        self::assertNotContains('best_creator', $draft->getRules()->titles);

        $this->client->request('GET', $this->step($draft, 'jeux'));
        $this->client->submitForm('Continuer', ['games_mode' => 'players']);

        $draft = $this->reloaded($draft);
        self::assertSame(PhaseKind::Vote, $this->kinds($draft)[\count($this->kinds($draft)) - 2]);
        self::assertSame(['duel_champion', 'team_champion', 'best_bettor', 'best_creator', 'absolute_champion'], $draft->getRules()->titles);
    }

    #[TestDox("Quand l'organisateur choisit la liste, un jeu n'a plus de parrain, au desk non plus")]
    public function testWhenTheOrganizerChoosesTheListAGameHasNoSponsorAnymore(): void
    {
        $draft = $this->aDraftAtTheGames();
        $this->client->submitForm('Continuer', ['games_mode' => 'organizer']);
        $draft = $this->reloaded($draft);
        $alice = new Participant($draft, Nickname::fromString('Alice'), 'renard', ParticipantRole::Player);
        $draft->addParticipant($alice);
        $this->entityManager()->persist($alice);
        $this->entityManager()->flush();

        $this->expectException(GameRefused::class);
        $this->expectExceptionMessage('pas de parrain');

        self::getContainer()->get(AddGame::class)($draft, [
            'name' => 'Mölkky', 'material' => 'Des quilles', 'rules' => 'On vise.', 'win' => '50 points',
            'format' => 'duel', 'duration' => '10', 'sponsor' => $alice->getId()->toRfc4122(),
        ]);
    }

    #[TestDox("Un jeu de l'Olympiade retiré revient quand on reprend les jeux de l'Olympiade")]
    public function testARetiredOlympiadeGameComesBackWhenTheOlympiadeGamesAreTakenOver(): void
    {
        $this->aDraftAtTheGames();
        $this->client->submitForm('Reprendre les jeux de l\'Olympiade');
        $this->client->followRedirect();
        $this->client->submitForm('Retirer « Mölkky »');
        $this->client->followRedirect();
        self::assertCount(OlympiadeFixtures::catalogueSize() - 1, $this->client->getCrawler()->filter('.organizer-game'));

        $this->client->submitForm('Reprendre les jeux de l\'Olympiade');
        $this->client->followRedirect();

        self::assertCount(OlympiadeFixtures::catalogueSize(), $this->client->getCrawler()->filter('.organizer-game'));
    }

    #[TestDox('À l\'étape des points, l\'organisateur choisit les titres de la cérémonie et leur ordre')]
    public function testTheOrganizerChoosesTheCeremonyTitlesAndTheirOrder(): void
    {
        $draft = $this->aDraft();
        $crawler = $this->client->request('GET', $this->step($draft, 'points'));
        self::assertSelectorTextContains('#ceremony-titles', 'Meilleur slogan');

        $form = $crawler->selectButton('Continuer')->form();

        foreach (['duel_champion', 'best_creator', 'absolute_champion', 'best_bettor', 'team_champion'] as $key) {
            $this->box($form, $key)->untick();
            $form['titles['.$key.'][order]'] = '';
        }

        // L'ordre de l'Olympiade de Noël.
        foreach (['best_slogan' => '1', 'best_bettor' => '2', 'team_champion' => '3', 'winner_of_winners' => '4'] as $key => $order) {
            $this->box($form, $key)->tick();
            $form['titles['.$key.'][order]'] = $order;
        }

        $this->client->submit($form);

        self::assertResponseRedirects($this->step($draft, 'jeux'));
        self::assertSame(['best_slogan', 'best_bettor', 'team_champion', 'winner_of_winners'], $this->reloaded($draft)->getRules()->titles);
    }

    #[TestDox('Deux titres au même rang se refusent, et les titres restent ceux d\'avant')]
    public function testTwoTitlesWithTheSameRankAreRefused(): void
    {
        $draft = $this->aDraft();
        $before = $this->reloaded($draft)->getRules()->titles;
        $form = $this->client->request('GET', $this->step($draft, 'points'))->selectButton('Continuer')->form();

        $this->box($form, 'best_slogan')->tick();
        $form['titles[best_slogan][order]'] = '1';
        $this->box($form, 'best_bettor')->tick();
        $form['titles[best_bettor][order]'] = '1';

        $crawler = $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Deux titres ont le rang 1');
        // La saisie revient telle quelle : l'organisateur corrige un rang.
        self::assertCount(1, $crawler->filter('input[name="titles[best_slogan][on]"][checked]'));
        self::assertSame('1', $crawler->filter('input[name="titles[best_slogan][order]"]')->attr('value'));
        self::assertSame($before, $this->reloaded($draft)->getRules()->titles);
    }

    /** La case d'un titre, à l'étape des points. */
    private function box(Form $form, string $title): ChoiceFormField
    {
        $box = $form['titles['.$title.'][on]'];
        self::assertInstanceOf(ChoiceFormField::class, $box);

        return $box;
    }

    /**
     * Un jeu complet, tel que l'organisateur le tape.
     *
     * @return array<string, string>
     */
    private function aGame(string $name, string $format, string $scoring, string $betting): array
    {
        return [
            'game[name]' => $name,
            'game[format]' => $format,
            'game[scoring]' => $scoring,
            'game[betting]' => $betting,
            'game[duration]' => '10',
            'game[material]' => 'Des balles et des verres',
            'game[rules]' => 'On lance.',
            'game[win]' => 'Le plus de points.',
        ];
    }

    private function gameNamed(Event $event, string $name): Game
    {
        $this->entityManager()->clear();
        $game = self::getContainer()->get(GameRepository::class)->named($this->reloaded($event), $name);
        self::assertInstanceOf(Game::class, $game);

        return $game;
    }

    private function aDraftAtTheGames(): Event
    {
        $draft = $this->aDraft();
        $this->client->request('GET', $this->step($draft, 'format'));
        $this->client->submitForm('Continuer');
        $this->client->followRedirect();
        $this->client->submitForm('Continuer');
        self::assertResponseRedirects($this->step($draft, 'jeux'));
        $this->client->followRedirect();

        return $draft;
    }

    private function aDraft(): Event
    {
        $this->client->request('GET', '/evenements/nouveau');
        $this->client->submitForm('Continuer', $this->details('Tournoi de Noël'));

        return $this->draftNamed('Tournoi de Noël');
    }

    /**
     * @return array<string, string>
     */
    private function details(string $name): array
    {
        return [
            'name' => $name,
            'subtitle' => '',
            'starts_at' => '2026-12-19T10:00',
            'ends_at' => '2026-12-20T19:00',
            'venue' => 'Le jardin de Malo',
        ];
    }

    private function step(Event $event, string $slug): string
    {
        return '/evenements/'.$event->getJoinCode()->value.'/assistant/'.$slug;
    }

    /**
     * @return list<PhaseKind>
     */
    private function kinds(Event $event): array
    {
        return \array_values(\array_map(static fn ($phase): PhaseKind => $phase->getKind(), $event->getPhases()->toArray()));
    }

    private function draftNamed(string $name): Event
    {
        $this->entityManager()->clear();
        $event = self::getContainer()->get(EventRepository::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Event::class, $event);

        return $event;
    }

    private function reloaded(Event $event): Event
    {
        $this->entityManager()->clear();
        $reloaded = self::getContainer()->get(EventRepository::class)->find($event->getId());
        self::assertInstanceOf(Event::class, $reloaded);

        return $reloaded;
    }

    private function account(string $address): User
    {
        $user = new User(EmailAddress::fromString($address));
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();

        return $user;
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
