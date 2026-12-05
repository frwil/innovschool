<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * migration_log.steps_state (JSON) : ajouté aux entités sans migration
 * versionnée (bases existantes via doctrine:schema:update) → installations
 * fraîches en échec 500 sur /year-migration. Idempotente.
 */
final class Version20261205120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'migration_log.steps_state (état des étapes de migration annuelle)';
    }

    public function up(Schema $schema): void
    {
        $has = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.COLUMNS "
            . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'migration_log' AND COLUMN_NAME = 'steps_state'"
        );
        if ($has > 0) {
            $this->write('steps_state déjà présent : rien à faire.');
            return;
        }

        $this->addSql('ALTER TABLE migration_log ADD steps_state JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE migration_log DROP steps_state');
    }
}
