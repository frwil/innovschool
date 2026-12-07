<?php

namespace App\Controller;

use App\Entity\SchoolEvaluationFrame;
use App\Entity\SchoolEvaluationTime;
use App\Entity\SchoolEvaluationTimeType;
use App\Service\OperationLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Administration des types de périodicité et des sous-périodes (séquences)
 * d'évaluation — données de référence de l'installation.
 * Droits dédiés : evaluation_times.view / .create / .edit / .delete.
 */
#[Route('/evaluation-times')]
final class EvaluationTimeController extends AbstractController
{
    #[Route('', name: 'app_evaluation_time_index', methods: ['GET'])]
    public function index(EntityManagerInterface $entityManager): Response
    {
        $this->denyAccessUnlessGranted('perm', 'evaluation_times.view');

        return $this->render('evaluation_time/index.html.twig', [
            'timeTypes' => $entityManager->getRepository(SchoolEvaluationTimeType::class)->findBy([], ['name' => 'ASC']),
            'times'     => $entityManager->getRepository(SchoolEvaluationTime::class)->findBy(
                [],
                ['evaluationFrame' => 'ASC', 'type' => 'ASC', 'name' => 'ASC']
            ),
            'frames'    => $entityManager->getRepository(SchoolEvaluationFrame::class)->findBy([], ['name' => 'ASC']),
        ]);
    }

    #[Route('/frame/new', name: 'app_evaluation_frame_new', methods: ['POST'])]
    public function newFrame(Request $request, EntityManagerInterface $entityManager, SluggerInterface $slugger, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'evaluation_times.create');

