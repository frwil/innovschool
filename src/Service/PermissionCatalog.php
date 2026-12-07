<?php

namespace App\Service;

use App\Entity\Role;

/**
 * Source de vérité unique du catalogue des permissions et des ensembles
 * système (rôles profil, rôles legacy, ROLE_ADMIN). Utilisée par le sync,
 * l'UI des rôles et le branchement des contrôleurs.
 */
final class PermissionCatalog
{
    /** @var array<string, array<string, string>> catégorie => [code => libellé FR] */
    public const PERMISSIONS = [
        'users' => [
            'users.view' => 'Voir les comptes utilisateurs',
            'users.create' => 'Créer des comptes utilisateurs',
            'users.edit' => 'Modifier les comptes utilisateurs',
            'users.delete' => 'Supprimer des comptes utilisateurs',
            'users.import' => 'Importer des comptes utilisateurs',
            'users.export' => 'Exporter des comptes utilisateurs',
            'users.reset_password' => 'Réinitialiser les mots de passe',
        ],
        'students' => [
            'students.view' => 'Voir les élèves',
            'students.create' => 'Créer des élèves',
            'students.edit' => 'Modifier les élèves',
            'students.delete' => 'Supprimer des élèves',
        ],
        'teachers' => [
            'teachers.view' => 'Voir les enseignants',
            'teachers.create' => 'Créer des enseignants',
            'teachers.edit' => 'Modifier les enseignants',
            'teachers.delete' => 'Supprimer des enseignants',
        ],
        'roles' => [
            'roles.view' => 'Voir les rôles et leurs permissions',
            'roles.manage' => 'Créer, modifier, supprimer les rôles',
            'roles.assign' => 'Attribuer des rôles aux utilisateurs',
        ],
        'schools' => [
            'schools.view' => 'Voir les établissements',
            'schools.create' => 'Créer un établissement',
            'schools.edit' => 'Modifier un établissement',
            'schools.delete' => 'Supprimer un établissement',
        ],
        'periods' => [
            'periods.view' => 'Voir les périodes scolaires',
            'periods.create' => 'Créer une période scolaire',
            'periods.edit' => 'Modifier une période scolaire',
            'periods.delete' => 'Supprimer une période scolaire',
            'periods.set_default' => 'Définir la période active',
        ],
        'classes' => [
            'classes.view' => 'Voir les classes',
            'classes.create' => 'Créer des classes',
            'classes.edit' => 'Modifier des classes',
            'classes.delete' => 'Supprimer des classes',
            'classes.import' => 'Importer des classes',
            'classes.assign_subjects' => 'Gérer les affectations matières/classes',
        ],
        'study_levels' => [
            'study_levels.view' => 'Voir les niveaux d\'études',
            'study_levels.create' => 'Créer des niveaux d\'études',
            'study_levels.edit' => 'Modifier des niveaux d\'études',
            'study_levels.delete' => 'Supprimer des niveaux d\'études',
        ],
        'subjects' => [
            'subjects.view' => 'Voir les matières',
            'subjects.create' => 'Créer des matières',
            'subjects.edit' => 'Modifier des matières',
            'subjects.delete' => 'Supprimer des matières',
            'subjects.assign' => 'Affecter matières, groupes et enseignants',
        ],
        'evaluations' => [
            'evaluations.view' => 'Voir la configuration et les bordereaux',
            'evaluations.create' => 'Créer évaluations et modules',
            'evaluations.edit' => 'Modifier évaluations et configurations',
            'evaluations.delete' => 'Supprimer évaluations et configurations',
            'evaluations.save' => 'Saisir et modifier les notes',
            'evaluations.cancel' => 'Annuler des saisies',
            'evaluations.templates' => 'Gérer les modèles d\'appréciation et barèmes',
            'evaluations.report_card' => 'Gérer les modèles de bulletins',
        ],
        'evaluation_times' => [
            'evaluation_times.view' => 'Voir les périodes, types et sous-périodes d\'évaluation',
            'evaluation_times.create' => 'Créer des périodes, types et sous-périodes d\'évaluation',
            'evaluation_times.edit' => 'Modifier les périodes et sous-périodes d\'évaluation',
            'evaluation_times.delete' => 'Supprimer des périodes, types et sous-périodes d\'évaluation',
        ],
        'presence' => [
            'presence.view' => 'Voir les présences',
            'presence.save' => 'Pointer et modifier les présences',
            'presence.lock' => 'Verrouiller/déverrouiller les présences',
            'presence.delete' => 'Supprimer des pointages',
        ],
        'discipline' => [
            'discipline.view' => 'Voir la discipline',
            'discipline.save' => 'Enregistrer la discipline',
        ],
        'bulletins' => [
            'bulletins.view' => 'Voir les bulletins',
            'bulletins.generate' => 'Générer les bulletins PDF (en masse)',
        ],
        'timetable' => [
            'timetable.view' => 'Voir les emplois du temps',
            'timetable.manage' => 'Gérer les emplois du temps',
        ],
        'payments' => [
            'payments.view' => 'Voir paiements et modalités',
            'payments.create' => 'Créer modalités et réductions',
            'payments.edit' => 'Modifier modalités et paiements',
            'payments.delete' => 'Supprimer modalités et réductions',
            'payments.save' => 'Encaisser et modifier les paiements',
            'payments.cancel' => 'Annuler paiements et abonnements',
            'payments.validate' => 'Valider/refuser les réductions',
        ],
        'admission' => [
            'admission.view' => 'Voir inscription et admission',
            'admission.create' => 'Enregistrer une inscription',
            'admission.reports' => 'Rapports d\'admission',
            'admission.transfer' => 'Transferts massifs d\'élèves',
            'admission.finance' => 'Rapport financier d\'admission',
        ],
        'registration_card' => [
            'registration_card.view' => 'Voir les cartes scolaires',
            'registration_card.configure' => 'Configurer les cartes scolaires',
            'registration_card.print' => 'Imprimer les cartes scolaires',
            'registration_card.upload' => 'Importer les photos',
            'registration_card.import' => 'Importer les cartes (JSON)',
        ],
        'year_migration' => [
            'year_migration.view' => 'Voir la migration annuelle',
            'year_migration.execute' => 'Exécuter la migration annuelle',
            'year_migration.correct' => 'Corriger une migration',
            'year_migration.cancel' => 'Annuler une migration',
        ],
        'modules' => [
            'modules.manage' => 'Activer/désactiver les modules',
        ],
        'reports' => [
            'reports.view' => 'Voir les rapports généraux',
        ],
        'update' => [
            'update.view' => 'Voir l\'état des mises à jour',
            'system.update' => 'Appliquer une mise à jour du cœur',
        ],
        'licence' => [
            'licence.view' => 'Voir la licence',
            'licence.renew' => 'Renouveler la licence',
            'licence.payments' => 'Paiements de licence',
        ],
    ];

