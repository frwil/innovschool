<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Nettoie les descriptions de groupes de matières polluées par l'ancienne
 * migration d'année : elle ajoutait « (2026/2027) » etc. à la description
 * alors que la période est déjà un champ du groupe. Le suffixe s'affichait
 * dans les bulletins. On ne retire le suffixe que s'il correspond exactement
 * au nom de la période liée au groupe.
 */
final class Version20261208100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Retire le suffixe (annee) des descriptions de groupes de matieres clonés';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            "UPDATE subject_group sg
             INNER JOIN school_period sp ON sp.id = sg.period_id
             SET sg.description = TRIM(REPLACE(sg.description, CONCAT(' (', sp.name, ')'), ''))
             WHERE sg.description IS NOT NULL
               AND sg.description LIKE CONCAT('% (', sp.name, ')')"
        );
    }

    public function down(Schema $schema): void
    {
        // Données : pas de retour arrière possible (les descriptions d'origine
        // peuvent être restituées via le formulaire de l'application).
    }
}
