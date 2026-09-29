<?php

declare(strict_types=1);

namespace App\Module\Betting\Contract;

use App\Module\Core\Entity\Event;

/**
 * Où parier sur un duel, si tant est qu'on le puisse
 * (doc/01-architecture.md §3.4).
 *
 * Trois questions, et trois seulement. L'**adresse** d'un marché, dont la
 * grille du joueur fait un lien ; son **instantané**, que l'écran maître
 * projette — cotes, parts, cagnotte, cinq dernières mises ; et le **compte de
 * ceux qu'une annulation rembourserait**, que le desk annonce avant de fermer
 * une phase. Aucune ne fait sortir une entité de Betting.
 *
 * Chacune se pose deux fois : sur les duels du samedi, sur les matchs du
 * dimanche. Deux méthodes plutôt qu'une élargie à un `SubjectType` — la
 * signature des duels est déjà appelée par trois écrans qui marchent, et la
 * changer les ferait tous relire.
 *
 * Les deux demandes sont groupées, parce que la grille les demande toutes
 * d'un coup : une requête pour vingt duels plutôt que vingt requêtes.
 */
interface MarketLocatorInterface
{
    /**
     * @param list<string> $duelIds les identifiants que Duels donne à ses duels
     *
     * @return array<string, string> identifiant du duel => identifiant de son marché
     */
    public function marketsOfDuels(Event $event, array $duelIds): array;

    /**
     * L'état complet des marchés de ces duels, pour l'écran maître (MVP-18).
     *
     * Un duel sans marché — un duel annulé avant l'ouverture — n'a pas
     * d'entrée : le mur n'affiche
     * alors ni cote, ni barre, ni bandeau, plutôt qu'un zéro qui ressemble à
     * une cote.
     *
     * @param list<string> $duelIds les identifiants que Duels donne à ses duels
     *
     * @return array<string, MarketSnapshot> identifiant du duel => l'état de son marché
     */
    public function snapshotsOfDuels(Event $event, array $duelIds): array;

    /**
     * Combien de ces duels portent un marché qu'une annulation rembourserait
     * (MVP-19).
     *
     * Ni seulement les marchés `open` : un marché `closed` — les paris fermés
     * au coup d'envoi, le duel pas encore réglé — rend lui aussi ses mises.
     * `VoidMarket` ne refuse que le `settled` et le déjà `voided`, et le desk
     * doit annoncer ce qui tombera vraiment, pas moins.
     *
     * Un compte, et non les marchés eux-mêmes : `MarketStatus` reste chez
     * Betting, l'appelant n'a qu'un nombre à afficher.
     *
     * @param list<string> $duelIds les identifiants que Duels donne à ses duels
     */
    public function countRefundableMarketsOfDuels(Event $event, array $duelIds): int;

    /**
     * La même chose pour les matchs d'équipe du dimanche (MVP-21).
     *
     * Une seconde méthode plutôt qu'un `countRefundableMarketsOfDuels()`
     * élargi à un `SubjectType` : la signature existante est déjà appelée par
     * l'écran Direction (MVP-19), et la changer ferait relire un écran qui
     * marche.
     *
     * @param list<string> $teamMatchIds les identifiants que Teams donne à ses matchs
     */
    public function countRefundableMarketsOfTeamMatches(Event $event, array $teamMatchIds): int;

    /**
     * L'adresse des marchés de ces matchs d'équipe (MVP-22).
     *
     * C'est elle que le téléphone du dimanche met derrière « parie » : le
     * public d'un match doit atteindre son marché sans le chercher.
     *
     * @param list<string> $teamMatchIds les identifiants que Teams donne à ses matchs
     *
     * @return array<string, string> identifiant du match => identifiant de son marché
     */
    public function marketsOfTeamMatches(Event $event, array $teamMatchIds): array;

    /**
     * L'état complet des marchés de ces matchs d'équipe, pour l'écran maître
     * (MVP-22). Un match sans marché — annulé avant l'ouverture — n'a pas
     * d'entrée : le mur n'affiche alors ni cote ni bandeau.
     *
     * @param list<string> $teamMatchIds les identifiants que Teams donne à ses matchs
     *
     * @return array<string, MarketSnapshot> identifiant du match => l'état de son marché
     */
    public function snapshotsOfTeamMatches(Event $event, array $teamMatchIds): array;
}