    /** @var array<string, string> */
    public const CATEGORY_LABELS = [
        'users' => 'Comptes utilisateurs',
        'students' => 'Élèves',
        'teachers' => 'Enseignants',
        'roles' => 'Droits d\'accès',
        'schools' => 'Établissements',
        'periods' => 'Périodes scolaires',
        'classes' => 'Classes',
        'study_levels' => 'Niveaux d\'études',
        'subjects' => 'Matières',
        'evaluations' => 'Évaluations',
        'evaluation_times' => 'Périodes, types & sous-périodes d\'évaluation',
        'presence' => 'Présences',
        'discipline' => 'Discipline',
        'bulletins' => 'Bulletins',
        'timetable' => 'Emploi du temps',
        'payments' => 'Paiements',
        'admission' => 'Admissions',
        'registration_card' => 'Cartes scolaires',
        'year_migration' => 'Migration annuelle',
        'modules' => 'Modules',
        'reports' => 'Rapports',
        'update' => 'Mise à jour',
        'licence' => 'Licence',
    ];

    /**
     * Menus dérivés de la sidebar : un menu est effectif si AU MOINS un de ses
     * sous-droits est accordé (règle « retrait de tous les sous-menus ⇒ perte
     * du menu »), et tant que son module (le cas échéant) est actif.
     * Ces noms ne sont PAS des permissions en base : ils sont résolus par le
     * voter à partir des permissions enfants.
     *
     * @var array<string, list<string>>
     */
    public const MENU_CHILDREN = [
        'menu.config' => ['classes.view', 'subjects.view', 'users.view', 'students.view', 'teachers.view', 'study_levels.view'],
        'menu.admission' => ['admission.view', 'admission.reports', 'admission.finance', 'payments.view'],
        'menu.registration_card' => ['registration_card.view', 'registration_card.configure'],
        'menu.timetable' => ['timetable.view'],
        'menu.scolarite' => ['evaluations.view', 'evaluations.save', 'presence.view', 'discipline.view', 'bulletins.view', 'evaluation_times.view'],
        'menu.update' => ['update.view', 'modules.manage'],
    ];

