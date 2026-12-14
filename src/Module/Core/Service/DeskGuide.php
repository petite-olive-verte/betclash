<?php

declare(strict_types=1);

namespace App\Module\Core\Service;

use App\Module\Core\Domain\EventStatus;
use App\Module\Core\Domain\Guide;
use App\Module\Core\Domain\GuideStep;
use App\Module\Core\Domain\MasterView;
use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Phase;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Duels\Contract\GridRound;
use App\Module\Duels\Contract\RoundGridReaderInterface;
use App\Module\Duels\Domain\DuelStatus;
use App\Module\Duels\Domain\RoundStatus;
use App\Module\Games\Contract\BestGameBallot;
use App\Module\Games\Contract\BestGameReaderInterface;
use App\Module\Games\Contract\CatalogueEntry;
use App\Module\Games\Contract\CatalogueReaderInterface;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Teams\Contract\SloganBallotBoard;
use App\Module\Teams\Contract\SloganReaderInterface;
use App\Module\Teams\Contract\SloganVoteReaderInterface;
use App\Module\Teams\Contract\TeamReaderInterface;
use App\Module\Teams\Contract\TeamRoundReaderInterface;
use App\Module\Teams\Contract\TeamSlogan;
use App\Module\Titles\Contract\CeremonyReaderInterface;

/**
 * Le guide du desk (#167) : à chaque moment de la partie, ce qu'il faut
 * régler et ce qu'il reste à faire, dans l'ordre, chaque étape menant à la
 * section qui fait le geste.
 *
 * Les étapes sont **cochées d'après l'état réel** de la partie, lu dans les
 * contrats des modules — le catalogue, la grille des tours, les équipes, les
 * bulletins, les titres —, jamais d'après ce que le commissaire a cliqué. Un
 * guide qui se fie à la mémoire du desk mentirait au premier rechargement.
 *
 * C'est Core qui compose, comme pour le mur (`MasterScreen`) : aucun module
 * n'apprend l'existence d'un autre (doc/01-architecture.md §3.4).
 */
