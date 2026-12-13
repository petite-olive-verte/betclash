<?php

declare(strict_types=1);

namespace App\Module\Betting\Domain\Exception;

use App\Module\Betting\Domain\CampCommitment;
use App\Module\Betting\Domain\SubjectType;
use App\Module\Core\Domain\EventStatus;

/**
 * Un refus opposé au parieur, et sa raison en français
 * (doc/06-paris-et-cotes.md §5).
 *
 * Ce n'est pas un incident : c'est une règle du jeu qui s'applique, et le
 * message est fait pour être montré tel quel sur le téléphone. D'où le
 * `RuntimeException` — contrairement aux `InvalidBet` et consorts, qui
 * signalent un code fautif.
 */
final class BetRefused extends \RuntimeException
{
    /**
     * `BettingUnavailable` (doc/06-paris-et-cotes.md §5, MVP-19b, #96). Rien
     * qui touche aux jetons n'existe avant le lancement de la partie
     * (doc/03-flow-partie.md §1).
     *
     * Le message ne vient pas de `Core\Domain\Launch`, qui parle au desk : un
     * parieur ne lance pas la partie, et « lance-la depuis la direction » ne
     * lui dirait rien. Il lit l'attente, pas la consigne.
     *
     * Le nom est celui du tableau du §5, qui écrit « Module actif, évènement
     * `running` ». Seule la seconde moitié est vraie ici : rien dans le MVP ne
     * désactive Betting, et `PlaceBet` ne lit nulle part l'activation des
     * modules. Le nom laisse la place à la première moitié, le jour venu.
     */
    public static function bettingUnavailable(EventStatus $status): self
    {
        return new self(EventStatus::Open === $status
            ? 'Les paris ouvriront avec la partie.'
            : \sprintf('La partie est %s : on ne mise plus.', $status->label()));
    }

    /** Le guichet a fermé : un match d'équipe se dit match, pas duel (#298). */
    public static function marketClosed(SubjectType $subject): self
    {
        return new self(SubjectType::TeamMatch === $subject ? 'Le guichet est fermé : le match a commencé.' : 'Le guichet est fermé : le duel a commencé.');
    }

    public static function invalidStake(int $amount): self
    {
        return new self(\sprintf('Une mise porte sur au moins un jeton, pas %d.', $amount));
    }

    public static function insufficientTokens(int $balance): self
    {
        return new self(\sprintf('Tu n\'as pas assez de jetons : il t\'en reste %d.', $balance));
    }

    public static function stakeCapExceeded(int $remaining): self
    {
        return new self(0 === $remaining
            ? 'Tu as atteint ton plafond sur ce marché.'
            : \sprintf('Ton plafond sur ce marché ne laisse plus que %d jeton%s.', $remaining, $remaining > 1 ? 's' : ''));
    }

    /**
     * `CampAlreadyBacked` (doc/06-paris-et-cotes.md §5, MVP-10b). On parie sur
     * quelqu'un, on ne parie pas sur les deux.
     *
     * Le message est celui que le bulletin affichait déjà avant l'essai : il
     * vient du camp tenu, pas d'ici, pour que l'écran et la garde disent la
     * même chose.
     */
    public static function campAlreadyBacked(CampCommitment $commitment): self
    {
        return new self($commitment->advice());
    }

    public static function ownDuel(): self
    {
        return new self('C\'est ton duel : on ne parie pas dessus, ni pour ni contre.');
    }

    /**
     * `OwnTeamMatch` (doc/06-paris-et-cotes.md §5). Un refus distinct de
     * `ownDuel()`, et pas seulement par politesse : le dimanche, le joueur
     * refusé n'est pas sur le terrain, il est dans l'équipe de ceux qui y
     * sont, et « c'est ton duel » ne lui dirait rien.
     */
    public static function ownTeamMatch(): self
    {
        return new self('C\'est le match de ton équipe : on ne parie pas dessus, ni pour ni contre.');
    }

    public static function participantInactive(): self
    {
        return new self('Tu n\'es plus dans la partie.');
    }

    public static function notYourBet(): self
    {
        return new self('Ce n\'est pas ta mise.');
    }

    public static function betAlreadyLeftThePool(): self
    {
        return new self('Cette mise n\'est plus en jeu.');
    }
}
