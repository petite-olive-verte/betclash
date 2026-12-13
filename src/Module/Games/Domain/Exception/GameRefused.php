<?php

declare(strict_types=1);

namespace App\Module\Games\Domain\Exception;

use App\Module\Core\Domain\EventStatus;
use App\Module\Games\Contract\ScoringMode;
use App\Module\Games\Domain\GameFormat;

/**
 * Un refus opposé au desk qui touche au catalogue (MVP-23b, #98).
 *
 * Comme `VoteRefused`, ce n'est pas un incident : c'est une règle du catalogue
 * qui s'applique, et le message est fait pour être montré tel quel au
 * commissaire — debout, au milieu du bruit, une heure avant le lancement.
 */
final class GameRefused extends \RuntimeException
{
    /**
     * Le catalogue est l'entrée de l'appariement et la portée des scrutins :
     * une fois la partie lancée, il ne bouge plus sous eux (#98, ADR-017).
     *
     * La garde porte sur « la partie est ouverte », et non sur « elle n'est pas
     * lancée » : une partie `finished` n'est pas lancée non plus, et un appel
     * direct au service y verserait une prime de validation. Le message nomme
     * l'état, parce que « lancée » et « finie » ne se corrigent pas pareil.
     */
    /**
     * L'organisateur a choisi la liste lui-même (#173) : la partie n'a pas de
     * vote du meilleur jeu, donc personne n'amène de jeu, et il n'y a pas de
     * parrain à inscrire.
     */
    public static function noSponsorWithoutVote(): self
    {
        return new self('L\'organisateur choisit la liste de cette partie : un jeu n\'y a pas de parrain.');
    }

    public static function catalogueClosed(EventStatus $status): self
    {
        return new self(EventStatus::Running === $status
            ? 'La partie est lancée : le catalogue ne bouge plus. Les jeux s\'ajoutent et se retirent avant le lancement.'
            : \sprintf('Une partie %s n\'a pas de catalogue à modifier.', $status->label()));
    }

    /**
     * Le samedi, un jeu d'équipe attend : sa fenêtre s'ouvre avec la phase du
     * dimanche, pas avant (#148, ADR-029).
     */
    public static function teamCatalogueNotOpenYet(bool $duels = true): self
    {
        // Sans duels (#298), pas de « dimanche » : la soirée de Noël ouvre
        // ses matchs après les slogans.
        return new self($duels
            ? 'La partie est lancée : le catalogue ne bouge plus. Un jeu d\'équipe s\'ajoute le dimanche, une fois la phase des matchs d\'équipe ouverte.'
            : 'La partie est lancée : le catalogue ne bouge plus. Un jeu d\'équipe s\'ajoute à l\'ouverture des matchs d\'équipe.');
    }

    /** Les Jeux de Noël Lyve se jouent en équipe, sans manches (#298). */
    public static function notAtChristmas(): self
    {
        return new self('Aux Jeux de Noël Lyve, un jeu se joue en équipe, aux points ou au dernier survivant.');
    }

    /**
     * Le dimanche, le catalogue s'ouvre pour les jeux d'équipe et pour eux
     * seuls (ADR-029).
     */
    public static function duelCatalogueClosed(): self
    {
        return new self(\sprintf('La partie est lancée : le catalogue des duels ne bouge plus. Le dimanche, seul un jeu « %s » s\'ajoute ou se retire.', GameFormat::Team->label()));
    }

    /** Le premier tour d'équipes publié ferme la fenêtre du dimanche. */
    public static function teamRoundPublished(): self
    {
        return new self('Un tour d\'équipes est publié : le catalogue ne bouge plus.');
    }

    public static function nameMissing(): self
    {
        return new self('Un jeu a besoin d\'un nom.');
    }

    public static function nameTooLong(int $max): self
    {
        return new self(\sprintf('Le nom d\'un jeu tient en %d caractères.', $max));
    }

