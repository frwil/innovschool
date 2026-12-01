<?php
namespace App\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use App\Entity\AppLicense;

class AppLicenseRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AppLicense::class);
    }

    /**
     * La licence d'installation : unique ligne active non liée à une école.
     * Les lignes par école (ancien modèle) sont ignorées.
     */
    public function findInstallationLicense(): ?AppLicense
    {
        return $this->findOneBy(['school' => null, 'enabled' => true]);
    }
}
