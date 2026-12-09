<?php

namespace App\Controller;

use App\Contract\UserRoleEnum;
use App\Entity\School;
use App\Entity\SchoolSection;
use App\Entity\StudyLevel;
use App\Entity\User;
use App\Form\SchoolType;
use App\Entity\SchoolPeriod;
use App\Entity\SchoolPeriodSettings;
use App\Repository\SchoolRepository;
use App\Service\EmailGeneratorService;
use App\Service\ImageOptimizer;
use App\Service\Utils;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use App\Service\ImageOptimizerService;
use Doctrine\ORM\EntityManager;
use App\Service\OperationLogger;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

use App\Controller\Traits\CsrfProtectionTrait;
final class SchoolController extends AbstractController
{
    use CsrfProtectionTrait;
    private School $currentSchool;
    private SchoolSection $currentSection;
    private SessionInterface $session;
    private EntityManagerInterface $entityManager;
    private SchoolPeriod $currentPeriod;

    public function __construct(
        EntityManagerInterface $entityManager,
    ) {
        $this->entityManager = $entityManager;
        }
    
    #[Route('/school',name: 'app_school_index', methods: ['GET'])]
    public function index(
        SchoolRepository $schoolRepository,
        SessionInterface $session,
        EntityManagerInterface $entityManager
    ): Response
    {
        $this->denyAccessUnlessGranted('perm', 'schools.view');

        // Un non-superadmin ne voit que l'école de sa session en cours.
        if (!in_array('ROLE_SUPER_ADMIN', $this->getUser()->getRoles(), true)) {
            $currentSchool = $entityManager->getRepository(School::class)->find($session->get('school_id'));
            return $this->render('school/index.html.twig', [
                'schools' => $currentSchool ? [$currentSchool] : [],
            ]);
        }

        return $this->render('school/index.html.twig', [
            'schools' => $schoolRepository->findAll(),
        ]);
    }

