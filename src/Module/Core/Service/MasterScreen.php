<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Betting\Contract\BettorRankingReaderInterface;
use App\Module\Betting\Contract\MarketLocatorInterface;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Entity\Event;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Duels\Contract\GridRound;
use App\Module\Duels\Contract\ProjectedDuelReaderInterface;
use App\Module\Duels\Contract\RankedPlayer;
use App\Module\Duels\Contract\RankingReaderInterface;
use App\Module\Duels\Contract\RoundGridReaderInterface;
use App\Module\Games\Contract\BestGameReaderInterface;
use App\Module\Games\Contract\CreatorRankingReaderInterface;
use App\Module\Teams\Contract\ProjectedTeamMatch;
use App\Module\Teams\Contract\ProjectedTeamMatchReaderInterface;
use App\Module\Teams\Contract\SloganReaderInterface;
use App\Module\Teams\Contract\SloganVoteReaderInterface;
use App\Module\Teams\Contract\TeamReaderInterface;
use App\Module\Teams\Contract\TeamSlogan;
use App\Module\Titles\Contract\CeremonyReaderInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Ce que le mur montre, vue par vue (MVP-18).
 *
 * C'est Core qui compose : les tours, le duel projeté et le classement
 * viennent de contrats de Duels, les marchés d'un contrat de Betting, et
 * aucun des deux modules n'apprend l'existence de l'autre
 * (doc/01-architecture.md §3.4). Le service existe pour que ce montage soit
 * fait **une seule fois** — le contrôleur le rend au chargement, le publieur
 * le repousse par Mercure, et les deux doivent montrer exactement la même
 * chose.
 */
