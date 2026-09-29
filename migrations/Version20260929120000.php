<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * On parie sur un duel joker comme sur un duel normal (#135,
 * doc/02-base-de-donnees.md §4).
 *
 * Deux énoncés, et le second n'est pas cosmétique.
 *
 * `duel_duel.joker_side` s'ajoute, **nullable et sans contrainte en base** : un
 * duel ordinaire n'a pas de camp joker, et la valeur — `a` ou `b` — est tenue
 * par l'énumération côté PHP, comme `status` l'est déjà. C'est cette marque, et
 * elle seule, qui décide de qui marque des points.
 *
 * `duel_duel.status = 'joker'` **disparaît** : le duel joker se joue, se saisit
 * et se règle comme un autre, donc son cycle est celui de tout duel et l'état
 * terminal n'a plus d'objet. Les lignes qui le portent passent `cancelled`,
 * avec un motif qui les nomme. Elles ne peuvent pas devenir des duels à deux
 * camps — leur `participant_b_id` est nul, personne n'a jamais tenu ce
 * joker-là — et les laisser telles quelles ferait échouer l'hydratation dès
 * que la valeur quitte l'énumération : Doctrine ne sait pas relire un
 * `status` qui n'existe plus. L'annulation est la seule sortie qui garde la
 * ligne lisible et le tour cohérent.
 *
 * Le `down()` les rend à `joker` **sur ce même motif**, et pas sur l'état : une
 * partie a pu annuler d'autres duels pour de vraies raisons, et les promouvoir
 * en jokers serait pire que le mal. Le motif est donc la seule trace qui
 * distingue les deux, et c'est pour ça qu'il est écrit mot pour mot.
 *
 * Rien n'est touché au livre de comptes : un joker d'hier ne comptait pour
 * rien, il n'a donc reçu ni gain de terrain ni marché, et il n'y a aucune
 * écriture à reprendre (ADR-003).
 */
final class Version20260929120000 extends AbstractMigration
{
    /**
     * Le motif porté par les jokers d'hier, et la clé de leur retour en
     * arrière. Il est lisible par un humain qui tombe dessus dans le desk.
     */
    private const string REASON = 'Duel joker d\'avant #135 : il ne comptait pour rien et n\'avait pas d\'adversaire.';

    public function getDescription(): string
    {
        return 'Le duel joker se parie : joker_side s\'ajoute, l\'état joker disparaît (#135)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE duel_duel ADD joker_side VARCHAR(1) DEFAULT NULL
            SQL);

        // `cancelled_at` est renseigné pour que la ligne ne mente pas : un duel
        // annulé porte l'heure de son annulation, et celle-ci est la seule
        // qu'on puisse honnêtement écrire. `cancel_replay` reste faux — il n'y
        // a rien à rejouer, ce duel n'a jamais eu d'adversaire.
        $this->addSql(<<<'SQL'
            UPDATE duel_duel
               SET status = 'cancelled',
                   cancelled_at = COALESCE(cancelled_at, NOW()),
                   cancel_reason = :motif,
                   cancel_replay = FALSE
             WHERE status = 'joker'
            SQL, ['motif' => self::REASON]);
    }

    public function down(Schema $schema): void
    {
        // Le motif, et non l'état : d'autres duels ont pu être annulés pour de
        // vraies raisons, et les promouvoir en jokers serait pire que le mal.
        $this->addSql(<<<'SQL'
            UPDATE duel_duel
               SET status = 'joker',
                   cancelled_at = NULL,
                   cancel_reason = NULL
             WHERE status = 'cancelled' AND cancel_reason = :motif
            SQL, ['motif' => self::REASON]);

        $this->addSql(<<<'SQL'
            ALTER TABLE duel_duel DROP joker_side
            SQL);
    }
}
