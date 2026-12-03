<?php

namespace App\Repository;

use App\Entity\School;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

/**
 * @extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Used to upgrade (rehash) the user's password automatically over time.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->flush();
    }

    public function findByRole(string $role): array
    {
        return $this->createQueryBuilder('u')
            ->andWhere('u.roles LIKE :role')
            ->setParameter('role', '%' . $role . '%')
            ->andWhere('u.deletedAt IS NULL')
            ->getQuery()
            ->getResult();
    }

    public function findByRoleAndSchool(string $role, School $school): array
    {
        return $this->createQueryBuilder('u')
            ->andWhere('u.roles LIKE :role')
            ->setParameter('role', '%' . $role . '%')
            ->andWhere('u.school = :school')
            ->setParameter('school', $school)
            ->andWhere('u.deletedAt IS NULL')
            ->getQuery()
            ->getResult();
    }

    public function findByRoleAndSchoolAnsPhone(string $role, School $school, string $phone): ?User
    {
        return $this->createQueryBuilder('u')
            ->andWhere('u.roles LIKE :role')
            ->setParameter('role', '%' . $role . '%')
            ->andWhere('u.school = :school')
            ->setParameter('school', $school)
            ->andWhere('u.phone = :phone')
            ->setParameter('phone', $phone)
            ->andWhere('u.deletedAt IS NULL')
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** Utilisateurs actifs (soft-delete exclu). */
    public function findActive(): array
    {
        return $this->findBy(['deletedAt' => null]);
    }

    /** Utilisateurs supprimés (corbeille, superadmin uniquement). */
    public function findDeleted(): array
    {
        return $this->createQueryBuilder('u')
            ->andWhere('u.deletedAt IS NOT NULL')
            ->getQuery()
            ->getResult();
    }

    //    /**
    //     * @return User[] Returns an array of User objects
    //     */
    //    public function findByExampleField($value): array
    //    {
    //        return $this->createQueryBuilder('u')
    //            ->andWhere('u.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->orderBy('u.id', 'ASC')
    //            ->setMaxResults(10)
    //            ->getQuery()
    //            ->getResult()
    //        ;
    //    }

    //    public function findOneBySomeField($value): ?User
    //    {
    //        return $this->createQueryBuilder('u')
    //            ->andWhere('u.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->getQuery()
    //            ->getOneOrNullResult()
    //        ;
    //    }
}
