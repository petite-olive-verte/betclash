<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ce que le desk du commissaire ajoute au schéma (MVP-19).
 *
 * `duel_duel.cancel_replay` : le commissaire dit, en annulant, si le duel est
 * à rejouer. C'est une **intention annoncée à la salle**, pas une mécanique —
 * la paire redevient appariable de toute façon, l'historique ignorant les
 * duels annulés. Elle vit à côté de `cancel_reason`, qui existe déjà, parce
 * que les deux ne se lisent jamais l'une sans l'autre.
 *
 * `core_participant.recovery_nonce` : le jeton du dernier lien de reprise
 * donné par le commissaire, effacé dès qu'il a servi. C'est ce qui rend le
 * lien à **usage unique** — sans lui, une URL signée se rejoue autant de fois
 * qu'on veut pendant ses dix minutes, et un QR se photographie par-dessus une
 * épaule (doc/13-tickets.md §1).
 *
 * `uniq_core_phase_active` : « une seule phase `active` par évènement »
 * (doc/02-base-de-donnees.md, table `core_phase`). L'index manquait tant que
 * personne n'activait de phase ; ce ticket est le premier à le faire, et
 * `ChangePhase` seul ne suffit pas à tenir un invariant de données. Index
 * **partiel** : les phases `pending` et `closed` sont libres d'être aussi
 * nombreuses qu'on veut, une seule `active` à la fois.
 *
 * La valeur par défaut de `cancel_replay` le temps de la migration : les
 * duels déjà annulés en base doivent atterrir quelque part, et « non rejoué »
 * est ce qu'ils sont. Le défaut reste, contrairement à `master_view` : c'est
 * l'état d'un duel qu'on n'a pas annulé, et Doctrine l'écrit lui-même.
 */
final class Version20260902160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Desk commissaire : le rejeu d\'un duel annulé, et le lien de reprise à usage unique';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE duel_duel ADD cancel_replay BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE core_participant ADD recovery_nonce VARCHAR(32) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_core_phase_active ON core_phase (event_id) WHERE (status = \'active\')');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE duel_duel DROP cancel_replay');
        $this->addSql('DROP INDEX uniq_core_phase_active');
        $this->addSql('ALTER TABLE core_participant DROP recovery_nonce');
    }
}