final readonly class DeskGuide
{
    public function __construct(
        private ParticipantRepository $participants,
        private CatalogueReaderInterface $catalogue,
        private RoundGridReaderInterface $grid,
        private TeamReaderInterface $teams,
        private TeamRoundReaderInterface $teamRounds,
        private BestGameReaderInterface $bestGame,
        private CeremonyReaderInterface $ceremony,
        private SloganReaderInterface $slogans,
        private SloganVoteReaderInterface $sloganVotes,
    ) {
    }

    public function of(Event $event): Guide
    {
        if (EventStatus::Open === $event->getStatus()) {
            return $this->beforeLaunch($event);
        }

        if (!$event->isRunning()) {
            return new Guide('La partie est finie', [
                new GuideStep('trophy', 'Rien à faire', 'Les titres sont décernés. Merci, commissaire.', 'desk_rankings', null),
            ]);
        }

        $phase = $event->getActivePhase();

        return match ($phase?->getKind()) {
            PhaseKind::Slogans => $this->slogans($event, $phase),
            PhaseKind::Duels => $this->saturday($event, $phase),
            PhaseKind::TeamMatches => $this->sunday($event, $phase),
            PhaseKind::Vote => $this->vote($event, $phase),
            PhaseKind::SloganVote => $this->sloganVote($event, $phase),
            PhaseKind::Ceremony => $this->ceremony($event, $phase),
            default => new Guide($phase?->getLabel() ?? 'Aucune phase active', [
                $this->nextPhase($event, 'Quand la salle est prête.'),
            ]),
        };
    }

    private function beforeLaunch(Event $event): Guide
    {
        $duel = \count($this->catalogue->forDuels($event));
        $team = \count($this->catalogue->forTeams($event));
        $players = \count($this->participants->players($event));
        $duels = $event->playsDuels();
        $vote = $event->votesForBestGame();
        // Une soirée sans duels (les Jeux de Noël Lyve, #298) ne compte que
        // ses jeux d'équipe, et ne parle du vote que s'il y en a un.
        $catalogue = $duels
            ? \sprintf('%d jeu%s 1v1 · %d jeu%s d\'équipe.', $duel, $duel > 1 ? 'x' : '', $team, $team > 1 ? 'x' : '')
            : \sprintf('%d jeu%s d\'équipe.', $team, $team > 1 ? 'x' : '');
        $first = $event->getPhases()->first();

        return new Guide('Avant le lancement', [
            new GuideStep(
                'game',
                'Faire le catalogue',
                $vote ? \sprintf('%s Il en faut au moins %d en tout pour le vote.', $catalogue, ChangePhase::VOTE_MINIMUM) : $catalogue,
                'desk_games',
                // Une partie sans duels (#279, l'Olympiade de Noël) n'a besoin
                // que de jeux d'équipe ; le minimum du vote ne vaut qu'avec lui.
                ($duels ? $duel >= 1 : $team >= 1)
                    && (!$vote || $duel + $team >= ChangePhase::VOTE_MINIMUM),
            ),
            new GuideStep(
                'phone',
                'Mettre le mur sur le lobby',
                'Le code et le QR, en grand, pour que la salle entre.',
                'desk_screen',
                MasterView::Lobby === $event->getMasterView(),
            ),
            new GuideStep(
                'team',
                'Faire entrer les joueurs',
                \sprintf('%d joueur%s dans la partie.', $players, $players > 1 ? 's' : ''),
                'desk_direction',
                $players >= 2,
            ),
            new GuideStep('settings', 'Régler le mode du mur', 'L\'heure de la partie, ou clair ou sombre selon la salle et le vidéoprojecteur.', 'desk_screen', null),
            // Sans lien : le bouton qui lance est dans Direction, juste sous le
            // guide, et c'est lui qui mène à l'écran de validation.
            new GuideStep(
                'play',
                'Lancer la partie',
                $duels || !$first instanceof Phase
                    ? 'Les tours et les paris s\'ouvrent. Le catalogue des duels se fige. Le bouton est dans la carte de phase.'
                    : \sprintf('La première phase s\'ouvre : %s. Le bouton est dans la carte de phase.', $first->getLabel()),
                null,
                false,
            ),
        ]);
    }

    private function saturday(Event $event, Phase $phase): Guide
    {
        $grid = $this->grid->grid($event);
        $latest = $grid[0] ?? null;
        $remaining = \max(0, \count($this->catalogue->forDuels($event)) - \count($grid));
        $playing = $latest instanceof GridRound && RoundStatus::Closed !== $latest->status;
        $finished = $latest instanceof GridRound ? \count(\array_filter(
            $latest->duels,
            static fn ($duel): bool => \in_array($duel->status, [DuelStatus::Settled, DuelStatus::Cancelled], true),
        )) : 0;

        return new Guide($phase->getLabel(), [
            new GuideStep(
                'rounds',
                'Générer et publier le tour',
                \sprintf('Choisis le jeu, relis l\'aperçu, publie. %d jeu%s à jouer.', $remaining, $remaining > 1 ? 'x' : ''),
                'desk',
                $playing || (0 === $remaining && [] !== $grid),
            ),
            new GuideStep(
                'write',
                'Saisir les manches',
                $latest instanceof GridRound
                    ? \sprintf('Tour %d : %d / %d duels réglés.', $latest->number, $finished, \count($latest->duels))
                    : 'Les duels arrivent à la publication du tour.',
                'desk_scoring',
                $latest instanceof GridRound ? RoundStatus::Closed === $latest->status : false,
            ),
            new GuideStep('screen', 'Garder un œil sur le mur', 'Il suit la partie tout seul ; épingle un duel si la salle le réclame.', 'desk_screen', null),
            new GuideStep('dispute', 'Arrêter un duel en litige', 'Seulement si besoin, avec un motif lu par toute la salle.', 'desk_disputes', null),
            $this->nextPhase($event, 0 === $remaining
                ? 'Tous les jeux sont joués : le draft peut commencer.'
                : \sprintf('Quand le dernier tour est fini — encore %d jeu%s au catalogue.', $remaining, $remaining > 1 ? 'x' : '')),
        ]);
    }

    /**
     * La phase des équipes : le draft d'abord, qui en fait partie (ADR-047),
     * puis les tours. Le premier tour publié ferme le draft, et ses étapes
     * quittent le guide.
     */
    private function sunday(Event $event, Phase $phase): Guide
    {
        $published = $this->teamRounds->hasPublishedRound($event);

        $steps = [];

        if (!$published) {
            $formed = [] !== $this->teams->teams($event);
            $unassigned = \count($this->teams->unassigned($event));

            // Le draft ne se tient qu'après des duels, qui donnent les
            // capitaines. Sans duels (#298), les équipes sont déjà nommées :
            // il ne reste qu'à vérifier que personne n'est resté à côté.
            $duels = $event->playsDuels();

            if ($duels) {
                $steps[] = new GuideStep('settings', 'Choisir la taille des équipes', 'Le nombre d\'équipes s\'en déduit des joueurs présents.', 'desk_teams', $formed);
                $steps[] = new GuideStep('team', 'Former les équipes', 'Les capitaines sont proposés depuis le classement des duels.', 'desk_teams', $formed);
            }

            $steps[] = new GuideStep(
                'team',
                $duels ? 'Répartir les joueurs' : 'Vérifier les équipes',
                $formed ? \sprintf('%d joueur%s encore sans équipe.', $unassigned, $unassigned > 1 ? 's' : '') : 'Une fois les équipes formées.',
                'desk_teams',
                $formed && 0 === $unassigned,
            );
            $steps[] = new GuideStep('add', 'Ajouter un jeu d\'équipe', 'Encore possible jusqu\'au premier tour d\'équipes publié.', 'desk_games', null);
        }

        // Les manches ne se nomment que si un jeu d'équipe s'y joue.
        $legs = [] !== \array_filter($this->catalogue->forTeams($event), static fn (CatalogueEntry $game): bool => ScoringMode::Legs === $game->scoring);

        $steps[] = new GuideStep('rounds', 'Générer et publier un tour d\'équipes', 'Un jeu par tour, chaque équipe joue une fois.', 'desk', $published);
        // Le moment des paris, avant chaque match (#294, ADR-063).
        $steps[] = new GuideStep('screen', 'Ouvrir les paris au mur', 'Avant chaque match : le mur appelle à parier, la salle parie sur ses téléphones.', 'desk_matches', null);
        $steps[] = new GuideStep('play', 'Fermer les paris et lancer le match', 'Un seul appui, quand le jeu commence. Un jeu sans paris se lance directement.', 'desk_matches', null);
        $steps[] = new GuideStep(
            'write',
            'Saisir les matchs',
            $legs
                ? 'Le score, ou manche par manche, et le meilleur joueur quand le marché le demande.'
                : 'Le score de chaque équipe, ou le dernier survivant d\'une bataille.',
            'desk_matches',
            null,
        );
        $steps[] = $this->nextPhase($event, 'Quand le dernier match est joué : place à la phase suivante.');

        return new Guide($phase->getLabel(), $steps);
    }

    /** La phase Slogans (#279) : des équipes, puis un slogan par équipe. */
    private function slogans(Event $event, Phase $phase): Guide
    {
        $slogans = $this->slogans->slogans($event);
        $written = \count(\array_filter($slogans, static fn (TeamSlogan $team): bool => $team->written()));
        $unassigned = \count($this->teams->unassigned($event));

        return new Guide($phase->getLabel(), [
            new GuideStep(
                'team',
                'Composer les équipes',
                // Le geste des cartes (#295), puis où l'on en est.
                \sprintf('Nomme chaque équipe, puis touche un joueur et sa carte, ou « Répartir au hasard ». %d équipe%s, %d joueur%s encore sans équipe.', \count($slogans), \count($slogans) > 1 ? 's' : '', $unassigned, $unassigned > 1 ? 's' : ''),
                'desk_teams',
                \count($slogans) >= 2 && 0 === $unassigned,
            ),
            new GuideStep('write', 'Faire écrire les slogans', \sprintf('%d / %d déposés, depuis les téléphones. Le mur coche, sans le texte.', $written, \count($slogans)), 'desk_slogans', [] !== $slogans && $written === \count($slogans)),
            $this->nextPhase($event, 'Les slogans restent modifiables jusqu\'au vote du slogan.'),
        ]);
    }

    /** Le vote du slogan (#280) : le mur, les bulletins, puis la clôture. */
    private function sloganVote(Event $event, Phase $phase): Guide
    {
        $board = $this->sloganVotes->board($event);
        $voters = $board instanceof SloganBallotBoard ? $board->voters : 0;
        $players = $board instanceof SloganBallotBoard ? $board->players : 0;

        return new Guide($phase->getLabel(), [
            new GuideStep('vote', 'Montrer le vote au mur', 'Les slogans en lice et le compteur de bulletins, jamais qui mène.', 'desk_screen', MasterView::SloganVote === $event->getMasterView()),
            new GuideStep('phone', 'Faire voter la salle', \sprintf('%d bulletin%s sur %d. Chacun classe les slogans des autres équipes, 3 · 2 · 1.', $voters, $voters > 1 ? 's' : '', $players), null, null),
            $this->nextPhase($event, 'Fermer le vote le dépouille. Le meilleur slogan reste secret jusqu\'à la cérémonie.'),
        ]);
    }

    private function vote(Event $event, Phase $phase): Guide
    {
        $ballot = $this->bestGame->ballot($event);
        $voters = $ballot instanceof BestGameBallot ? $ballot->voters : 0;

        return new Guide($phase->getLabel(), [
            new GuideStep('vote', 'Montrer le vote au mur', 'Les jeux en lice et le compteur de bulletins, jamais qui mène.', 'desk_screen', MasterView::Vote === $event->getMasterView()),
            new GuideStep('phone', 'Faire voter la salle', \sprintf('%d bulletin%s déposé%s. Chacun classe trois jeux, pas le sien.', $voters, $voters > 1 ? 's' : '', $voters > 1 ? 's' : ''), null, null),
            $this->nextPhase($event, 'Fermer le vote dépouille les bulletins. Le jeu élu reste secret jusqu\'à son titre.'),
        ]);
    }

    private function ceremony(Event $event, Phase $phase): Guide
    {
        $titles = \count($this->ceremony->titles($event));
        $left = $this->ceremony->left($event);

        return new Guide($phase->getLabel(), [
            new GuideStep('screen', 'Mettre la cérémonie au mur', 'Le mur y passe seul à l\'ouverture. À refaire si tu as changé de vue.', 'desk_screen', MasterView::Ceremony === $event->getMasterView()),
            new GuideStep(
                'award',
                'Révéler les titres, un par un',
                \sprintf('%d / %d titres révélés.', $titles - $left, $titles),
                'desk_ceremony',
                $titles > 0 && 0 === $left,
            ),
        ]);
    }

    private function nextPhase(Event $event, string $hint): GuideStep
    {
        $active = $event->getActivePhase();
        $following = $active instanceof Phase ? $event->getPhaseAfter($active) : null;

        return new GuideStep(
            'next',
            $following instanceof Phase ? 'Passer à : '.$following->getLabel() : 'Clore la partie',
            $hint,
            'desk_direction',
            false,
        );
    }
}
