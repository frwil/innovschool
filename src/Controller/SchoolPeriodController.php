<?php

namespace App\Controller;

use App\Entity\SchoolPeriod;
use App\Form\SchoolPeriodType;
use App\Repository\SchoolPeriodRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use App\Entity\School;
use App\Service\OperationLogger;
use App\Service\SchoolPeriodDeletionService;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;

#[Route('/school-period')]
final class SchoolPeriodController extends AbstractController
{
    private ?SchoolPeriod $currentPeriod = null;
    private EntityManagerInterface $entityManager;
    private ?School $currentSchool = null;
    private SessionInterface $session;

    public function __construct(EntityManagerInterface $entityManager)
    {
        $this->entityManager = $entityManager;
    }

    private function initContext(Request $request): void
    {
        $this->session = $request->getSession();
        $this->currentSchool = $this->entityManager->getRepository(School::class)->find($this->session->get('school_id'));
        $this->currentPeriod = $this->entityManager->getRepository(SchoolPeriod::class)->find($this->session->get('period_id'));
    }

    #[Route(name: 'app_school_period_index', methods: ['GET', 'POST'])]
    public function index(SchoolPeriodRepository $schoolPeriodRepository, Request $request, EntityManagerInterface $entityManager): Response
    {
        $this->denyAccessUnlessGranted('perm', 'periods.view');

        $schoolPeriod = new SchoolPeriod();
        $schoolPeriod->setName($schoolPeriodRepository->suggestNextName());
        $previousPeriod = $schoolPeriodRepository->findLatest();
        $form = $this->buildCreationForm($schoolPeriod, $schoolPeriodRepository);


        return $this->render('school_period/index.html.twig', [
            'school_periods' => $schoolPeriodRepository->findBy([], ['name' => 'ASC']),
            'form' => $form,
            'previous_period' => $previousPeriod,
            'latest' => $previousPeriod,
        ]);
    }

    /**
     * Formulaire de création commun (index + page dédiée) : le nom est calculé
     * automatiquement à partir de l'année source et du sens (précédente/suivante).
     */
    private function buildCreationForm(SchoolPeriod $schoolPeriod, SchoolPeriodRepository $repository): FormInterface
    {
        $periods  = $repository->findBy([], ['name' => 'ASC']);
        $latest   = $repository->findLatest();
        $choices  = [];
        foreach ($periods as $period) {
            $choices[$period->getName()] = (string) $period->getId();
        }

        return $this->createForm(SchoolPeriodType::class, $schoolPeriod, [
            'action' => $this->generateUrl('app_school_period_new'),
            // Le nom est imposé dès qu'une période existe (calculé depuis source + sens) ;
            // libre pour la toute première période.
            'readonly_name' => null !== $latest,
            'mode'          => 'create',
            'has_periods'   => count($periods) > 0,
            'period_choices'=> $choices,
        ]);
    }

