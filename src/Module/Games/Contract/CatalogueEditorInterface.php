<?php

declare(strict_types=1);

namespace App\Module\Games\Contract;

use App\Module\Core\Entity\Event;
use Symfony\Component\Uid\Uuid;

/**
 * Ce que l'assistant de l'organisateur fait du catalogue d'une partie qu'il
 * prépare (#173) : le lire, y ajouter un jeu, en retirer un, y reprendre les
 * jeux de l'Olympiade. Les mêmes règles que le desk s'appliquent : un nom
 * unique, un format, une durée.
 */
interface CatalogueEditorInterface
{
    /**
     * Les jeux retenus, dans l'ordre du catalogue.
     *
     * @return list<CatalogueGame>
     */
    public function games(Event $event): array;

    /**
     * Les formats qu'un jeu peut prendre, valeur => libellé.
     *
     * @return array<string, string>
     */
    public function formats(): array;

    /**
     * @return string|null le refus, écrit pour être montré tel quel ; `null` si le jeu est entré
     */
    public function add(Event $event, GameDraft $draft): ?string;

    public function retire(Event $event, Uuid $gameId): void;

    /**
     * Les modes de score proposés à l'organisateur (#276), libellés.
     *
     * @return array<string, string> valeur => libellé
     */
    public function scorings(): array;

    /**
     * Régler le mode de score et les paris d'un jeu du catalogue (#276).
     *
     * @return ?string le refus, écrit pour être montré tel quel, ou null
     */
    public function configure(Event $event, Uuid $gameId, string $scoring, string $betting): ?string;

    /**
     * Les jeux de l'Olympiade entrent au catalogue. Ceux qui y sont déjà ne
     * bougent pas ; ceux qu'on avait retirés reviennent.
     *
     * @return int le nombre de jeux entrés ou revenus
     */
    public function takeOverTheOlympiadeGames(Event $event): int;

    /**
     * Les jeux de Noël entrent au catalogue, réglés : leur mode de score et
     * leurs paris (#298). Ceux qui y sont déjà ne bougent pas ; ceux qu'on
     * avait retirés reviennent.
     *
     * @return int le nombre de jeux entrés ou revenus
     */
    public function takeOverTheChristmasGames(Event $event): int;
}
