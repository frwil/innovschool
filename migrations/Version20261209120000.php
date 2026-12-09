<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Note de passage des bulletins paramétrable :
 * - table school_period_settings (réglage école × année, superadmin) ;
 * - colonne passing_note sur school_class_period (override par classe,
 *   null = hérite du réglage école/année).
 * Idempotente : la machine distante sans table de migrations (schema:update
 * manuel) peut déjà avoir les objets — on ne crée que ce qui manque.
 */
final class Version20261209120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Note de passage des bulletins : reglage ecole/annee + override classe';
    }

    public function up(Schema $schema): void
    {
        $sm = $this->connection->createSchemaManager();

        if (!in_array('school_period_settings', $sm->listTableNames(), true)) {
            $this->addSql('CREATE TABLE school_period_settings (id INT AUTO_INCREMENT NOT NULL, school_id INT NOT NULL, period_id INT NOT NULL, passing_note INT DEFAULT NULL, INDEX IDX_SPS_SCHOOL (school_id), INDEX IDX_SPS_PERIOD (period_id), UNIQUE INDEX uniq_school_period_settings (school_id, period_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
            $this->addSql('ALTER TABLE school_period_settings ADD CONSTRAINT FK_SPS_SCHOOL FOREIGN KEY (school_id) REFERENCES school (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE school_period_settings ADD CONSTRAINT FK_SPS_PERIOD FOREIGN KEY (period_id) REFERENCES school_period (id) ON DELETE CASCADE');
        }

        if (!isset($sm->listTableColumns('school_class_period')['passing_note'])) {
            $this->addSql('ALTER TABLE school_class_period ADD passing_note INT DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        $sm = $this->connection->createSchemaManager();

        if (isset($sm->listTableColumns('school_class_period')['passing_note'])) {
            $this->addSql('ALTER TABLE school_class_period DROP passing_note');
        }

        $this->addSql('DROP TABLE IF EXISTS school_period_settings');
    }
}
