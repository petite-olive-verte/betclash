<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Les équipes du dimanche (MVP-20, doc/02-base-de-donnees.md §5).
 *
 * `team_team` et `team_member`, et rien de plus. Trois écarts au §5, tous
 * assumés dans la spec de l'issue #21 :
 *
 * - `team_member.event_id` : la liste de colonnes du §5 l'omet, mais la
 *   contrainte `UNIQUE (event_id, participant_id)` que ce même §5 réclame
 *   l'exige, et l'invariant 2 du §1 la demande de toute table métier. C'est
 *   elle qui tient « un joueur, une équipe ».
 * - pas de `team_team.color` : rien nulle part ne dit d'où sortirait sa
 *   valeur — ni `TeamsConfig`, ni un token de `assets/styles/` — et
 *   l'artboard « Maître · Draft » ne peint pas quatre couleurs. Une colonne
 *   dont il faudrait inventer le contenu est pire qu'absente.
 * - pas de `team_member.picked_at_round` : c'est le numéro de tour du draft,
 *   et doc/13-tickets.md §1 a coupé le draft en direct.
 *
 * `points`, `wins` et `losses` restent à zéro : MVP-21 (#22) les écrira au
 * règlement des matchs d'équipe. Ils sont posés maintenant parce que leur
 * valeur à la création est connue, et qu'une migration de plus le dimanche
 * coûte plus cher qu'une colonne inerte.
 *
 * `uniq_team_team_seed` garantit que le mur range ses colonnes sans
 * ambiguïté : deux équipes ne partagent pas un rang.
 */
final class Version20260902180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Équipes et membres d\'équipe (MVP-20)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE team_team (
                id UUID NOT NULL,
                event_id UUID NOT NULL,
                captain_id UUID NOT NULL,
                name VARCHAR(60) NOT NULL,
                seed SMALLINT NOT NULL,
                points SMALLINT DEFAULT 0 NOT NULL,
                wins SMALLINT DEFAULT 0 NOT NULL,
                losses SMALLINT DEFAULT 0 NOT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX IDX_1501526471F7E88B ON team_team (event_id)');
        $this->addSql('CREATE INDEX IDX_150152643346729B ON team_team (captain_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_team_team_seed ON team_team (event_id, seed)');

        $this->addSql(<<<'SQL'
            CREATE TABLE team_member (
                id UUID NOT NULL,
                event_id UUID NOT NULL,
                team_id UUID NOT NULL,
                participant_id UUID NOT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('CREATE INDEX IDX_6FFBDA171F7E88B ON team_member (event_id)');
        $this->addSql('CREATE INDEX IDX_6FFBDA1296CD8AE ON team_member (team_id)');
        $this->addSql('CREATE INDEX IDX_6FFBDA19D1C3019 ON team_member (participant_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_team_member_team ON team_member (team_id, participant_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_team_member_participant ON team_member (event_id, participant_id)');

        $this->addSql('ALTER TABLE team_team ADD CONSTRAINT FK_1501526471F7E88B FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_team ADD CONSTRAINT FK_150152643346729B FOREIGN KEY (captain_id) REFERENCES core_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_member ADD CONSTRAINT FK_6FFBDA171F7E88B FOREIGN KEY (event_id) REFERENCES core_event (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_member ADD CONSTRAINT FK_6FFBDA1296CD8AE FOREIGN KEY (team_id) REFERENCES team_team (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE team_member ADD CONSTRAINT FK_6FFBDA19D1C3019 FOREIGN KEY (participant_id) REFERENCES core_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE team_member');
        $this->addSql('DROP TABLE team_team');
    }
}
