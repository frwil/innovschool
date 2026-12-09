<?php

namespace App\Repository;

use App\Entity\SchoolPeriodSettings;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SchoolPeriodSettings>
 *
 * @method SchoolPeriodSettings|null find($id, $lockMode = null, $lockVersion = null)
 * @method SchoolPeriodSettings|null findOneBy(array $criteria, array $orderBy = null)
 * @method SchoolPeriodSettings[]    findAll()
 * @method SchoolPeriodSettings[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class SchoolPeriodSettingsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SchoolPeriodSettings::class);
    }
}
