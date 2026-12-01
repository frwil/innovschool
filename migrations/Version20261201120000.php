<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Licence d'installation signée :
 *  - payload (JSON canonique signé) + signature Ed25519 sur app_license ;
 *  - last_checked_at : détection de retour arrière de l'horloge hôte au
 *    niveau de l'installation (une seule clé active couvre toute l'app) ;
 *  - school_id devient nullable : la licence active est la ligne
 *    « school IS NULL, enabled = 1 ». Les lignes par école (ancien modèle)
 *    restent en base mais sont ignorées par la vérification.
 *
 * Les installations existantes passent en « licence non signée » → blocage
 * jusqu'à ré-émission (bin/console license:reissue) avec la clé privée.
 */
final class Version20261201120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Licence d\'installation signée : payload, signature, last_checked_at, school_id nullable';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_license ADD payload LONGTEXT DEFAULT NULL, ADD signature VARCHAR(255) DEFAULT NULL, ADD last_checked_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE app_license CHANGE school_id school_id INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_license DROP payload, DROP signature, DROP last_checked_at');
        $this->addSql('ALTER TABLE app_license CHANGE school_id school_id INT NOT NULL');
    }
}
