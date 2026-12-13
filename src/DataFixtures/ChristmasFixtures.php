<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Module\Core\Domain\EventMode;
use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\Nickname;
use App\Module\Core\Domain\ParticipantRole;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Service\JoinEvent;
use App\Module\Games\Contract\CatalogueEditorInterface;
use App\Module\Organizer\Domain\ChristmasTitles;
use App\Module\Organizer\Domain\Programme;
use App\Module\Teams\Service\ComposeTeams;
use App\Shared\Config\BetclashConfig;
use Doctrine\ORM\EntityManagerInterface;

/**
 * L'Olympiade de Noël de la formation Lyve-in (#282, épique #275), montée
 * d'un coup pour la répéter avant le jour J. C'est une partie en mode Jeux
 * de Noël Lyve (#298) : ses jeux et ses titres viennent des mêmes sources
 * que ceux de l'assistant.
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

    public function __construct(
        private EntityManagerInterface $entityManager,
        private BetclashConfig $config,
        private JoinEvent $join,
        private ComposeTeams $teams,
        private CatalogueEditorInterface $catalogue,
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
            $this->config->defaultRules->withTitles(ChristmasTitles::KEYS),
            EventMode::ChristmasLyve,
        );
        $event->open();
        $this->entityManager->persist($event);

        // Le programme de l'assistant (#298), sans ses heures : la partie de
        // test se pilote à la main, phase après phase.
        foreach (Programme::christmas($now, $now->modify('+6 hours'))->phases as $index => $plan) {
            $this->entityManager->persist(new Phase($event, $index + 1, $plan->kind, $plan->label));
        }

        $this->entityManager->flush();
        $this->catalogue->takeOverTheChristmasGames($event);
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
