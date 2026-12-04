<?php

namespace App\Security\Voter;

use App\Entity\User;
use App\Repository\PermissionRepository;
use App\Repository\RoleRepository;
use App\Repository\UserPermissionRepository;
use App\Service\ModuleManager;
use App\Service\PermissionCatalog;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Voter « perm » : autorise une action si l'utilisateur porte un rôle qui a
 * la permission (subject = code, ex. users.view). ROLE_SUPER_ADMIN passe
 * systématiquement. Filet anti-lockout : si aucune ligne de rôle n'existe
 * en base (sync pas encore joué, ex. seconde machine) ou si les tables
 * access_* manquent encore (schema:update pas encore joué), ROLE_ADMIN
 * conserve l'accès total (comportement hérité).
 *
 * Règles supplémentaires :
 * - Gel module : une permission de catégorie pilotée par module (admission,
 *   emploi du temps, cartes scolaires) est inerte tant que le module est
 *   désactivé — les droits restent en base, ils reprennent à la réactivation.
 * - Menus dérivés : un nom de menu (menu.config, menu.scolarite…) est accordé
 *   si au moins un de ses sous-droits l'est (retrait de tous les sous-menus ⇒
 *   perte du menu), et tant que son module (le cas échéant) est actif.
 */
class PermissionVoter extends Voter
{
    public const ATTRIBUTE = 'perm';

    /** Cache mémoire par requête : les changements s'appliquent dès la requête suivante. */
    private array $cache = [];

    public function __construct(
        private PermissionRepository $permissionRepository,
        private RoleRepository $roleRepository,
        private UserPermissionRepository $userPermissionRepository,
        private PermissionCatalog $catalog,
        private ModuleManager $moduleManager,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::ATTRIBUTE === $attribute && is_string($subject);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        if (in_array('ROLE_SUPER_ADMIN', $user->getRoles(), true)) {
            return true;
        }

        $key = $user->getId() . '|' . md5(serialize($user->getRoles()));
        if (!isset($this->cache[$key])) {
            $this->cache[$key] = $this->resolvePermissionNames($user);
        }

        $names = $this->cache[$key];

        // Menus dérivés : pas des permissions en base, résolus ici.
        if ($this->catalog->isMenuPermission($subject)) {
            $module = $this->catalog->getMenuModule($subject);
            if ($module !== null && !$this->moduleManager->isEnabled($module)) {
                return false;
            }

            foreach ($this->catalog->getMenuChildren($subject) as $child) {
                if (in_array('*', $names, true) || in_array($child, $names, true)) {
                    return true;
                }
            }

            return false;
        }

        return in_array('*', $names, true) || in_array($subject, $names, true);
    }

    /**
     * Permissions effectives : héritage des rôles + surcharges individuelles
     * (access_user_permission), le tout filtré par le gel des modules.
     *
     * @return list<string>
     */
    private function resolvePermissionNames(User $user): array
    {
        $roleNames = $user->getRoles();
        try {
            // Filet anti-lockout : seed pas encore joué → ROLE_ADMIN garde tout.
            if ($this->roleRepository->count([]) === 0) {
                return in_array('ROLE_ADMIN', $roleNames, true) ? ['*'] : [];
            }

            $names = array_values(array_unique(array_merge(
                $this->permissionRepository->findNamesByRoleNames($roleNames),
                $this->userPermissionRepository->findPermissionNamesByUser((int) $user->getId())
            )));

            // Gel module : les permissions des catégories pilotées par module
            // sont inertes quand le module est désactivé (droits conservés) —
            // y compris les surcharges individuelles.
            return array_values(array_filter(
                $names,
                function (string $name): bool {
                    $category = $this->catalog->getPermissionCategory($name);
                    if ($category === null || !in_array($category, PermissionCatalog::MODULE_CATEGORIES, true)) {
                        return true;
                    }

                    return $this->moduleManager->isEnabled($category);
                }
            ));
        } catch (TableNotFoundException) {
            // Tables access_* absentes (seconde machine avant schema:update) :
            // même filet anti-lockout, l'app reste utilisable jusqu'au sync.
            return in_array('ROLE_ADMIN', $roleNames, true) ? ['*'] : [];
        }
    }
}
