<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Données de référence : les modules (admission, registration_card, timetable).
 *
 * Présents sur les machines existantes (seedées manuellement) mais absents des
 * installations fraîches → /admin/modules vide. INSERT IGNORE : idempotent,
 * sans effet sur les machines qui les ont déjà.
 */
final class Version20261202230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Seed des modules de référence (admission, registration_card, timetable)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT IGNORE INTO module (name, enabled) VALUES
            ('admission', 1),
            ('registration_card', 1),
            ('timetable', 1)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM module WHERE name IN ('admission', 'registration_card', 'timetable')");
    }
}