    #[Route('/new', name: 'app_school_period_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager, OperationLogger $operationLogger, SchoolPeriodRepository $schoolPeriodRepository, SchoolPeriodDeletionService $deletionService): Response
    {
        $this->denyAccessUnlessGranted('perm', 'periods.create');

        $this->initContext($request);
        $schoolPeriod = new SchoolPeriod();
        if (!$request->isMethod('POST')) {
            $schoolPeriod->setName($schoolPeriodRepository->suggestNextName());
        }
        $previousPeriod = $schoolPeriodRepository->findLatest();
        $form = $this->buildCreationForm($schoolPeriod, $schoolPeriodRepository);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $periods = $schoolPeriodRepository->findAll();
            $latest  = $schoolPeriodRepository->findLatest();

            if (count($periods) > 0) {
                // Nom déterminé par l'année source et le sens (précédente / suivante).
                $source    = $entityManager->getRepository(SchoolPeriod::class)->find((int) $form->get('source_period_id')->getData());
                $direction = (string) $form->get('direction')->getData();

                if (!$source) {
                    $form->addError(new FormError('Année source introuvable.'));
                } else {
                    $start = $source->getStartYear();
                    if ($start === null) {
                        $form->get('source_period_id')->addError(new FormError('La période source doit porter un nom au format AAAA/AAAA.'));
                    } else {
                        $targetStart  = $direction === 'previous' ? $start - 1 : $start + 1;
                        $expectedName = sprintf('%04d/%04d', $targetStart, $targetStart + 1);

                        if ($direction === 'next' && $source->getId() !== $latest->getId()) {
                            $form->get('direction')->addError(new FormError(sprintf(
                                'La période suivante ne peut être créée qu\'à partir de la dernière période (%s).',
                                $latest->getName()
                            )));
                        } elseif ($schoolPeriodRepository->findOneBy(['name' => $expectedName])) {
                            $form->get('direction')->addError(new FormError(sprintf(
                                'La période « %s » existe déjà.',
                                $expectedName
                            )));
                        } else {
                            $schoolPeriod->setName($expectedName);
                            if ($direction === 'next') {
                                $schoolPeriod->setPreviousPeriod($source);
                            } else {
                                // Insertion AVANT la source : la nouvelle période
                                // reprend la précédente de la source, puis la source
                                // pointe vers elle.
                                $schoolPeriod->setPreviousPeriod($source->getPreviousPeriod());
                            }
                            $entityManager->persist($schoolPeriod);
                            try {
                                $entityManager->flush();
                                if ($direction === 'previous') {
                                    $source->setPreviousPeriod($schoolPeriod);
                                    $entityManager->flush();
                                }
                                $this->addFlash('success', 'Période scolaire créée avec succès.');
                                // Log the operation
                                $operationLogger->log(
                                    'CRÉATION DE PÉRIODE SCOLAIRE ' . $schoolPeriod->getName(),
                                    'SUCCESS',
                                    'SchoolPeriod',
                                    $schoolPeriod->getId(),
                                    null,
                                    ['name' => $schoolPeriod->getName(), 'previous' => $schoolPeriod->getPreviousPeriod()?->getName(), 'school' => $this->currentSchool?->getName(), 'period' => $this->currentPeriod?->getName()]
                                );

                                // S'il y a des données à migrer depuis la période source,
                                // déclencher le wizard de migration (création « suivante » uniquement).
                                if ($direction === 'next' && $deletionService->hasMigrableData($source)) {
                                    $this->addFlash('warning', sprintf(
                                        'La période %s contient des données à migrer vers %s (élèves, classes, notes…). Lancez la migration ci-dessous.',
                                        $source->getName(),
                                        $schoolPeriod->getName()
                                    ));

                                    return $this->redirectToRoute('app_year_migration_index', [
                                        'source' => $source->getId(),
                                        'target' => $schoolPeriod->getId(),
                                    ], Response::HTTP_SEE_OTHER);
                                }

                                return $this->redirectToRoute('app_school_period_index', [], Response::HTTP_SEE_OTHER);
                            } catch (\Exception $e) {
                                // Gérer l'erreur (journaliser, afficher un message, etc.)
                                $this->addFlash('error', 'Une erreur est survenue lors de la création de la période scolaire : ' . $e->getMessage());
                                // log l'erreur
                                $operationLogger->log(
                                    'ÉCHEC DE CRÉATION DE PÉRIODE SCOLAIRE',
                                    'ERROR',
                                    'SchoolPeriod',
                                    null,
                                    $e->getMessage(),
                                    ['name' => $schoolPeriod->getName(), 'school' => $this->currentSchool?->getName(), 'period' => $this->currentPeriod?->getName()]
                                );
                            }
                        }
                    }
                }
            } else {
                // Toute première période : nom libre (validé par l'entité).
                $schoolPeriod->setPreviousPeriod($latest);
                $entityManager->persist($schoolPeriod);
                try {
                    $entityManager->flush();
                    $this->addFlash('success', 'Période scolaire créée avec succès.');
                    // Log the operation
                    $operationLogger->log(
                        'CRÉATION DE PÉRIODE SCOLAIRE ' . $schoolPeriod->getName(),
                        'SUCCESS',
                        'SchoolPeriod',
                        $schoolPeriod->getId(),
                        null,
                        ['name' => $schoolPeriod->getName(), 'previous' => $schoolPeriod->getPreviousPeriod()?->getName(), 'school' => $this->currentSchool?->getName(), 'period' => $this->currentPeriod?->getName()]
                    );

                    return $this->redirectToRoute('app_school_period_index', [], Response::HTTP_SEE_OTHER);
                } catch (\Exception $e) {
                    // Gérer l'erreur (journaliser, afficher un message, etc.)
                    $this->addFlash('error', 'Une erreur est survenue lors de la création de la période scolaire : ' . $e->getMessage());
                    // log l'erreur
                    $operationLogger->log(
                        'ÉCHEC DE CRÉATION DE PÉRIODE SCOLAIRE',
                        'ERROR',
                        'SchoolPeriod',
                        null,
                        $e->getMessage(),
                        ['name' => $schoolPeriod->getName(), 'school' => $this->currentSchool?->getName(), 'period' => $this->currentPeriod?->getName()]
                    );
                }
            }
        }

