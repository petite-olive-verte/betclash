<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le commissaire peut forcer le mode d'affichage du mur (#139,
 * doc/02-base-de-donnees.md §4).
 *
 * `core_event.master_theme` s'ajoute, **nullable** : `null` veut dire « le mur
 * suit l'heure de la partie », qui est le cas de loin le plus fréquent et le
 * défaut que la décision du 28 septembre 2026 pose.
 *
 * La colonne vit sur la **partie**, à côté de `master_view`, et pour la même
 * raison : le vidéoprojecteur est un autre navigateur, sans cookie ni
 * participant, et le réglage doit se retrouver après un redémarrage. Le mettre
 * dans la session du desk le perdrait à la première coupure — c'est déjà ce que
 * MVP-18 avait refusé pour la vue.
 *
 * Aucune valeur n'est posée sur les parties existantes : elles passent en
 * automatique, ce qui est ce qu'on veut.
 */
final class Version20260930160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le commissaire force le mode du mur : core_event.master_theme (#139)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE core_event ADD master_theme VARCHAR(8) DEFAULT NULL
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE core_event DROP master_theme
            SQL);
    }
}
