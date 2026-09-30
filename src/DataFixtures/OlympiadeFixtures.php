<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Domain\VoteScope;
use App\Module\Games\Entity\Game;
use App\Shared\Config\BetclashConfig;
use Doctrine\ORM\EntityManagerInterface;

/**
 * L'évènement de référence : l'Olympiade de l'adresse, son programme et son
 * catalogue de huit jeux. C'est le jeu de données de la démo et des tests
 * fonctionnels (doc/02-base-de-donnees.md §11).
 *
 * Le MVP n'a pas d'assistant de création : l'évènement est créé par le code.
 * Les participants, eux, arrivent par le code de partie — pas d'ici.
 */
final readonly class OlympiadeFixtures
{
    /**
     * Le catalogue, tel qu'il est listé dans doc/14-design-brief.md §8.
     *
     * Tous ces jeux se jouent en 1v1. Ceux qui se jouent aussi en équipe ont
     * un jumeau, « <nom> en équipe », posé à côté : un jeu n'a qu'un format
     * depuis #149, donc le même jeu les deux jours fait deux jeux.
     *
     * @var list<array{name: string, material: string, rules: string, win: string, format: GameFormat, alsoInTeam: bool, minutes: int}>
     */
    private const array CATALOGUE = [
        [
            'name' => 'Fléchettes molles',
            'material' => 'Une cible aimantée, six fléchettes molles, une ligne de tir à 2,37 m.',
            'rules' => "Trois fléchettes par joueur, à tour de rôle.\nOn additionne les points de la volée.\nUne fléchette tombée ne compte pas.",
            'win' => 'Le plus grand total sur trois volées.',
            'format' => GameFormat::Duel,
            'alsoInTeam' => true,
            'minutes' => 6,
        ],
        [
            'name' => 'Palet breton',
            'material' => 'Une planche, six palets en laiton, un maître.',
            'rules' => "On lance le maître, puis chacun ses palets.\nLe palet le plus proche du maître marque.\nUn palet hors planche est perdu.",
            'win' => 'Le premier à 12 points.',
            'format' => GameFormat::Duel,
            'alsoInTeam' => true,
            'minutes' => 8,
        ],
        [
            'name' => 'Mölkky',
            'material' => 'Douze quilles numérotées, un lanceur, une zone de 3 m.',
            'rules' => "Une seule quille tombée : on marque son numéro.\nPlusieurs quilles : on marque leur nombre.\nOn relève les quilles là où elles tombent.",
            'win' => 'Exactement 50 points ; au-delà, on retombe à 25.',
            'format' => GameFormat::Duel,
            'alsoInTeam' => true,
            'minutes' => 10,
        ],
        [
            'name' => "Tir à l'élastique",
            'material' => 'Un élastique par joueur, dix gobelets empilés, une ligne à 3 m.',
            'rules' => "Dix tirs par joueur, un gobelet tombé vaut un point.\nOn ne franchit pas la ligne.\nLes gobelets tombés ne sont pas remis.",
            'win' => 'Le plus de gobelets tombés en dix tirs.',
            'format' => GameFormat::Duel,
            'alsoInTeam' => false,
            'minutes' => 5,
        ],
        [
            'name' => 'Curling de table',
            'material' => 'Une table de 2 m, huit palets glissants, une cible tracée.',
            'rules' => "Chacun lance ses quatre palets en alternance.\nSeuls les palets dans la cible comptent.\nUn palet sorti de table est retiré.",
            'win' => 'Le meilleur total après deux tours de lancers.',
            'format' => GameFormat::Duel,
            'alsoInTeam' => true,
            'minutes' => 6,
        ],
        [
            'name' => "Lancer d'anneaux",
            'material' => 'Un support à piquets, six anneaux de corde, une ligne à 2,5 m.',
            'rules' => "Six anneaux par joueur.\nChaque piquet vaut la valeur inscrite à son pied.\nUn anneau qui ressort ne compte pas.",
            'win' => 'Le plus grand total sur six lancers.',
            'format' => GameFormat::Duel,
            'alsoInTeam' => true,
            'minutes' => 5,
        ],
        [
            'name' => 'Chamboule-tout',
            'material' => 'Douze boîtes en pyramide, trois balles lestées, une ligne à 4 m.',
            'rules' => "Trois balles par joueur.\nOn compte les boîtes sorties de la pyramide.\nLa pyramide est remontée entre les joueurs.",
            'win' => 'Le plus de boîtes tombées en trois balles.',
            'format' => GameFormat::Duel,
            'alsoInTeam' => true,
            'minutes' => 5,
        ],
        [
            'name' => 'Puissance 4 géant',
            'material' => 'Une grille géante, vingt-et-un jetons de chaque couleur.',
            'rules' => "On pose un jeton à tour de rôle.\nLe premier joueur est tiré au sort.\nGrille pleine sans alignement : on rejoue.",
            'win' => 'Quatre jetons alignés.',
            'format' => GameFormat::Duel,
            'alsoInTeam' => false,
            'minutes' => 7,
        ],
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private BetclashConfig $config,
    ) {
    }

    /**
     * Le nombre de jeux du catalogue de départ, jumeaux d'équipe compris.
     */
    public static function catalogueSize(): int
    {
        return \count(self::CATALOGUE) + \count(\array_filter(self::CATALOGUE, static fn (array $entry): bool => $entry['alsoInTeam']));
    }

    /**
     * Le nom du jumeau d'équipe d'un jeu 1v1. La migration de #149 écrit le
     * même, pour que les parties d'avant et les nouvelles se lisent pareil.
     */
    public static function teamTwinName(string $name): string
    {
        return $name.' en équipe';
    }

    /**
     * Crée l'évènement, son programme et son catalogue, puis ouvre le lobby.
     *
     * Le slug et le nom sont facultatifs : sans eux, c'est l'édition de
     * `config/betclash.yaml` qui naît, et `betclash:seed` ne change pas. Les
     * passer donne le **même programme et le même catalogue** sous une autre
     * identité — c'est ce dont une partie de test a besoin pour coexister avec
     * l'Olympiade, que `uniq_core_event_slug` protège (MVP-27b, #118).
     */
    public function load(?string $slug = null, ?string $name = null): Event
    {
        $event = new Event(
            $name ?? $this->config->event->name,
            $this->config->event->edition,
            $slug ?? $this->config->event->slug,
            $this->config->event->timezone,
            $this->config->event->startsAt,
            $this->config->event->endsAt,
            JoinCode::random(),
            $this->config->defaultRules,
        );

        // Le MVP n'a pas d'écran de création : l'évènement naît prêt à
        // accueillir, sinon personne ne pourrait rejoindre avant MVP-19.
        $event->open();
        $this->entityManager->persist($event);

        foreach ($this->schedule($event) as $phase) {
            $this->entityManager->persist($phase);
        }

        foreach (self::CATALOGUE as $entry) {
            $formats = $entry['alsoInTeam'] ? [$entry['format'], GameFormat::Team] : [$entry['format']];

            foreach ($formats as $format) {
                $game = new Game(
                    $event,
                    GameFormat::Team === $format && $entry['alsoInTeam'] ? self::teamTwinName($entry['name']) : $entry['name'],
                    $entry['material'],
                    $entry['rules'],
                    $entry['win'],
                    $format,
                    $entry['minutes'],
                );
                // Le catalogue de départ vient de l'organisateur : il est
                // retenu d'office, et sans parrain à créditer.
                $game->approve();
                $this->entityManager->persist($game);
            }
        }

        $this->entityManager->flush();

        return $event;
    }

    /**
     * Le programme de l'édition 2 (doc/03-flow-partie.md §2).
     *
     * @return list<Phase>
     */
    private function schedule(Event $event): array
    {
        $saturday = $this->config->event->startsAt;
        $sunday = $saturday->modify('+1 day');

        return [
            new Phase($event, 1, PhaseKind::Duels, 'Samedi — duels', $saturday),
            new Phase($event, 2, PhaseKind::Draft, 'Samedi soir — draft', $saturday->setTime(19, 30)),
            new Phase($event, 3, PhaseKind::TeamMatches, "Dimanche — matchs d'équipe", $sunday->setTime(10, 0)),
            // Un seul scrutin, sur tout le catalogue : chaque joueur n'amène
            // qu'un jeu, 1v1 ou équipe, et on élit le meilleur de tous juste
            // avant la remise des prix (décision de l'organisateur du
            // 30 septembre 2026).
            new Phase($event, 4, PhaseKind::Vote, 'Dimanche soir — vote du meilleur jeu', $sunday->setTime(17, 0), ['scope' => VoteScope::AllGames->value]),
            new Phase($event, 5, PhaseKind::Ceremony, 'Dimanche soir — remise des prix', $sunday->setTime(18, 0)),
        ];
    }
}
