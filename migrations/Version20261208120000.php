<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * L'unicité de subject_group.description était globale : deux périodes ne
 * pouvaient pas avoir de groupe portant le même nom. C'est ce qui avait
 * poussé la migration d'année à suffixer les descriptions avec « (année) »,
 * suffixe qui s'affichait dans les bulletins. L'unicité devient scopée
 * (école, période, description) : les descriptions restent propres d'une
 * période à l'autre.
 */
final class Version20261208120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Unicite des groupes de matieres scope ecole+periode+description';
    }

    public function up(Schema $schema): void
    {
        $sm = $this->connection->createSchemaManager();
        $indexes = $sm->listTableIndexes('subject_group');

        if (!isset($indexes['uniq_subject_group_school_period_desc'])) {
            $this->addSql(
                'CREATE UNIQUE INDEX uniq_subject_group_school_period_desc '
                . 'ON subject_group (school_id, period_id, description)'
            );
        }

        if (isset($indexes['UNIQ_7C53851D6DE44026'])) {
            $this->addSql('ALTER TABLE subject_group DROP INDEX UNIQ_7C53851D6DE44026');
        }
    }

    public function down(Schema $schema): void
    {
        $sm = $this->connection->createSchemaManager();
        $indexes = $sm->listTableIndexes('subject_group');

        if (isset($indexes['uniq_subject_group_school_period_desc'])) {
            $this->addSql('ALTER TABLE subject_group DROP INDEX uniq_subject_group_school_period_desc');
        }

        if (!isset($indexes['UNIQ_7C53851D6DE44026'])) {
            $this->addSql('CREATE UNIQUE INDEX UNIQ_7C53851D6DE44026 ON subject_group (description)');
        }
    }
}
