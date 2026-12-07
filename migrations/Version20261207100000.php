<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tables des chaînes de promotion par école (ClassOccurenceSchoolConfig).
 * Absentes sur la machine distante (base historique sans schema:update) :
 * migration idempotente — ne crée rien si les tables existent déjà.
 */
final class Version20261207100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tables class_occurence_school_config / class_occurence_school_next (chaînes de promotion par école)';
    }

    public function up(Schema $schema): void
    {
        $tables = $this->connection->createSchemaManager()->listTableNames();

        if (in_array('class_occurence_school_config', $tables, true)) {
            return; // déjà en place (machine locale)
        }

        $this->addSql('CREATE TABLE class_occurence_school_config (id INT AUTO_INCREMENT NOT NULL, school_id INT NOT NULL, class_occurence_id INT NOT NULL, is_final_level TINYINT(1) NOT NULL, INDEX IDX_COSC_SCHOOL (school_id), INDEX IDX_COSC_OCCURENCE (class_occurence_id), UNIQUE INDEX uniq_config_school_occurence (school_id, class_occurence_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE class_occurence_school_next (config_id INT NOT NULL, next_class_occurence_id INT NOT NULL, INDEX IDX_COSN_CONFIG (config_id), INDEX IDX_COSN_NEXT (next_class_occurence_id), PRIMARY KEY(config_id, next_class_occurence_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE class_occurence_school_config ADD CONSTRAINT FK_COSC_SCHOOL FOREIGN KEY (school_id) REFERENCES school (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE class_occurence_school_config ADD CONSTRAINT FK_COSC_OCCURENCE FOREIGN KEY (class_occurence_id) REFERENCES class_occurence (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE class_occurence_school_next ADD CONSTRAINT FK_COSN_CONFIG FOREIGN KEY (config_id) REFERENCES class_occurence_school_config (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE class_occurence_school_next ADD CONSTRAINT FK_COSN_NEXT FOREIGN KEY (next_class_occurence_id) REFERENCES class_occurence (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS class_occurence_school_next');
        $this->addSql('DROP TABLE IF EXISTS class_occurence_school_config');
    }
}