    #[Route('/school/new', name: 'app_school_new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $entityManager,
        UserPasswordHasherInterface $passwordHasher,
        EmailGeneratorService $emailGenerator,
        ImageOptimizer $imageOptimizer,
        OperationLogger $operationLogger,
        SessionInterface $session
    ): Response {
        $this->denyAccessUnlessGranted('perm', 'schools.create');

        if ($request->isMethod('POST') && !$this->csrfValid($request)) {
            return $this->csrfFailureRedirect($request);
        }

        $school = new School();

        $this->session = $session;
        $this->currentSchool = $this->entityManager->getRepository(School::class)->find($this->session->get('school_id'));
        $this->currentPeriod = $this->entityManager->getRepository(SchoolPeriod::class)->find($this->session->get('period_id'));
        if ($request->isMethod('POST')) {
            $school->setName($request->request->get('name'));
            $school->setAcronym($request->request->get('acronym'));
            $school->setAddress($request->request->get('address'));
            $school->setContactName($request->request->get('contactName'));
            $school->setContactEmail($request->request->get('contactEmail'));
            $school->setContactPhone($request->request->get('contactPhone'));
            $school->setCreatedAt(new \DateTime());

            // Gestion du logo (optionnel)
            $logoFile = $request->files->get('logo');
            if ($logoFile) {
                // Supprimer l'ancien logo si présent (cas rare à la création, mais utile si tu réutilises ce code)
                if ($school->getLogo()) {
                    $oldLogoPath = $this->getParameter('kernel.project_dir') . '/public/uploads/logos/' . $school->getLogo();
                    if (file_exists($oldLogoPath)) {
                        unlink($oldLogoPath);
                    }
                }

                $logoName = uniqid() . '.' . $logoFile->guessExtension();
                $logoFile->move($this->getParameter('kernel.project_dir') . '/public/uploads/logos', $logoName);

                // Optimisation de l'image
                $imageOptimizer->optimize(
                    $this->getParameter('kernel.project_dir') . '/public/uploads/logos/' . $logoName
                );

                $school->setLogo($logoName);
            }

            $entityManager->persist($school);

            $entityManager->flush();

            // Log l'opération de création d'école
            $operationLogger->log(
                'CREATION ECOLE', // Type d'opération
                'SUCCESS',  // Statut
                'School',   // Nom de l'entité
                $school->getId(), // ID de l'entité
                null,       // Pas d'erreur
                [
                    'name' => $school->getName(),
                    'acronym' => $school->getAcronym(),
                    'contactEmail' => $school->getContactEmail(),
                    'school' => $school->getName(),
                    'period' => $this->currentPeriod->getName()
                ]
            );

            return $this->json([
                'status' => 'success',
                'message' => 'École créée avec succès.',
                'schoolId' => $school->getId(),
            ]);
        }

        return $this->render('school/new.html.twig', [
            'school' => $school
        ]);
    }

   
    #[Route('/school/{id}/edit', name: 'app_school_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, School $school, EntityManagerInterface $entityManager,ImageOptimizer $imageOptimizer, \App\Service\OperationLogger $operationLogger,SessionInterface $session): Response
    {
        $this->denyAccessUnlessGranted('perm', 'schools.edit');

        if ($request->isMethod('POST') && !$this->csrfValid($request)) {
            return $this->csrfFailureJson();
        }

        // Un non-superadmin ne peut opérer que sur l'école de sa session.
        if (!in_array('ROLE_SUPER_ADMIN', $this->getUser()->getRoles(), true)
            && $school->getId() !== (int) $session->get('school_id')) {
            throw $this->createAccessDeniedException('Vous ne pouvez modifier que l\'école en cours.');
        }

        $this->session=$session;
        $this->entityManager=$entityManager;
        $this->currentPeriod=$this->entityManager->getRepository(SchoolPeriod::class)->find($this->session->get('period_id'));
        $this->currentSchool=$this->entityManager->getRepository(School::class)->find($this->session->get('school_id'));
        if ($request->isMethod('POST')) {
            $school->setName($request->request->get('name'));
            $school->setAcronym($request->request->get('acronym'));
            $school->setAddress($request->request->get('address'));
            $school->setContactName($request->request->get('contactName'));
            $school->setContactEmail($request->request->get('contactEmail'));
            $school->setContactPhone($request->request->get('contactPhone'));

            // Modèle de bulletin par défaut de l'établissement (facultatif).
            $reportCardTemplateId = $request->request->get('reportCardTemplate');
            $school->setReportCardTemplate(
                $reportCardTemplateId
                    ? $entityManager->getRepository(\App\Entity\ReportCardTemplate::class)->find($reportCardTemplateId)
                    : null
            );

            // Gestion du logo (optionnel)
            $logoFile = $request->files->get('logo');
            if ($logoFile) {
                // Supprimer l'ancien logo si présent
                if ($school->getLogo()) {
                    $oldLogoPath = $this->getParameter('kernel.project_dir') . '/public/uploads/logos/' . $school->getLogo();
                    if (file_exists($oldLogoPath)) {
                        unlink($oldLogoPath);
                    }
                }

                $logoName = uniqid() . '.' . $logoFile->guessExtension();
                $logoFile->move($this->getParameter('kernel.project_dir') . '/public/uploads/logos', $logoName);

                // Optimisation de l'image
                $imageOptimizer->optimize(
                    $this->getParameter('kernel.project_dir') . '/public/uploads/logos/' . $logoName
                );

                $school->setLogo($logoName);
            }

            // Réglage annuel de la note de passage des bulletins (superadmin
            // uniquement) : upsert SchoolPeriodSettings(school, période).
            // « Vide » = suppression de la ligne (retour à « non définie »).
            if (in_array('ROLE_SUPER_ADMIN', $this->getUser()->getRoles(), true)) {
                $settingsPeriodId = $request->request->get('passingNotePeriod');
                if ($settingsPeriodId) {
                    $settingsPeriod = $entityManager->getRepository(SchoolPeriod::class)->find($settingsPeriodId);
                    if ($settingsPeriod) {
                        $settings = $entityManager->getRepository(SchoolPeriodSettings::class)
                            ->findOneBy(['school' => $school, 'period' => $settingsPeriod]);
                        $rawNote = $request->request->get('passingNote');
                        $note = ($rawNote !== null && $rawNote !== '') ? (int) $rawNote : null;
                        if ($note !== null && ($note < 10 || $note > 14)) {
                            return $this->json([
                                'status' => 'error',
                                'message' => 'Note de passage invalide (valeurs admises : 10 à 14).',
                            ], Response::HTTP_BAD_REQUEST);
                        }
                        if ($note === null) {
                            if ($settings) {
                                $entityManager->remove($settings);
                            }
                        } else {
                            if (!$settings) {
                                $settings = new SchoolPeriodSettings();
                                $settings->setSchool($school)->setPeriod($settingsPeriod);
                                $entityManager->persist($settings);
                            }
                            $settings->setPassingNote($note);
                        }
                    }
                }
            }

            $entityManager->flush();

            // Log l'opération de modification d'école
            $operationLogger->log(
                'MODIFICATION', // Type d'opération
                'SUCCESS',      // Statut
                'School',       // Nom de l'entité
                $school->getId(), // ID de l'entité
                null,           // Pas d'erreur
                [
                    'name' => $school->getName(),
                    'acronym' => $school->getAcronym(),
                    'contactEmail' => $school->getContactEmail(),
                    'school' => $school->getName(),
                    'period' => $this->currentPeriod->getName()
                ]
            );

            return $this->json([
                'status' => 'success',
                'message' => 'École mise à jour avec succès.',
            ]);
        }
        $schoolId=$request->get('id');
        $school= $entityManager->getRepository(School::class)->find($schoolId);

        // Réglages annuels existants (note de passage par période) — servent
        // à pré-remplir le bloc superadmin du formulaire.
        $periodPassingNotes = [];
        foreach ($entityManager->getRepository(SchoolPeriodSettings::class)->findBy(['school' => $school]) as $settings) {
            $periodId = $settings->getPeriod()?->getId();
            if ($periodId !== null) {
                $periodPassingNotes[$periodId] = $settings->getPassingNote();
            }
        }

        return $this->render('school/edit.html.twig', [
            'school' => $school,
            'reportCardTemplates' => $entityManager->getRepository(\App\Entity\ReportCardTemplate::class)->findBy([], ['name' => 'ASC']),
            'periods' => $entityManager->getRepository(SchoolPeriod::class)->findBy([], ['name' => 'DESC']),
            'periodPassingNotes' => $periodPassingNotes,
        ]);
    }

     #[Route('/school/{id}/delete', name: 'app_school_delete', methods: ['POST'])]
    public function delete(
        Request $request,
        School $school,
        EntityManagerInterface $entityManager,
        OperationLogger $operationLogger, // <-- Ajoute ceci
        SessionInterface $session
    ): Response
    {
        $this->denyAccessUnlessGranted('perm', 'schools.delete');

        // Un non-superadmin ne peut opérer que sur l'école de sa session.
        if (!in_array('ROLE_SUPER_ADMIN', $this->getUser()->getRoles(), true)
            && $school->getId() !== (int) $session->get('school_id')) {
            throw $this->createAccessDeniedException('Vous ne pouvez supprimer que l\'école en cours.');
        }

        // Contexte pour le journal (le handler ne l'initialisait pas).
        $this->entityManager = $entityManager;
        $this->currentPeriod = $entityManager->getRepository(SchoolPeriod::class)->find($session->get('period_id'));
        $this->currentSchool = $entityManager->getRepository(School::class)->find($session->get('school_id'));

        if ($this->isCsrfTokenValid('delete' . $school->getId(), $request->getPayload()->getString('_token'))) {
            $schoolId = $school->getId();
            $schoolName = $school->getName();

            $entityManager->remove($school);
            $entityManager->flush();

            // Log l'opération de suppression d'école
            $operationLogger->log(
                'SUPPRESSION D\'ÉCOLE '.$schoolName,         // Type d'opération
                'SUCCESS',             // Statut
                'School',              // Nom de l'entité
                $schoolId,             // ID de l'entité
                null,                  // Pas d'erreur
                ['name' => $schoolName, 'school' => $this->currentSchool->getName(), 'period' => $this->currentPeriod->getName()]
            );
        }

        return $this->redirectToRoute('app_school_index', [], Response::HTTP_SEE_OTHER);
    } 
}
