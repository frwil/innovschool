<?php

namespace App\Controller;

use App\Entity\StudyLevel;
use App\Service\OperationLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Administration des niveaux d'études (données de référence de l'installation).
 * Droits dédiés : study_levels.view / .create / .edit / .delete.
 */
#[Route('/study-levels')]
final class StudyLevelController extends AbstractController
{
    #[Route('', name: 'app_study_level_index', methods: ['GET'])]
    public function index(EntityManagerInterface $entityManager): Response
    {
        $this->denyAccessUnlessGranted('perm', 'study_levels.view');

        return $this->render('study_level/index.html.twig', [
            'studyLevels' => $entityManager->getRepository(StudyLevel::class)->findBy([], ['name' => 'ASC']),
        ]);
    }

    #[Route('/new', name: 'app_study_level_new', methods: ['POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager, SluggerInterface $slugger, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'study_levels.create');

        if (!$this->isCsrfTokenValid('study_level_new', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Session expirée : rechargez la page et réessayez.');
            return $this->redirectToRoute('app_study_level_index');
        }

        $name = trim((string) $request->request->get('name'));
        $description = trim((string) $request->request->get('description'));
        if ($name === '') {
            $this->addFlash('danger', 'Le nom du niveau d\'études est obligatoire.');
            return $this->redirectToRoute('app_study_level_index');
        }

        $repo = $entityManager->getRepository(StudyLevel::class);
        $slug = $slugger->slug($name)->lower()->toString();
        if ($repo->findOneBy(['name' => $name]) || $repo->findOneBy(['slug' => $slug])) {
            $this->addFlash('danger', sprintf('Le niveau d\'études « %s » existe déjà.', $name));
            return $this->redirectToRoute('app_study_level_index');
        }

        $level = (new StudyLevel())
            ->setName($name)
            ->setSlug($slug)
            ->setDescription($description !== '' ? $description : null);
        $entityManager->persist($level);
        try {
            $entityManager->flush();
        } catch (\Exception $e) {
            $this->addFlash('danger', 'Erreur lors de la création du niveau d\'études : ' . $e->getMessage());
            return $this->redirectToRoute('app_study_level_index');
        }

        $operationLogger->log('CRÉATION NIVEAU D\'ÉTUDES ' . $name, 'SUCCESS', 'StudyLevel', $level->getId(), null, ['name' => $name]);
        $this->addFlash('success', sprintf('Niveau d\'études « %s » créé.', $name));

        return $this->redirectToRoute('app_study_level_index');
    }

    #[Route('/{id}/edit', name: 'app_study_level_edit', methods: ['GET', 'POST'])]
    public function edit(StudyLevel $level, Request $request, EntityManagerInterface $entityManager, SluggerInterface $slugger, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'study_levels.edit');

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('study_level_edit_' . $level->getId(), (string) $request->request->get('_token'))) {
                $this->addFlash('danger', 'Session expirée : rechargez la page et réessayez.');
                return $this->redirectToRoute('app_study_level_edit', ['id' => $level->getId()]);
            }

            $name = trim((string) $request->request->get('name'));
            $description = trim((string) $request->request->get('description'));
            if ($name === '') {
                $this->addFlash('danger', 'Le nom du niveau d\'études est obligatoire.');
                return $this->redirectToRoute('app_study_level_edit', ['id' => $level->getId()]);
            }

            $repo = $entityManager->getRepository(StudyLevel::class);
            $slug = $slugger->slug($name)->lower()->toString();
            $sameName = $repo->findOneBy(['name' => $name]);
            $sameSlug = $repo->findOneBy(['slug' => $slug]);
            if (($sameName && $sameName->getId() !== $level->getId())
                || ($sameSlug && $sameSlug->getId() !== $level->getId())) {
                $this->addFlash('danger', sprintf('Un autre niveau d\'études porte déjà le nom « %s ».', $name));
                return $this->redirectToRoute('app_study_level_edit', ['id' => $level->getId()]);
            }

            $level->setName($name);
            $level->setSlug($slug);
            $level->setDescription($description !== '' ? $description : null);
            try {
                $entityManager->flush();
            } catch (\Exception $e) {
                $this->addFlash('danger', 'Erreur lors de la modification : ' . $e->getMessage());
                return $this->redirectToRoute('app_study_level_edit', ['id' => $level->getId()]);
            }

            $operationLogger->log('MODIFICATION NIVEAU D\'ÉTUDES ' . $name, 'SUCCESS', 'StudyLevel', $level->getId(), null, ['name' => $name]);
            $this->addFlash('success', 'Niveau d\'études modifié.');
            return $this->redirectToRoute('app_study_level_index');
        }

        return $this->render('study_level/edit.html.twig', [
            'studyLevel' => $level,
        ]);
    }

    #[Route('/{id}/delete', name: 'app_study_level_delete', methods: ['POST'])]
    public function delete(StudyLevel $level, Request $request, EntityManagerInterface $entityManager, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'study_levels.delete');

        if (!$this->isCsrfTokenValid('study_level_delete_' . $level->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Session expirée : rechargez la page et réessayez.');
            return $this->redirectToRoute('app_study_level_index');
        }

        $classCount = count($level->getClasses());
        $isSuperAdmin = in_array('ROLE_SUPER_ADMIN', $this->getUser()->getRoles(), true);
        $force = (bool) $request->request->get('force');

        if ($classCount > 0 && !($isSuperAdmin && $force)) {
            $this->addFlash('danger', sprintf(
                'Impossible de supprimer « %s » : %d classe(s) y sont rattachée(s).',
                $level->getName(),
                $classCount
            ));
            if ($isSuperAdmin) {
                $this->addFlash('info', 'Vous pouvez forcer la suppression (elle supprimera aussi les classes rattachées).');
            }
            return $this->redirectToRoute('app_study_level_index');
        }

        $name = $level->getName();
        try {
            $entityManager->remove($level);
            $entityManager->flush();
        } catch (\Exception $e) {
            $this->addFlash('danger', 'Erreur lors de la suppression : ' . $e->getMessage());
            return $this->redirectToRoute('app_study_level_index');
        }

        $operationLogger->log(
            'SUPPRESSION NIVEAU D\'ÉTUDES ' . $name . ($force ? ' (FORCÉE)' : ''),
            'SUCCESS',
            'StudyLevel',
            null,
            null,
            ['name' => $name, 'classes' => $classCount, 'force' => $force]
        );
        $this->addFlash('success', sprintf('Niveau d\'études « %s » supprimé.', $name));

        return $this->redirectToRoute('app_study_level_index');
    }
}
