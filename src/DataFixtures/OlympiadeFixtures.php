<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Module\Core\Domain\JoinCode;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Games\Domain\StarterCatalogue;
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
        return \count(StarterCatalogue::games());
    }

    /**
     * Le nom du jumeau d'équipe d'un jeu 1v1. La migration de #149 écrit le
     * même, pour que les parties d'avant et les nouvelles se lisent pareil.
     */
    public static function teamTwinName(string $name): string
    {
        return StarterCatalogue::teamTwinName($name);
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

        $this->addCatalogue($event);

        return $event;
    }

    /**
     * Pose le catalogue de l'Olympiade sur une partie, sans toucher aux jeux
     * qui y portent déjà le même nom. C'est aussi ce que « Reprendre les jeux
     * de l'Olympiade » fait dans l'assistant de l'organisateur (#173).
     *
     * @param list<string> $taken les noms déjà au catalogue de la partie
     *
     * @return int le nombre de jeux ajoutés
     */
    public function addCatalogue(Event $event, array $taken = []): int
    {
        $added = 0;

        foreach (StarterCatalogue::games() as $entry) {
            if (\in_array($entry['name'], $taken, true)) {
                continue;
            }

            $game = new Game($event, $entry['name'], $entry['material'], $entry['rules'], $entry['win'], $entry['format'], $entry['minutes']);
            // Le catalogue de départ vient de l'organisateur : il est
            // retenu d'office, et sans parrain à créditer.
            $game->approve();
            $this->entityManager->persist($game);
            ++$added;
        }

        $this->entityManager->flush();

        return $added;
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
            // Le draft ouvre la phase des équipes le samedi soir, leurs matchs
            // la remplissent le dimanche (ADR-047).
            new Phase($event, 2, PhaseKind::TeamMatches, 'Équipes — draft et matchs', $saturday->setTime(19, 30)),
            // Un seul scrutin, sur tout le catalogue : chaque joueur n'amène
            // qu'un jeu, 1v1 ou équipe, et on élit le meilleur de tous juste
            // avant la remise des prix (décision de l'organisateur du
            // 30 septembre 2026).
            new Phase($event, 3, PhaseKind::Vote, 'Dimanche soir — vote du meilleur jeu', $sunday->setTime(17, 0), ['scope' => VoteScope::AllGames->value]),
            new Phase($event, 4, PhaseKind::Ceremony, 'Dimanche soir — remise des prix', $sunday->setTime(18, 0)),
        ];
    }
}