final readonly class MasterScreen
{
    /**
     * Le mur montre les dix premiers : le registre « moment » veut une
     * information lisible à trois mètres (doc/15-maquettes.md §3), et trente
     * lignes ne tiennent pas sur un 1080p à cette taille.
     */
    private const int TOP = 10;

    public function __construct(
        private RoundGridReaderInterface $grid,
        private ProjectedDuelReaderInterface $projected,
        private RankingReaderInterface $rankings,
        private MarketLocatorInterface $markets,
        private TeamReaderInterface $teams,
        private ProjectedTeamMatchReaderInterface $projectedMatches,
        private CeremonyReaderInterface $ceremony,
        private BestGameReaderInterface $bestGame,
        private BettorRankingReaderInterface $bettors,
        private CreatorRankingReaderInterface $creators,
        private ParticipantRepository $participants,
        private UrlGeneratorInterface $urls,
        private SloganReaderInterface $slogans,
        private SloganVoteReaderInterface $sloganVotes,
    ) {
    }

    /**
     * Ce que la vue courante a besoin de savoir.
     *
     * Un seul chemin pour les deux usages : le contrôleur le rend au
     * chargement, le publieur le repousse par Mercure. Deux chemins
     * finiraient par diverger, et le mur resté ouvert n'afficherait plus la
     * même chose que le mur qui recharge.
     *
     * @return array<string, mixed>
     */
    public function body(Event $event): array
    {
        return match ($event->getMasterView()) {
            MasterView::Lobby => $this->lobby($event),
            MasterView::Round => $this->grid($event),
            MasterView::Duel => $this->duel($event),
            MasterView::Ranking => $this->ranking($event),
            MasterView::Draft => $this->draft($event),
            MasterView::Slogans => $this->slogans($event),
            MasterView::TeamMatch => $this->teamMatch($event),
            MasterView::Vote => ['ballot' => $this->bestGame->ballot($event)],
            MasterView::SloganVote => ['board' => $this->sloganVotes->board($event)],
            MasterView::Ceremony => $this->ceremony($event),
        };
    }

    /**
     * Le code, son QR et qui est déjà entré (artboard « Maître · Lobby
     * nominal »).
     *
     * @return array<string, mixed>
     */
    private function lobby(Event $event): array
    {
        $lobby = $this->participants->lobby($event);
        $link = $this->urls->generate(
            'join',
            ['code' => $event->getJoinCode()->value],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );

        return [
            'lobby' => $lobby,
            'total' => \count($lobby),
            // Le QR encode l'URL complète ; l'écran, lui, l'affiche sans son
            // schéma — c'est ce qu'on tape à la main quand on n'a pas scanné.
            'link' => $link,
            'readableLink' => \preg_replace('#^https?://#', '', $link) ?? $link,
        ];
    }

    /**
     * La grille du tour, cartes et cotes (artboard « Maître · Grille du
     * tour »). Le tour le plus récent seul : le mur en montre douze à vingt
     * sans défiler, deux tours n'y tiendraient pas.
     *
     * @return array<string, mixed>
     */
    private function grid(Event $event): array
    {
        $rounds = $this->grid->grid($event);
        $round = $rounds[0] ?? null;
        $duels = $round instanceof GridRound ? $round->duels : [];

        return [
            'round' => $round,
            'duels' => $duels,
            'markets' => $this->markets->snapshotsOfDuels(
                $event,
                \array_map(static fn ($duel): string => $duel->duelId, $duels),
            ),
        ];
    }

    /**
     * Le duel qui prend le mur, son score et son marché (artboard « Maître ·
     * Duel en cours »). Le duel est élu par une règle de domaine, qui respecte
     * l'épingle du desk tant qu'elle désigne un duel projetable.
     *
     * @return array<string, mixed>
     */
    private function duel(Event $event): array
    {
        $duel = $this->projected->projected($event, $event->getMasterFocusDuelId());

        if (null === $duel) {
            return ['duel' => null, 'market' => null, 'ranks' => []];
        }

        $markets = $this->markets->snapshotsOfDuels($event, [$duel->duelId]);

        return [
            'duel' => $duel,
            'market' => $markets[$duel->duelId] ?? null,
            // « 1re · 16 pts » sous chaque avatar : la salle doit voir ce qui
            // se joue pour eux, pas seulement qui joue.
            'ranks' => $this->ranksOf($event),
        ];
    }

    /**
     * Les classements, réduits à ce qui se lit du fond de la salle (artboard
     * « Maître · Classement »). Le mur en montre un à la fois et passe de l'un
     * à l'autre (#235) ; un classement vide n'a pas de pilule.
     *
     * @return array<string, mixed>
     */
    private function ranking(Event $event): array
    {
        $rows = $this->rankings->individual($event);
        // Le classement par équipe, à côté, dès qu'un match du dimanche est
        // réglé : c'est le mur que la salle regarde, et le titre *Équipe
        // championne* en sort (MVP-21). Avant le premier match réglé, Teams
        // rend une liste vide et le mur n'affiche rien de plus.
        $teams = $this->teams->ranking($event);

        return [
            // Sans duels (#298), pas de classement individuel : le mur ouvre
            // sur les équipes.
            'playsDuels' => $event->playsDuels(),
            'rows' => \array_slice($rows, 0, self::TOP),
            'total' => \count($rows),
            'shown' => self::TOP,
            'teams' => \array_slice($teams, 0, self::TOP),
            // Vides tant qu'aucun pari n'est réglé et qu'aucun scrutin n'est
            // dépouillé : leurs lecteurs le disent d'eux-mêmes. Les créateurs
            // se taisent en plus jusqu'au titre Meilleur créateur : leur
            // premier est le parrain du jeu élu (#255).
            'bettors' => \array_slice($this->bettors->bettors($event), 0, self::TOP),
            'creators' => $this->ceremony->withholdsTheBestCreator($event)
                ? []
                : \array_slice($this->creators->creators($event), 0, self::TOP),
        ];
    }

    /**
     * Les équipes du dimanche et le bandeau des restants (artboard « Maître ·
     * Draft »).
     *
     * Il n'y a pas de « au tour de : Alice » : c'est l'indicateur du draft en
     * direct, et il n'a plus d'objet quand le tour de parole se tient à voix
     * haute (doc/13-tickets.md §1).
     *
     * @return array<string, mixed>
     */
    private function draft(Event $event): array
    {
        return [
            'teams' => $this->teams->teams($event),
            'unassigned' => $this->teams->unassigned($event),
        ];
    }

    /**
     * Les équipes et leur slogan déposé (#279) : une coche, jamais le texte,
     * qui reste secret jusqu'au vote.
     *
     * @return array<string, mixed>
     */
    private function slogans(Event $event): array
    {
        return ['slogans' => \array_map(
            static fn (TeamSlogan $team): array => ['name' => $team->name, 'seed' => $team->seed, 'written' => $team->written()],
            $this->slogans->slogans($event),
        )];
    }

    /**
     * Le match d'équipe qui prend le mur, son score et son marché (MVP-22).
     *
     * Le pendant du duel projeté, aux deux différences que le dimanche
     * impose : il n'y a rien à épingler — il ne se joue qu'un match à la fois
     * (doc/12-glossaire.md) — et il n'y a pas de rang sous les avatars, une
     * équipe n'en ayant pas tant qu'aucun match n'est réglé.
     *
     * @return array<string, mixed>
     */
    private function teamMatch(Event $event): array
    {
        // Une bataille (#278) prend la vue des matchs : toutes les équipes,
        // puis le survivant. Elle n'a pas de marché.
        $battle = $this->projectedMatches->battle($event);

        if (null !== $battle) {
            return ['battle' => $battle, 'match' => null, 'market' => null];
        }

        $match = $this->projectedMatches->projected($event);

        if (!$match instanceof ProjectedTeamMatch) {
            return ['battle' => null, 'match' => null, 'market' => null];
        }

        $markets = $this->markets->snapshotsOfTeamMatches($event, [$match->teamMatchId]);

        return [
            'battle' => null,
            'match' => $match,
            'market' => $markets[$match->teamMatchId] ?? null,
        ];
    }

    /**
     * La remise des prix (artboard « Maître · Cérémonie », MVP-24).
     *
     * Le mur montre tout ce qui est déjà décerné, plus le nom de ce qui vient :
     * entre deux révélations, la salle doit savoir ce qu'elle attend
     * (doc/14-design-brief.md §6.5).
     *
     * @return array<string, mixed>
     */
    private function ceremony(Event $event): array
    {
        return [
            'titles' => $this->ceremony->titles($event),
            'past' => $this->ceremony->alreadyAwarded($event),
            'current' => $this->ceremony->current($event),
            'next' => $this->ceremony->next($event),
        ];
    }

    /**
     * Le rang de chacun, par identifiant de participant. Un joueur qui n'a
     * encore réglé aucun duel n'y figure pas, et le mur n'affiche alors rien
     * sous son avatar.
     *
     * @return array<string, RankedPlayer>
     */
    private function ranksOf(Event $event): array
    {
        $ranks = [];

        foreach ($this->rankings->individual($event) as $row) {
            $ranks[$row->participantId] = $row;
        }

        return $ranks;
    }
}