        if (!$this->isCsrfTokenValid('evaluation_frame_new', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Session expirée : rechargez la page et réessayez.');
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $name = trim((string) $request->request->get('name'));
        if ($name === '') {
            $this->addFlash('danger', 'Le nom de la période est obligatoire.');
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $repo = $entityManager->getRepository(SchoolEvaluationFrame::class);
        $slug = $slugger->slug($name)->lower()->toString();
        if ($repo->findOneBy(['name' => $name]) || $repo->findOneBy(['slug' => $slug])) {
            $this->addFlash('danger', sprintf('La période « %s » existe déjà.', $name));
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $frame = (new SchoolEvaluationFrame())->setName($name)->setSlug($slug);
        $entityManager->persist($frame);
        try {
            $entityManager->flush();
        } catch (\Exception $e) {
            $this->addFlash('danger', 'Erreur lors de la création de la période : ' . $e->getMessage());
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $operationLogger->log('CRÉATION PÉRIODE D\'ÉVALUATION ' . $name, 'SUCCESS', 'SchoolEvaluationFrame', $frame->getId(), null, ['name' => $name]);
        $this->addFlash('success', sprintf('Période « %s » créée.', $name));

        return $this->redirectToRoute('app_evaluation_time_index', ['_fragment' => 'frames']);
    }

    #[Route('/frame/{id}/edit', name: 'app_evaluation_frame_edit', methods: ['GET', 'POST'])]
    public function editFrame(SchoolEvaluationFrame $frame, Request $request, EntityManagerInterface $entityManager, SluggerInterface $slugger, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'evaluation_times.edit');

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('evaluation_frame_edit_' . $frame->getId(), (string) $request->request->get('_token'))) {
                $this->addFlash('danger', 'Session expirée : rechargez la page et réessayez.');
                return $this->redirectToRoute('app_evaluation_frame_edit', ['id' => $frame->getId()]);
            }

            $name = trim((string) $request->request->get('name'));
            if ($name === '') {
                $this->addFlash('danger', 'Le nom de la période est obligatoire.');
                return $this->redirectToRoute('app_evaluation_frame_edit', ['id' => $frame->getId()]);
            }

            $repo = $entityManager->getRepository(SchoolEvaluationFrame::class);
            $slug = $slugger->slug($name)->lower()->toString();
            $sameName = $repo->findOneBy(['name' => $name]);
            $sameSlug = $repo->findOneBy(['slug' => $slug]);
            if (($sameName && $sameName->getId() !== $frame->getId())
                || ($sameSlug && $sameSlug->getId() !== $frame->getId())) {
                $this->addFlash('danger', sprintf('Une autre période porte déjà le nom « %s ».', $name));
                return $this->redirectToRoute('app_evaluation_frame_edit', ['id' => $frame->getId()]);
            }

            $frame->setName($name);
            $frame->setSlug($slug);
            try {
                $entityManager->flush();
            } catch (\Exception $e) {
                $this->addFlash('danger', 'Erreur lors de la modification : ' . $e->getMessage());
                return $this->redirectToRoute('app_evaluation_frame_edit', ['id' => $frame->getId()]);
            }

            $operationLogger->log('MODIFICATION PÉRIODE D\'ÉVALUATION ' . $name, 'SUCCESS', 'SchoolEvaluationFrame', $frame->getId(), null, ['name' => $name]);
            $this->addFlash('success', 'Période modifiée.');
            return $this->redirectToRoute('app_evaluation_time_index', ['_fragment' => 'frames']);
        }

        return $this->render('evaluation_time/frame_edit.html.twig', [
            'frame' => $frame,
        ]);
    }

    #[Route('/frame/{id}/delete', name: 'app_evaluation_frame_delete', methods: ['POST'])]
    public function deleteFrame(SchoolEvaluationFrame $frame, Request $request, EntityManagerInterface $entityManager, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'evaluation_times.delete');

        if (!$this->isCsrfTokenValid('evaluation_frame_delete_' . $frame->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Session expirée : rechargez la page et réessayez.');
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $linked = count($frame->getEvaluationTimes()) + count($frame->getSchoolEvaluations());
        if ($linked > 0) {
            $this->addFlash('danger', sprintf(
                'Impossible de supprimer « %s » : %d donnée(s) y sont rattachée(s) (sous-périodes, évaluations…).',
                $frame->getName(),
                $linked
            ));
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $name = $frame->getName();
        try {
            $entityManager->remove($frame);
            $entityManager->flush();
        } catch (\Exception $e) {
            $this->addFlash('danger', 'Erreur lors de la suppression : ' . $e->getMessage());
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $operationLogger->log('SUPPRESSION PÉRIODE D\'ÉVALUATION ' . $name, 'SUCCESS', 'SchoolEvaluationFrame', null, null, ['name' => $name]);
        $this->addFlash('success', sprintf('Période « %s » supprimée.', $name));

        return $this->redirectToRoute('app_evaluation_time_index');
    }

    #[Route('/type/new', name: 'app_evaluation_time_type_new', methods: ['POST'])]
    public function newType(Request $request, EntityManagerInterface $entityManager, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'evaluation_times.create');

        if (!$this->isCsrfTokenValid('evaluation_time_type_new', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Session expirée : rechargez la page et réessayez.');
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $name = trim((string) $request->request->get('name'));
        if ($name === '') {
            $this->addFlash('danger', 'Le nom du type de périodicité est obligatoire.');
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        if ($entityManager->getRepository(SchoolEvaluationTimeType::class)->findOneBy(['name' => $name])) {
            $this->addFlash('danger', sprintf('Le type de périodicité « %s » existe déjà.', $name));
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $type = (new SchoolEvaluationTimeType())->setName($name);
        $type->setCreatedAt();
        // updated_at est NOT NULL en base mais n'est renseigné que par le hook
        // PreUpdate (jamais à l'insertion) : on le fixe explicitement.
        $type->setUpdatedAt();
        $entityManager->persist($type);
        try {
            $entityManager->flush();
        } catch (\Exception $e) {
            $this->addFlash('danger', 'Erreur lors de la création du type de périodicité : ' . $e->getMessage());
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $operationLogger->log('CRÉATION TYPE DE PÉRIODICITÉ ' . $name, 'SUCCESS', 'SchoolEvaluationTimeType', $type->getId(), null, ['name' => $name]);
        $this->addFlash('success', sprintf('Type de périodicité « %s » créé.', $name));

        return $this->redirectToRoute('app_evaluation_time_index', ['_fragment' => 'time-types']);
    }

    #[Route('/type/{id}/delete', name: 'app_evaluation_time_type_delete', methods: ['POST'])]
    public function deleteType(SchoolEvaluationTimeType $type, Request $request, EntityManagerInterface $entityManager, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'evaluation_times.delete');

        if (!$this->isCsrfTokenValid('evaluation_time_type_delete_' . $type->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Session expirée : rechargez la page et réessayez.');
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        if (count($type->getEvaluationTimes()) > 0) {
            $this->addFlash('danger', sprintf(
                'Impossible de supprimer « %s » : %d sous-période(s) y sont rattachée(s).',
                $type->getName(),
                count($type->getEvaluationTimes())
            ));
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $name = $type->getName();
        try {
            $entityManager->remove($type);
            $entityManager->flush();
        } catch (\Exception $e) {
            $this->addFlash('danger', 'Erreur lors de la suppression : ' . $e->getMessage());
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $operationLogger->log('SUPPRESSION TYPE DE PÉRIODICITÉ ' . $name, 'SUCCESS', 'SchoolEvaluationTimeType', null, null, ['name' => $name]);
        $this->addFlash('success', sprintf('Type de périodicité « %s » supprimé.', $name));

        return $this->redirectToRoute('app_evaluation_time_index');
    }

    #[Route('/new', name: 'app_evaluation_time_new', methods: ['POST'])]
    public function newTime(Request $request, EntityManagerInterface $entityManager, SluggerInterface $slugger, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'evaluation_times.create');

        if (!$this->isCsrfTokenValid('evaluation_time_new', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Session expirée : rechargez la page et réessayez.');
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $name = trim((string) $request->request->get('name'));
        if ($name === '') {
            $this->addFlash('danger', 'Le nom de la sous-période est obligatoire.');
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $frame = $entityManager->getRepository(SchoolEvaluationFrame::class)->find((int) $request->request->get('frame_id'));
        $type  = $entityManager->getRepository(SchoolEvaluationTimeType::class)->find((int) $request->request->get('type_id'));
        if (!$frame || !$type) {
            $this->addFlash('danger', 'Période et périodicité sont obligatoires.');
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        if ($entityManager->getRepository(SchoolEvaluationTime::class)->findOneBy([
            'name' => $name, 'evaluationFrame' => $frame, 'type' => $type,
        ])) {
            $this->addFlash('danger', sprintf('La sous-période « %s » existe déjà pour cette période et cette périodicité.', $name));
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $time = (new SchoolEvaluationTime())
            ->setName($name)
            ->setSlug($slugger->slug($name)->lower()->toString())
            ->setEvaluationFrame($frame)
            ->setType($type);
        // Abréviation (SEQ1, UA1…) : renseignée explicitement, sinon les
        // initiales du nom sont générées automatiquement par l'entité.
        $shortName = trim((string) $request->request->get('shortName'));
        if ($shortName !== '') {
            if (mb_strlen($shortName) > 20) {
                $this->addFlash('danger', 'L\'abréviation ne doit pas dépasser 20 caractères.');
                return $this->redirectToRoute('app_evaluation_time_index');
            }
            $time->setShortName($shortName);
        }
        $entityManager->persist($time);
        try {
            $entityManager->flush();
        } catch (\Exception $e) {
            $this->addFlash('danger', 'Erreur lors de la création de la sous-période : ' . $e->getMessage());
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $operationLogger->log('CRÉATION SOUS-PÉRIODE D\'ÉVALUATION ' . $name, 'SUCCESS', 'SchoolEvaluationTime', $time->getId(), null, [
            'name' => $name, 'frame' => $frame->getName(), 'type' => $type->getName(),
        ]);
        $this->addFlash('success', sprintf('Sous-période « %s » créée.', $name));

        return $this->redirectToRoute('app_evaluation_time_index', ['_fragment' => 'times']);
    }

    #[Route('/{id}/edit', name: 'app_evaluation_time_edit', methods: ['GET', 'POST'])]
    public function edit(SchoolEvaluationTime $time, Request $request, EntityManagerInterface $entityManager, SluggerInterface $slugger, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'evaluation_times.edit');

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('evaluation_time_edit_' . $time->getId(), (string) $request->request->get('_token'))) {
                $this->addFlash('danger', 'Session expirée : rechargez la page et réessayez.');
                return $this->redirectToRoute('app_evaluation_time_edit', ['id' => $time->getId()]);
            }

            $name = trim((string) $request->request->get('name'));
            if ($name === '') {
                $this->addFlash('danger', 'Le nom de la sous-période est obligatoire.');
                return $this->redirectToRoute('app_evaluation_time_edit', ['id' => $time->getId()]);
            }

            $frame = $entityManager->getRepository(SchoolEvaluationFrame::class)->find((int) $request->request->get('frame_id'));
            $type  = $entityManager->getRepository(SchoolEvaluationTimeType::class)->find((int) $request->request->get('type_id'));
            if (!$frame || !$type) {
                $this->addFlash('danger', 'Période et périodicité sont obligatoires.');
                return $this->redirectToRoute('app_evaluation_time_edit', ['id' => $time->getId()]);
            }

            $same = $entityManager->getRepository(SchoolEvaluationTime::class)->findOneBy([
                'name' => $name, 'evaluationFrame' => $frame, 'type' => $type,
            ]);
            if ($same && $same->getId() !== $time->getId()) {
                $this->addFlash('danger', sprintf('La sous-période « %s » existe déjà pour cette période et cette périodicité.', $name));
                return $this->redirectToRoute('app_evaluation_time_edit', ['id' => $time->getId()]);
            }

            $time->setName($name);
            $time->setSlug($slugger->slug($name)->lower()->toString());
            $time->setEvaluationFrame($frame);
            $time->setType($type);
            // Abréviation : si renseignée, on la met à jour ; sinon on
            // conserve l'existante (ou les initiales déjà générées).
            $shortName = trim((string) $request->request->get('shortName'));
            if ($shortName !== '') {
                if (mb_strlen($shortName) > 20) {
                    $this->addFlash('danger', 'L\'abréviation ne doit pas dépasser 20 caractères.');
                    return $this->redirectToRoute('app_evaluation_time_edit', ['id' => $time->getId()]);
                }
                $time->setShortName($shortName);
            }
            try {
                $entityManager->flush();
            } catch (\Exception $e) {
                $this->addFlash('danger', 'Erreur lors de la modification : ' . $e->getMessage());
                return $this->redirectToRoute('app_evaluation_time_edit', ['id' => $time->getId()]);
            }

            $operationLogger->log('MODIFICATION SOUS-PÉRIODE D\'ÉVALUATION ' . $name, 'SUCCESS', 'SchoolEvaluationTime', $time->getId(), null, [
                'name' => $name, 'frame' => $frame->getName(), 'type' => $type->getName(),
            ]);
            $this->addFlash('success', 'Sous-période modifiée.');
            return $this->redirectToRoute('app_evaluation_time_index', ['_fragment' => 'times']);
        }

        return $this->render('evaluation_time/edit.html.twig', [
            'time'   => $time,
            'frames' => $entityManager->getRepository(SchoolEvaluationFrame::class)->findBy([], ['name' => 'ASC']),
            'types'  => $entityManager->getRepository(SchoolEvaluationTimeType::class)->findBy([], ['name' => 'ASC']),
        ]);
    }

    #[Route('/{id}/delete', name: 'app_evaluation_time_delete', methods: ['POST'])]
    public function delete(SchoolEvaluationTime $time, Request $request, EntityManagerInterface $entityManager, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'evaluation_times.delete');

        if (!$this->isCsrfTokenValid('evaluation_time_delete_' . $time->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Session expirée : rechargez la page et réessayez.');
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $linked = count($time->getSchoolEvaluations())
            + count($time->getEvaluations())
            + count($time->getAttendances())
            + count($time->getPresences())
            + count($time->getSubjectNotApplicables());
        if ($linked > 0) {
            $this->addFlash('danger', sprintf(
                'Impossible de supprimer « %s » : %d donnée(s) y sont rattachée(s) (évaluations, présences…).',
                $time->getName(),
                $linked
            ));
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $name = $time->getName();
        try {
            $entityManager->remove($time);
            $entityManager->flush();
        } catch (\Exception $e) {
            $this->addFlash('danger', 'Erreur lors de la suppression : ' . $e->getMessage());
            return $this->redirectToRoute('app_evaluation_time_index');
        }

        $operationLogger->log('SUPPRESSION SOUS-PÉRIODE D\'ÉVALUATION ' . $name, 'SUCCESS', 'SchoolEvaluationTime', null, null, ['name' => $name]);
        $this->addFlash('success', sprintf('Sous-période « %s » supprimée.', $name));

        return $this->redirectToRoute('app_evaluation_time_index');
    }
}
