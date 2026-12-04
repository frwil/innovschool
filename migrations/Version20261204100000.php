<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Surcharges de droits par utilisateur (en PLUS de l'héritage des rôles).
 */
final class Version20261204100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'access_user_permission : surcharges de droits par utilisateur';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE access_user_permission (
            id INT AUTO_INCREMENT NOT NULL,
            user_id INT NOT NULL,
            permission_id INT NOT NULL,
            created_at DATETIME NOT NULL,
            INDEX IDX_2C4A3B7FA76ED395 (user_id),
            INDEX IDX_2C4A3B7FFED90CCA (permission_id),
            UNIQUE INDEX UNIQ_2C4A3B7FA76ED395FED90CCA (user_id, permission_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE access_user_permission ADD CONSTRAINT FK_2C4A3B7FA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE access_user_permission ADD CONSTRAINT FK_2C4A3B7FFED90CCA FOREIGN KEY (permission_id) REFERENCES access_permission (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE access_user_permission');
    }
}
