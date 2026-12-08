<?php

namespace App\Service;

use App\Entity\OperationLog;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\SecurityBundle\Security;

class OperationLogger
{
    private ManagerRegistry $doctrine;
    private Security $security;

    public function __construct(ManagerRegistry $doctrine, Security $security)
    {
        $this->doctrine = $doctrine;
        $this->security = $security;
    }

    public function log(
        string $operationType,
        string $status,
        ?string $entityName = null,
        ?int $entityId = null,
        ?string $errorMessage = null,
        ?array $additionalData = null
    ): void {
        // Après une erreur SQL (ex. contrainte d'unicité), l'EntityManager
        // de la requête est fermé : on en récupère un frais pour que le log
        // soit quand même écrit (sinon l'erreur d'origine est masquée par
        // une « EntityManager is closed »).
        $em = $this->doctrine->getManager();
        if (!$em->isOpen()) {
            $em = $this->doctrine->resetManager();
        }

        $log = new OperationLog();
        $log->setOperationType($operationType);
        $log->setStatus($status);
        $log->setEntityName($entityName);
        $log->setEntityId($entityId);
        $log->setErrorMessage($errorMessage);
        $log->setTimestamp(new \DateTime());
        $log->setPerformedBy($this->security->getUser()->getUsername() ?? 'Anonymous');
        $log->setAdditionalData($additionalData ? json_encode($additionalData) : null);

        $em->persist($log);
        $em->flush();
    }
}