        return $this->render('school_period/new.html.twig', [
            'school_period' => $schoolPeriod,
            'form' => $form,
            'previous_period' => $previousPeriod,
        ]);
    }

    #[Route('/{id}', name: 'app_school_period_show', methods: ['GET'])]
    public function show(SchoolPeriod $schoolPeriod): Response
    {
        $this->denyAccessUnlessGranted('perm', 'periods.view');

        return $this->render('school_period/show.html.twig', [
            'school_period' => $schoolPeriod,
        ]);
    }

    #[Route('/{id}/as-default', name: 'app_school_period_default', methods: ['GET'])]
    public function asDefault(Request $request, SchoolPeriod $schoolPeriod, EntityManagerInterface $entityManager, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'periods.set_default');

        $this->initContext($request);
        $schoolPeriods = $entityManager->getRepository(SchoolPeriod::class)->findAll();
        foreach ($schoolPeriods as $period) {
            $period->setEnabled(false);
        }
        $entityManager->flush();

        $schoolPeriod->setEnabled(true);
        try{
            $entityManager->flush();

        return $this->redirectToRoute('app_school_period_index', [], Response::HTTP_SEE_OTHER);
        } catch (\Exception $e) {
            $this->addFlash('error', 'Une erreur est survenue lors de la mise à jour de la période scolaire : ' . $e->getMessage());
            // log l'erreur
            $operationLogger->log(
                'ÉCHEC DE MISE À JOUR DE PÉRIODE SCOLAIRE',
                'ERROR',
                'SchoolPeriod',
                null,
                $e->getMessage(),
                ['name' => $schoolPeriod->getName(), 'school' => $this->currentSchool?->getName(), 'period' => $this->currentPeriod?->getName()]
            );
        }
        return $this->redirectToRoute('app_school_period_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/edit', name: 'app_school_period_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, SchoolPeriod $schoolPeriod, EntityManagerInterface $entityManager, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'periods.edit');

        $this->initContext($request);
        $form = $this->createForm(SchoolPeriodType::class, $schoolPeriod, ['lock_name' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try{
                $entityManager->flush();
                $this->addFlash('success', 'Période scolaire mise à jour avec succès.');
                // Log the operation
                $operationLogger->log(
                    'MISE À JOUR DE PÉRIODE SCOLAIRE ' . $schoolPeriod->getName(),
                    'SUCCESS',
                    'SchoolPeriod',
                    $schoolPeriod->getId(),
                    null,
                    ['name' => $schoolPeriod->getName(), 'school' => $this->currentSchool?->getName(), 'period' => $this->currentPeriod?->getName()]
                );
                return $this->redirectToRoute('app_school_period_index', [], Response::HTTP_SEE_OTHER);
            } catch (\Exception $e) {
                $this->addFlash('error', 'Une erreur est survenue lors de la mise à jour de la période scolaire : ' . $e->getMessage());
                // log l'erreur
                $operationLogger->log(
                    'ÉCHEC DE MISE À JOUR DE PÉRIODE SCOLAIRE',
                    'ERROR',
                    'SchoolPeriod',
                    null,
                    $e->getMessage(),
                    ['name' => $schoolPeriod->getName(), 'school' => $this->currentSchool?->getName(), 'period' => $this->currentPeriod?->getName()]
                );
            }
        }

        return $this->render('school_period/edit.html.twig', [
            'school_period' => $schoolPeriod,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/delete-check', name: 'app_school_period_delete_check', methods: ['GET'])]
    public function deleteCheck(SchoolPeriod $schoolPeriod, SchoolPeriodRepository $schoolPeriodRepository, SchoolPeriodDeletionService $deletionService): Response
    {
        $this->denyAccessUnlessGranted('perm', 'periods.delete');

        if ($schoolPeriodRepository->hasLaterThan($schoolPeriod)) {
            $this->addFlash('error', sprintf(
                'Impossible de supprimer « %s » : seule la dernière période peut être supprimée.',
                $schoolPeriod->getName()
            ));

            return $this->redirectToRoute('app_school_period_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('school_period/delete_check.html.twig', [
            'school_period' => $schoolPeriod,
            'counts' => $deletionService->getLinkedDataCounts($schoolPeriod),
        ]);
    }

    #[Route('/{id}', name: 'app_school_period_delete', methods: ['POST'])]
    public function delete(Request $request, SchoolPeriod $schoolPeriod, EntityManagerInterface $entityManager, OperationLogger $operationLogger, SchoolPeriodRepository $schoolPeriodRepository, SchoolPeriodDeletionService $deletionService): Response
    {
        $this->denyAccessUnlessGranted('perm', 'periods.delete');

        $this->initContext($request);
        if ($this->isCsrfTokenValid('delete' . $schoolPeriod->getId(), $request->getPayload()->getString('_token'))) {
            if ($schoolPeriodRepository->hasLaterThan($schoolPeriod)) {
                $this->addFlash('error', sprintf(
                    'Impossible de supprimer « %s » : seule la dernière période peut être supprimée.',
                    $schoolPeriod->getName()
                ));
                $operationLogger->log(
                    'SUPPRESSION REFUSÉE DE PÉRIODE SCOLAIRE ' . $schoolPeriod->getName(),
                    'ERROR',
                    'SchoolPeriod',
                    $schoolPeriod->getId(),
                    'La période n\'est pas la dernière.',
                    ['name' => $schoolPeriod->getName(), 'school' => $this->currentSchool?->getName(), 'period' => $this->currentPeriod?->getName()]
                );
                return $this->redirectToRoute('app_school_period_index', [], Response::HTTP_SEE_OTHER);
            }

            // Vérification préalable : des données sensibles sont-elles liées à cette période ?
            // Sans le paramètre force, on renvoie vers la page de détail pour confirmation expresse.
            if (!$request->getPayload()->getBoolean('force') && $deletionService->hasData($schoolPeriod)) {
                $this->addFlash('info', sprintf(
                    '« %s » contient des données liées (notes, inscriptions, paiements…). Vérifiez le détail avant de supprimer.',
                    $schoolPeriod->getName()
                ));

                return $this->redirectToRoute('app_school_period_delete_check', ['id' => $schoolPeriod->getId()], Response::HTTP_SEE_OTHER);
            }

            try {
                $deletionService->deletePeriodCascade($schoolPeriod);
                $this->addFlash('success', 'Période scolaire supprimée avec succès, ainsi que toutes ses données liées.');
                // Log the operation
                $operationLogger->log(
                    'SUPPRESSION DE PÉRIODE SCOLAIRE ' . $schoolPeriod->getName(),
                    'SUCCESS',
                    'SchoolPeriod',
                    $schoolPeriod->getId(),
                    null,
                    ['name' => $schoolPeriod->getName(), 'school' => $this->currentSchool?->getName(), 'period' => $this->currentPeriod?->getName()]
                );
            } catch (\Throwable $e) {
                $this->addFlash('error', 'Une erreur est survenue lors de la suppression de la période scolaire : ' . $e->getMessage());
                // log l'erreur
                $operationLogger->log(
                    'ÉCHEC DE SUPPRESSION DE PÉRIODE SCOLAIRE',
                    'ERROR',
                    'SchoolPeriod',
                    null,
                    $e->getMessage(),
                    ['name' => $schoolPeriod->getName(), 'school' => $this->currentSchool?->getName(), 'period' => $this->currentPeriod?->getName()]
                );
            }
        }

        return $this->redirectToRoute('app_school_period_index', [], Response::HTTP_SEE_OTHER);
    }
}