    /** Déjà au catalogue : aucun champ n'est réécrit par-dessus (#98). */
    public static function nameApproved(string $name): self
    {
        return new self(\sprintf('« %s » est déjà au catalogue. Rien n\'a été changé.', $name));
    }

    /**
     * Le nom est tenu par un jeu retiré. Le dire, et dire par où le reprendre :
     * l'unicité du nom ferait sinon du retrait un mur.
     */
    public static function nameRetired(string $name): self
    {
        return new self(\sprintf('« %s » a été retiré. Remets-le au catalogue depuis la liste des jeux retirés.', $name));
    }

    /**
     * Ni au catalogue ni retiré : un jeu resté `proposed` ou `rejected` tient
     * le nom. Le commissaire ne le voit dans aucune des deux listes, donc on ne
     * l'y renvoie pas.
     */
    public static function nameHeld(string $name): self
    {
        return new self(\sprintf('Un jeu nommé « %s » existe déjà dans cette partie sans être au catalogue : donne-lui un autre nom.', $name));
    }

    public static function detailMissing(): self
    {
        return new self('Le matériel, les règles et la condition de victoire se remplissent : c\'est ce que le joueur lira sur son téléphone.');
    }

    public static function formatUnknown(): self
    {
        return new self(\sprintf('Le format d\'un jeu est « %s » ou « %s ».', GameFormat::Duel->label(), GameFormat::Team->label()));
    }

    public static function scoringUnknown(): self
    {
        return new self('Un jeu se gagne en manches gagnantes, aux points ou au dernier survivant.');
    }

    public static function scoringNeedsTeams(ScoringMode $scoring, GameFormat $format): self
    {
        return new self(\sprintf('Un jeu en %s se joue en manches gagnantes. « %s » oppose des équipes : choisis le format « %s ».', $format->label(), $scoring->label(), GameFormat::Team->label()));
    }

    public static function durationUnusable(): self
    {
        return new self('La durée d\'une manche est un nombre de minutes, au moins 1.');
    }

    public static function unknownSponsor(): self
    {
        return new self('Ce parrain n\'est plus dans la partie : choisis-en un autre, ou aucun.');
    }

    /**
     * Un joueur n'amène qu'un jeu, 1v1 ou équipe (décision de l'organisateur
     * du 30 septembre 2026). Le message dit lequel, et par où en changer :
     * retirer l'autre libère la place.
     */
    public static function sponsorAlreadyBrings(string $nickname, string $game): self
    {
        return new self(\sprintf('%s apporte déjà « %s » : un joueur n\'amène qu\'un jeu. Retire-le d\'abord, ou choisis un autre parrain.', $nickname, $game));
    }

    /** Un parrain ne se remplace pas : sa prime est versée (#231). */
    public static function alreadySponsored(string $game, string $nickname): self
    {
        return new self(\sprintf('« %s » a déjà son parrain, %s. Rien n\'a été changé.', $game, $nickname));
    }

    /** Associer un joueur sans en choisir un (#231). */
    public static function sponsorMissing(): self
    {
        return new self('Choisis le joueur à qui associer ce jeu.');
    }

    public static function unknownGame(): self
    {
        return new self('Ce jeu n\'est pas au catalogue de cette partie.');
    }

    /** L'organisateur fait la liste (#173) : le téléphone ne propose rien (#191). */
    public static function proposalsClosed(): self
    {
        return new self('L\'organisateur choisit la liste de cette partie : les joueurs ne proposent pas de jeu.');
    }

    /** Un joueur n'amène qu'un jeu (#161) : une proposition en attente ou retenue suffit (#191). */
    public static function alreadyProposed(string $game): self
    {
        return new self(\sprintf('Tu as déjà proposé « %s » : un joueur n\'amène qu\'un jeu.', $game));
    }

    /** Une proposition se tranche une fois : retenue ou refusée, elle ne revient pas en attente. */
    public static function notPending(string $game): self
    {
        return new self(\sprintf('« %s » n\'attend plus de décision.', $game));
    }
}
