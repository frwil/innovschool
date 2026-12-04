<?php

namespace App\Repository;

use App\Entity\UserPermission;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class UserPermissionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserPermission::class);
    }

    /** @return list<string> noms des permissions surchargées pour un utilisateur */
    public function findPermissionNamesByUser(int $userId): array
    {
        $rows = $this->createQueryBuilder('up')
            ->select('DISTINCT p.name')
            ->join('up.permission', 'p')
            ->andWhere('up.user = :userId')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getScalarResult();

        return array_map(static fn (array $row): string => (string) reset($row), $rows);
    }

    /** Surcharge existante (permission, utilisateur), null si absente. */
    public function findForUserAndPermissionName(int $userId, string $permissionName): ?UserPermission
    {
        return $this->createQueryBuilder('up')
            ->join('up.permission', 'p')
            ->andWhere('up.user = :userId')
            ->andWhere('p.name = :name')
            ->setParameter('userId', $userId)
            ->setParameter('name', $permissionName)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
