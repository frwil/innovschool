<?php

namespace App\Controller;

use App\Entity\SchoolEvaluationFrame;
use App\Entity\SchoolEvaluationTime;
use App\Entity\SchoolEvaluationTimeType;
use App\Entity\StudyLevel;
use App\Service\OperationLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Données de référence de l'installation : niveaux d'études, types de
 * périodicité et sous-périodes d'évaluation. Pas de formulaire historique
 * pour ces entités (uniquement les seeds d'installation) : ces écrans
 * permettent de les administrer sans toucher à la base.
 */
#[Route('/reference-data')]
final class ReferenceDataController extends AbstractController
{
    #[Route('', name: 'app_reference_data_index', methods: ['GET'])]
    public function index(EntityManagerInterface $entityManager): Response
    {
        $this->denyAccessUnlessGranted('perm', 'classes.view');

        return $this->render('reference_data/index.html.twig', [
            'studyLevels' => $entityManager->getRepository(StudyLevel::class)->findBy([], ['name' => 'ASC']),
            'timeTypes'   => $entityManager->getRepository(SchoolEvaluationTimeType::class)->findBy([], ['name' => 'ASC']),
            'times'       => $entityManager->getRepository(SchoolEvaluationTime::class)->findBy(
                [],
                ['evaluationFrame' => 'ASC', 'type' => 'ASC', 'name' => 'ASC']
            ),
            'frames'      => $entityManager->getRepository(SchoolEvaluationFrame::class)->findBy([], ['name' => 'ASC']),
        ]);
    }

    #[Route('/study-level/new', name: 'app_reference_study_level_new', methods: ['POST'])]
    public function newStudyLevel(Request $request, EntityManagerInterface $entityManager, SluggerInterface $slugger, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'classes.create');

        if (!$this->isCsrfTokenValid('reference_study_level', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Session expirée : rechargez la page et réessayez.');
            return $this->redirectToRoute('app_reference_data_index');
        }

        $name = trim((string) $request->request->get('name'));
        if ($name === '') {
            $this->addFlash('danger', 'Le nom du niveau d\'études est obligatoire.');
            return $this->redirectToRoute('app_reference_data_index');
        }

        $repo = $entityManager->getRepository(StudyLevel::class);
        $slug = $slugger->slug($name)->lower()->toString();
        if ($repo->findOneBy(['name' => $name]) || $repo->findOneBy(['slug' => $slug])) {
            $this->addFlash('danger', sprintf('Le niveau d\'études « %s » existe déjà.', $name));
            return $this->redirectToRoute('app_reference_data_index');
        }

        $level = (new StudyLevel())->setName($name)->setSlug($slug);
        $entityManager->persist($level);
        try {
            $entityManager->flush();
        } catch (\Exception $e) {
            $this->addFlash('danger', 'Erreur lors de la création du niveau d\'études : ' . $e->getMessage());
            return $this->redirectToRoute('app_reference_data_index');
        }

        $operationLogger->log('CRÉATION NIVEAU D\'ÉTUDES ' . $name, 'SUCCESS', 'StudyLevel', $level->getId(), null, ['name' => $name]);
        $this->addFlash('success', sprintf('Niveau d\'études « %s » créé.', $name));

        return $this->redirectToRoute('app_reference_data_index', ['_fragment' => 'study-levels']);
    }

    #[Route('/time-type/new', name: 'app_reference_time_type_new', methods: ['POST'])]
    public function newTimeType(Request $request, EntityManagerInterface $entityManager, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'evaluations.create');

        if (!$this->isCsrfTokenValid('reference_time_type', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Session expirée : rechargez la page et réessayez.');
            return $this->redirectToRoute('app_reference_data_index');
        }

        $name = trim((string) $request->request->get('name'));
        if ($name === '') {
            $this->addFlash('danger', 'Le nom du type de périodicité est obligatoire.');
            return $this->redirectToRoute('app_reference_data_index');
        }

        if ($entityManager->getRepository(SchoolEvaluationTimeType::class)->findOneBy(['name' => $name])) {
            $this->addFlash('danger', sprintf('Le type de périodicité « %s » existe déjà.', $name));
            return $this->redirectToRoute('app_reference_data_index');
        }

        $type = (new SchoolEvaluationTimeType())->setName($name);
        $type->setCreatedAt();
        $entityManager->persist($type);
        try {
            $entityManager->flush();
        } catch (\Exception $e) {
            $this->addFlash('danger', 'Erreur lors de la création du type de périodicité : ' . $e->getMessage());
            return $this->redirectToRoute('app_reference_data_index');
        }

        $operationLogger->log('CRÉATION TYPE DE PÉRIODICITÉ ' . $name, 'SUCCESS', 'SchoolEvaluationTimeType', $type->getId(), null, ['name' => $name]);
        $this->addFlash('success', sprintf('Type de périodicité « %s » créé.', $name));

        return $this->redirectToRoute('app_reference_data_index', ['_fragment' => 'time-types']);
    }

    #[Route('/time/new', name: 'app_reference_time_new', methods: ['POST'])]
    public function newTime(Request $request, EntityManagerInterface $entityManager, SluggerInterface $slugger, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'evaluations.create');

        if (!$this->isCsrfTokenValid('reference_time', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Session expirée : rechargez la page et réessayez.');
            return $this->redirectToRoute('app_reference_data_index');
        }

        $name = trim((string) $request->request->get('name'));
        if ($name === '') {
            $this->addFlash('danger', 'Le nom de la sous-période est obligatoire.');
            return $this->redirectToRoute('app_reference_data_index');
        }

        $frame = $entityManager->getRepository(SchoolEvaluationFrame::class)->find((int) $request->request->get('frame_id'));
        $type  = $entityManager->getRepository(SchoolEvaluationTimeType::class)->find((int) $request->request->get('type_id'));
        if (!$frame || !$type) {
            $this->addFlash('danger', 'Période d\'évaluation et périodicité sont obligatoires.');
            return $this->redirectToRoute('app_reference_data_index');
        }

        if ($entityManager->getRepository(SchoolEvaluationTime::class)->findOneBy([
            'name' => $name, 'evaluationFrame' => $frame, 'type' => $type,
        ])) {
            $this->addFlash('danger', sprintf('La sous-période « %s » existe déjà pour ce trimestre et cette périodicité.', $name));
            return $this->redirectToRoute('app_reference_data_index');
        }

        $time = (new SchoolEvaluationTime())
            ->setName($name)
            ->setSlug($slugger->slug($name)->lower()->toString())
            ->setEvaluationFrame($frame)
            ->setType($type);
        $entityManager->persist($time);
        try {
            $entityManager->flush();
        } catch (\Exception $e) {
            $this->addFlash('danger', 'Erreur lors de la création de la sous-période : ' . $e->getMessage());
            return $this->redirectToRoute('app_reference_data_index');
        }

        $operationLogger->log('CRÉATION SOUS-PÉRIODE D\'ÉVALUATION ' . $name, 'SUCCESS', 'SchoolEvaluationTime', $time->getId(), null, [
            'name' => $name, 'frame' => $frame->getName(), 'type' => $type->getName(),
        ]);
        $this->addFlash('success', sprintf('Sous-période « %s » créée.', $name));

        return $this->redirectToRoute('app_reference_data_index', ['_fragment' => 'times']);
    }
}
