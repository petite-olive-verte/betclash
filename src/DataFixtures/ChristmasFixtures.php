<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Service\JoinEvent;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Entity\Game;
use App\Module\Teams\Service\ComposeTeams;
use App\Module\Titles\Domain\TitleKey;
use App\Shared\Config\BetclashConfig;
use Doctrine\ORM\EntityManagerInterface;

/**
 * L'Olympiade de Noël de la formation Lyve-in (#282, épique #275), montée
 * d'un coup pour la répéter avant le jour J.
 *
 * Elle reprend ce que l'organisateur a décidé : quatre phases (Slogans,
 * Matchs d'équipe, Vote du slogan, Cérémonie), trois jeux d'équipe, quatre
 * équipes nommées de cinq joueurs, et les quatre titres de la soirée dans
 * l'ordre où la cérémonie les révèle.
 *
 * Les joueurs naissent placés dans leur équipe, comme le desk les aurait
 * placés ; leurs slogans, eux, restent à écrire depuis les téléphones.
 */
final readonly class ChristmasFixtures
{
    /**
     * Les équipes et leurs joueurs, dans l'ordre où le desk les crée.
     *
     * @var array<string, list<string>>
     */
    public const array TEAMS = [
        'Les Lutins' => ['Alice', 'Malo', 'Nina', 'Hugo', 'Jade'],
        'Les Rennes' => ['Bob', 'Lou', 'Tom', 'Emma', 'Noé'],
        'Les Étoiles' => ['Zoé', 'Lina', 'Léo', 'Inès', 'Sacha'],
        'Les Sapins' => ['Paul', 'Rose', 'Yanis', 'Mila', 'Théo'],
    ];

    /** Le plus de joueurs qu'une équipe compte : celui de la soirée réelle. */
    public const int PER_TEAM = 5;

    /**
     * Les titres de la soirée, dans l'ordre de la cérémonie (épique #275).
     *
     * @var list<string>
     */
    public const array TITLES = [
        TitleKey::BestSlogan->value,
        TitleKey::BestBettor->value,
        TitleKey::TeamChampion->value,
        TitleKey::WinnerOfWinners->value,
    ];

    /**
     * Les jeux de la soirée, tels que l'organisateur les a décrits.
     *
     * @var list<array{name: string, material: string, rules: string, win: string, minutes: int, scoring: ScoringMode, bets: bool}>
     */
    public const array GAMES = [
        [
            'name' => 'Pong-œuf',
            'material' => 'Des balles, un verre et des boîtes à œufs de 2, 4 et 6',
            'rules' => 'Chaque joueur lance deux balles. Verre 5 points, boîte de 2 : 4 points, boîte de 4 : 2 points, boîte de 6 : 1 point ; une balle directe, sans rebond, compte double.',
            'win' => 'L\'équipe qui marque le plus de points',
            'minutes' => 25,
            'scoring' => ScoringMode::Points,
            'bets' => true,
        ],
        [
            'name' => 'Car-ton palet',
            'material' => 'Des palets et des cartons troués, sur une table haute',
            'rules' => 'Façon curling : chaque joueur fait glisser ses palets dans les trous des cartons, chaque trou vaut ses points.',
            'win' => 'L\'équipe qui marque le plus de points',
            'minutes' => 25,
            'scoring' => ScoringMode::Points,
            'bets' => true,
        ],
        [
            'name' => 'Bataille des ballons',
            'material' => 'Un ballon accroché à la cheville de chacun',
            'rules' => 'Toutes les équipes ensemble, mélangées : chacun crève les ballons des autres en gardant le sien.',
            'win' => 'Le dernier ballon intact fait gagner son équipe',
            'minutes' => 10,
            'scoring' => ScoringMode::LastStanding,
            'bets' => false,
        ],
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private BetclashConfig $config,
        private JoinEvent $join,
        private ComposeTeams $teams,
    ) {
    }

    /**
     * Crée la soirée, datée du jour, ouvre le lobby, puis y fait entrer les
     * joueurs, les premiers de chaque équipe (#292). Chacun revient avec la
     * partie, son équipe et son code de reprise : c'est ainsi que le testeur
     * prend son téléphone.
     *
     * @param int $perTeam les joueurs de chaque équipe, de 1 à 5
     *
     * @return array{event: Event, players: list<array{team: string, participant: Participant, code: string}>}
     */
    public function load(string $slug, string $name, int $perTeam = self::PER_TEAM): array
    {
        if ($perTeam < 1 || $perTeam > self::PER_TEAM) {
            throw new \InvalidArgumentException(\sprintf('Une équipe compte de 1 à %d joueurs.', self::PER_TEAM));
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone($this->config->event->timezone));
        $event = new Event(
            $name,
            $this->config->event->edition,
            $slug,
            $this->config->event->timezone,
            $now,
            $now->modify('+6 hours'),
            JoinCode::random(),
            $this->config->defaultRules->withTitles(self::TITLES),
        );
        $event->open();
        $this->entityManager->persist($event);

        foreach ([
            [PhaseKind::Slogans, 'Slogans'],
            [PhaseKind::TeamMatches, 'Matchs d\'équipe'],
            [PhaseKind::SloganVote, 'Vote du slogan'],
            [PhaseKind::Ceremony, 'Cérémonie'],
        ] as $index => [$kind, $label]) {
            $this->entityManager->persist(new Phase($event, $index + 1, $kind, $label));
        }

        foreach (self::GAMES as $entry) {
            $game = new Game($event, $entry['name'], $entry['material'], $entry['rules'], $entry['win'], GameFormat::Team, $entry['minutes']);
            $game->configure($entry['scoring'], $entry['bets']);
            $game->approve();
            $this->entityManager->persist($game);
        }

        $this->entityManager->flush();
        $players = $this->players($event, $perTeam);

        // Former la deuxième équipe met le mur sur « Les équipes » : la
        // soirée commence pourtant par l'accueil, son QR et son code.
        $event->project(MasterView::Lobby);
        $this->entityManager->flush();

        return ['event' => $event, 'players' => $players];
    }

    /**
     * @return list<array{team: string, participant: Participant, code: string}>
     */
    private function players(Event $event, int $perTeam): array
    {
        $avatars = ['renard', 'panda', 'poulpe', 'lion', 'abeille', 'crabe', 'tortue', 'licorne', 'manchot', 'herisson', 'baleine', 'dinosaure', 'grenouille', 'aigle', 'loup', 'blaireau', 'koala', 'flamant', 'cheval', 'cerf'];
        $players = [];

        foreach (self::TEAMS as $teamName => $nicknames) {
            $team = $this->teams->createNamed($event, $teamName);

            foreach (\array_slice($nicknames, 0, $perTeam) as $nickname) {
                $joined = ($this->join)($event, Nickname::fromString($nickname), (string) \array_shift($avatars), ParticipantRole::Player);
                $this->teams->assign($event, $joined->participant, $team);
                $players[] = ['team' => $teamName, 'participant' => $joined->participant, 'code' => $joined->recoveryCode];
            }
        }

        return $players;
    }
}
