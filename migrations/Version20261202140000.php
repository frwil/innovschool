<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Chaînage des périodes scolaires : school_period.previous_period_id.
 *
 * La colonne était absente des migrations historiques (bases existantes
 * maintenues via doctrine:schema:update) → installation fraîche en échec
 * (1054 Unknown column 'previous_period_id'). La migration est idempotente :
 * si la colonne existe déjà (bases de dev/prod), elle ne fait rien.
 */
final class Version20261202140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'school_period.previous_period_id (chaînage des périodes)';
    }

    public function up(Schema $schema): void
    {
        $has = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.COLUMNS "
            . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'school_period' AND COLUMN_NAME = 'previous_period_id'"
        );
        if ($has > 0) {
            $this->write('previous_period_id déjà présent : rien à faire.');
            return;
        }

        $this->addSql('ALTER TABLE school_period ADD previous_period_id INT DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_38041D02EBF955DF ON school_period (previous_period_id)');
        $this->addSql('ALTER TABLE school_period ADD CONSTRAINT FK_38041D02EBF955DF FOREIGN KEY (previous_period_id) REFERENCES school_period (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE school_period DROP FOREIGN KEY FK_38041D02EBF955DF');
        $this->addSql('DROP INDEX IDX_38041D02EBF955DF ON school_period');
        $this->addSql('ALTER TABLE school_period DROP previous_period_id');
    }
}
