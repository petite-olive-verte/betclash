<?php

declare(strict_types=1);

namespace App\Module\Games\Service;

use App\Module\Core\Domain\PhaseKind;
use App\Module\Core\Entity\Event;
use App\Module\Core\Entity\Participant;
use App\Module\Core\Repository\ParticipantRepository;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Games\Domain\Exception\GameRefused;
use App\Module\Games\Domain\GameFormat;
use App\Module\Games\Domain\GameStatus;
use App\Module\Games\Entity\Game;
use App\Module\Games\Repository\GameRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Inscrire au catalogue un jeu saisi au desk (MVP-23b, #98).
 *
 * Tout est vérifié **avant** de construire quoi que ce soit : ce que Postgres
 * refuserait — un nom vide, trop long, déjà pris — remonterait sinon en erreur
 * technique devant la salle. Les refus sont des `GameRefused`, dont le message
 * est fait pour être montré tel quel.
 *
 * Un seul `flush`, celui d'`ApproveGame` : la ligne n'atteint jamais la base au
 * statut `proposed`, que ni le catalogue ni la liste des retirés ne montrent et
 * dont `uniq_game_game_name` retiendrait pourtant le nom.
 *
 * C'est `ApproveGame` qui porte la garde d'état et qui paie le parrain ; ce
 * service ne la duplique pas pour le plaisir, il la pose la première pour
 * refuser avant d'avoir rien construit.
 */
final readonly class AddGame
{
    /** Ce que porte la colonne `name` (doc/02-base-de-donnees.md §7). */
    public const int NAME_MAX = 60;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private GameRepository $games,
        private ParticipantRepository $participants,
        private ApproveGame $approve,
        private CatalogueWindow $window,
    ) {
    }

    /**
     * Ce que le commissaire vient de taper, brut, et le jeu qui en sort.
     *
     * @param array{name: string, material: string, rules: string, win: string, format: string, duration: string, sponsor: string, scoring?: string, betting?: string} $draft
     */
    public function __invoke(Event $event, array $draft): Game
    {
        $game = $this->build($event, $draft, $this->sponsor($event, $draft['sponsor']));

        ($this->approve)($game);

        return $game;
    }

    /**
     * Le jeu validé et posé, **pas encore retenu** : ce que le desk ajoute
     * puis approuve d'un geste, et ce qu'un joueur propose depuis son
     * téléphone en attendant le desk (#191). Les mêmes règles pour les deux :
     * la fenêtre, le nom libre, les champs remplis, la durée lisible.
     *
     * @param array{name: string, material: string, rules: string, win: string, format: string, duration: string, scoring?: string, betting?: string} $draft
     */
    public function build(Event $event, array $draft, ?Participant $proposedBy): Game
    {
        // La fenêtre dépend du format, et le format vient de la saisie. Un
        // format illisible est jugé comme un jeu de duel : c'est la fenêtre
        // la plus étroite, et le refus de format tombera plus bas.
        $this->window->refuseUnlessOpenFor($event, GameFormat::tryFrom($draft['format']) ?? GameFormat::Duel);

        $name = $draft['name'];

        if ('' === $name) {
            throw GameRefused::nameMissing();
        }

        if (\mb_strlen($name) > self::NAME_MAX) {
            throw GameRefused::nameTooLong(self::NAME_MAX);
        }

        $this->refuseUnlessNameFree($event, $name);

        if ('' === $draft['material'] || '' === $draft['rules'] || '' === $draft['win']) {
            throw GameRefused::detailMissing();
        }

        $format = GameFormat::tryFrom($draft['format']);

        if (!$format instanceof GameFormat) {
            throw GameRefused::formatUnknown();
        }

        $duration = $draft['duration'];

        // `ctype_digit` et non un cast : la commande console se permet de
        // convertir « six » en 0, et un 0 silencieux poserait une manche de
        // zéro minute.
        if (!\ctype_digit($duration) || (int) $duration < 1) {
            throw GameRefused::durationUnusable();
        }

        $game = new Game(
            $event,
            $name,
            $draft['material'],
            $draft['rules'],
            $draft['win'],
            $format,
            (int) $duration,
            $proposedBy,
        );

        // Le mode de score et les paris (#276). Absents, comme quand un joueur
        // propose son jeu : manches gagnantes, avec paris.
        $scoring = ScoringMode::fromChoice($draft['scoring'] ?? '');

        if (!$scoring instanceof ScoringMode) {
            throw GameRefused::scoringUnknown();
        }

        // Aux Jeux de Noël Lyve (#298), ni duel ni manches : l'assistant ne
        // les propose pas, et un envoi fait à la main ne les pose pas non plus.
        if ($event->getMode()->isChristmas() && (GameFormat::Team !== $format || ScoringMode::Legs === $scoring)) {
            throw GameRefused::notAtChristmas();
        }

        $game->configure($scoring, 'no' !== ($draft['betting'] ?? ''));

        $this->entityManager->persist($game);

        return $game;
    }

    public static function playersBringGames(Event $event): bool
    {
        return $event->hasPhase(PhaseKind::Vote);
    }

    /**
     * Le nom est-il libre ? Tous les statuts sont interrogés, pas seulement le
     * catalogue : c'est `uniq_game_game_name` qu'on devance, et elle ignore le
     * statut.
     *
     * Trois refus distincts, parce que trois gestes différents en sortent :
     * rien à faire, remettre depuis la liste des retirés, ou changer de nom.
     */
    private function refuseUnlessNameFree(Event $event, string $name): void
    {
        $taken = $this->games->named($event, $name);

        if (!$taken instanceof Game) {
            return;
        }

        throw match ($taken->getStatus()) {
            GameStatus::Approved => GameRefused::nameApproved($taken->getName()),
            GameStatus::Retired => GameRefused::nameRetired($taken->getName()),
            default => GameRefused::nameHeld($taken->getName()),
        };
    }

    /**
     * Le parrain désigné, ou personne. Il entre comme **proposeur** : c'est
     * `Game::approve()` qui le recopie en parrain (doc/02-base-de-donnees.md
     * §7), et c'est cette recopie qui fait qu'une remise au catalogue lui rend
     * son jeu.
     *
     * Le lobby et non les joueurs : un parrain « porte matériel et règle le
     * jour J » (doc/12-glossaire.md) sans forcément jouer, donc un spectateur
     * peut parrainer. Mais un forfait, non — et c'est plus strict que la
     * commande console, qui ne filtre ni le rôle ni le statut.
     */
    private function sponsor(Event $event, string $id): ?Participant
    {
        if ('' === $id) {
            return null;
        }

        if (!self::playersBringGames($event)) {
            throw GameRefused::noSponsorWithoutVote();
        }

        foreach ($this->participants->lobby($event) as $candidate) {
            if ($candidate->getId()->toRfc4122() !== $id) {
                continue;
            }

            // `ApproveGame` pose la même garde ; la poser ici d'abord, c'est
            // refuser avant d'avoir rien construit.
            $brought = $this->games->broughtBy($event, $candidate);

            if ($brought instanceof Game) {
                throw GameRefused::sponsorAlreadyBrings($candidate->getNickname(), $brought->getName());
            }

            return $candidate;
        }

        // Un parrain introuvable n'est pas une faute de frappe du commissaire :
        // la liste vient de la page. C'est un forfait déclaré entre-temps, ou
        // un identifiant bricolé.
        throw GameRefused::unknownSponsor();
    }
}