    /** @var array<string, string> menu => module qui le pilote (gel si désactivé) */
    public const MENU_MODULES = [
        'menu.admission' => 'admission',
        'menu.registration_card' => 'registration_card',
        'menu.timetable' => 'timetable',
    ];

    /**
     * Catégories pilotées par les modules (table `module`) : les permissions
     * de ces catégories sont gelées (inertes, non supprimées) quand le module
     * est désactivé.
     */
    public const MODULE_CATEGORIES = ['admission', 'timetable', 'registration_card'];

    /** Rôles profil : hors assignation manuelle, sync écrasant (verrouillés). */
    public const PROFILE_ROLES = [        'ROLE_STUDENT',
        'ROLE_TEACHER',
        'ROLE_TUTOR',
        'ROLE_FATHER',
        'ROLE_MOTHER',
        'ROLE_EMPLOYEE',
        'ROLE_GUEST',
    ];

    /** Rôles fantômes legacy : créés une fois, verrouillés. */
    public const LEGACY_ROLES = [
        'ROLE_VIEW_USER',
        'ROLE_EDIT_USER',
        'ROLE_ADD_USER',
    ];

    /** @var array<string, array{label: string, granted: list<string>, default: list<string>, mandatory: list<string>, dataScope: string}> */
    public const SYSTEM_ROLE_SETS = [
        'ROLE_TEACHER' => [
            'label' => 'Enseignant',
            'granted' => ['evaluations.view', 'evaluations.save', 'presence.view', 'discipline.view', 'bulletins.view', 'timetable.view'],
            'default' => ['evaluations.view', 'evaluations.save', 'presence.view', 'discipline.view', 'bulletins.view', 'timetable.view'],
            // L'EDT concerne directement les enseignants : non retirable.
            'mandatory' => ['timetable.view'],
            'dataScope' => Role::SCOPE_OWN,
        ],
        'ROLE_STUDENT' => [
            'label' => 'Élève',
            'granted' => ['bulletins.view'],
            'default' => ['bulletins.view'],
            'mandatory' => [],
            'dataScope' => Role::SCOPE_NONE,
        ],
        'ROLE_TUTOR' => [
            'label' => 'Tuteur',
            'granted' => ['bulletins.view'],
            'default' => ['bulletins.view'],
            'mandatory' => [],
            'dataScope' => Role::SCOPE_NONE,
        ],
        'ROLE_FATHER' => [
            'label' => 'Père',
            'granted' => ['bulletins.view'],
            'default' => ['bulletins.view'],
            'mandatory' => [],
            'dataScope' => Role::SCOPE_NONE,
        ],
        'ROLE_MOTHER' => [
            'label' => 'Mère',
            'granted' => ['bulletins.view'],
            'default' => ['bulletins.view'],
            'mandatory' => [],
            'dataScope' => Role::SCOPE_NONE,
        ],
        'ROLE_EMPLOYEE' => [
            'label' => 'Employé',
            'granted' => [],
            'default' => [],
            'mandatory' => [],
            'dataScope' => Role::SCOPE_NONE,
        ],
        'ROLE_GUEST' => [
            'label' => 'Invité',
            'granted' => [],
            'default' => [],
            'mandatory' => [],
            'dataScope' => Role::SCOPE_NONE,
        ],
        'ROLE_VIEW_USER' => [
            'label' => 'Consultation des utilisateurs (legacy)',
            'granted' => ['users.view'],
            'default' => ['users.view'],
            'mandatory' => [],
            'dataScope' => Role::SCOPE_NONE,
        ],
        'ROLE_EDIT_USER' => [
            'label' => 'Édition des utilisateurs (legacy)',
            'granted' => ['users.edit'],
            'default' => ['users.edit'],
            'mandatory' => [],
            'dataScope' => Role::SCOPE_NONE,
        ],
        'ROLE_ADD_USER' => [
            'label' => 'Création d\'utilisateurs (legacy)',
            'granted' => ['users.create'],
            'default' => ['users.create'],
            'mandatory' => [],
            'dataScope' => Role::SCOPE_NONE,
        ],
    ];

