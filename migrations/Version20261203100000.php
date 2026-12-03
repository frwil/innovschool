<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Soft-delete des utilisateurs : deleted_at (null = actif).
 */
final class Version20261203100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'user.deleted_at (soft-delete des utilisateurs)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user ADD deleted_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user DROP deleted_at');
    }
}