    /** Permissions exclues du seed ROLE_ADMIN (réservées au superadmin). */
    public const ADMIN_EXCLUDED_PREFIXES = ['schools.', 'periods.', 'year_migration.'];
    public const ADMIN_EXCLUDED = ['modules.manage', 'system.update', 'licence.renew', 'licence.payments'];

    /** @return array<string, array<string, string>> */
    public function getPermissions(): array
    {
        return self::PERMISSIONS;
    }

    /** @return list<string> */
    public function getAllPermissionNames(): array
    {
        $names = [];
        foreach (self::PERMISSIONS as $permissions) {
            foreach ($permissions as $name => $label) {
                $names[] = $name;
            }
        }

        return $names;
    }

    public function getPermissionLabel(string $name): ?string
    {
        foreach (self::PERMISSIONS as $permissions) {
            if (isset($permissions[$name])) {
                return $permissions[$name];
            }
        }

        return null;
    }

    public function getPermissionCategory(string $name): ?string
    {
        foreach (self::PERMISSIONS as $category => $permissions) {
            if (isset($permissions[$name])) {
                return $category;
            }
        }

        return null;
    }

    /** @return array<string, string> */
    public function getCategoryLabels(): array
    {
        return self::CATEGORY_LABELS;
    }

    public function isProfileRole(string $roleName): bool
    {
        return in_array($roleName, self::PROFILE_ROLES, true);
    }

    public function isLegacyRole(string $roleName): bool
    {
        return in_array($roleName, self::LEGACY_ROLES, true);
    }

    /** Rôle verrouillé : matrice en lecture seule (profils + fantômes). */
    public function isLockedRole(string $roleName): bool
    {
        return $this->isProfileRole($roleName) || $this->isLegacyRole($roleName);
    }

    /** Un nom de menu dérivé (résolu par le voter, pas une permission en base). */
    public function isMenuPermission(string $name): bool
    {
        return isset(self::MENU_CHILDREN[$name]);
    }

    /** @return list<string> sous-droits qui rendent le menu effectif */
    public function getMenuChildren(string $menuName): array
    {
        return self::MENU_CHILDREN[$menuName] ?? [];
    }

    /** Module qui pilote le menu (null = menu toujours actif si un enfant l'est). */
    public function getMenuModule(string $menuName): ?string
    {
        return self::MENU_MODULES[$menuName] ?? null;
    }

    /** @return array{label: string, granted: list<string>, default: list<string>, mandatory: list<string>, dataScope: string}|null */
    public function getSystemRoleSet(string $roleName): ?array
    {
        return self::SYSTEM_ROLE_SETS[$roleName] ?? null;
    }

    /** @return list<string> noms du catalogue que ROLE_ADMIN n'obtient pas au seed */
    public function getAdminExcludedNames(): array
    {
        $excluded = self::ADMIN_EXCLUDED;
        foreach ($this->getAllPermissionNames() as $name) {
            foreach (self::ADMIN_EXCLUDED_PREFIXES as $prefix) {
                if (str_starts_with($name, $prefix)) {
                    $excluded[] = $name;
                }
            }
        }

        return $excluded;
    }
}
