<?php

namespace App\Controller;

use App\Entity\School;
use App\Repository\SchoolRepository;
use App\Repository\SchoolPeriodRepository; // Ajout de l'importation
use App\Repository\StudiesTypeRepository; // Add this at the top if not already present
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Annotation\Route;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\ImageOptimizer; // à ajouter en haut
use App\Service\OperationLogger; // <-- Ajout ici
use App\Entity\SchoolStudyType;
use App\Repository\UserBaseConfigurationsRepository;
use App\Controller\Traits\CsrfProtectionTrait;
use Symfony\Component\Validator\Validator\ValidatorInterface;


class SchoolSwitchController extends AbstractController
{
    use CsrfProtectionTrait;

    #[Route('/choose-school', name: 'app_choose_school')]
    public function chooseSchool(
        SchoolRepository $schoolRepo,
        SchoolPeriodRepository $schoolPeriodRepository,
        StudiesTypeRepository $studiesTypeRepo, // <-- Add this
        Request $request,
        SessionInterface $session,
        EntityManagerInterface $em,
        UserBaseConfigurationsRepository $userConfigRepo
    ) {
        $user = $this->getUser();
        $roles = $user ? $user->getRoles() : [];

        if (in_array('ROLE_SUPER_ADMIN', $roles, true)) {
            // Le superadmin voit toutes les écoles.
            $schools = $schoolRepo->findAll();
        } elseif (in_array('ROLE_ADMIN', $roles, true)) {
            // Comportement hérité pour l'admin : toutes les écoles non admin-only.
            $schools = $schoolRepo->findBy(['adminOnly' => false]);
        } else {
            // Un utilisateur ne voit QUE les écoles auxquelles il est lié
            // (user.school_id + lignes user_base_configuration).
            $schools = [];
            $linkedIds = [];
            if ($user) {
                if ($user->getSchool()) {
                    $linkedIds[$user->getSchool()->getId()] = $user->getSchool();
                }
                foreach ($userConfigRepo->findByUser($user->getId()) as $config) {
                    if ($config->getSchool()) {
                        $linkedIds[$config->getSchool()->getId()] = $config->getSchool();
                    }
                }
                foreach ($linkedIds as $school) {
                    if (!$school->isAdminOnly()) {
                        $schools[] = $school;
                    }
                }
            }
        }
        $periods = $schoolPeriodRepository->findAll(); // Récupération des périodes scolaires
        $studytypes = $studiesTypeRepo->findAll();

        if ($request->isMethod('POST')) {
            if (!$this->csrfValid($request)) {
                $this->addFlash('danger', 'Jeton de sécurité invalide. Rechargez la page puis réessayez.');
                return $this->redirectToRoute('app_choose_school');
            }

            $schoolId = (int) $request->request->get('school_id');
            $periodId = (int) $request->request->get('period_id');

            // Le choix doit rester dans les écoles visibles pour cet utilisateur.
            $allowed = array_map(fn(School $s) => $s->getId(), $schools);
            if (!in_array('ROLE_SUPER_ADMIN', $roles, true) && !in_array('ROLE_ADMIN', $roles, true)
                && !in_array($schoolId, $allowed, true)) {
                $this->addFlash('danger', 'Vous ne pouvez pas accéder à cet établissement.');
                return $this->redirectToRoute('app_choose_school');
            }

            $session->set('school_id', $schoolId);
            $session->set('period_id', $periodId);
            $periodes = $schoolPeriodRepository->findBy(['enabled' => true]);
            foreach ($periodes as $period) {
                $period->setEnabled(false);
                $em->persist($period);
            }
            $period = $schoolPeriodRepository->find($periodId);
            if ($period) {
                $period->setEnabled(true);
                $em->persist($period);
            }
            // Met à jour lastAccesAt
            $school = $schoolRepo->find($schoolId);
            if ($school) {
                $school->setLastAccesAt(new \DateTime());
                $em->flush();
            }
            return $this->redirectToRoute('app_homepage');
        }


        return $this->render('school/choose.html.twig', [
            'schools' => $schools,
            'periods' => $periods, // Passage des périodes à la vue
            'studytypes' => $studytypes,
            'suggestion' => $schoolPeriodRepository->suggestNextName(),
        ]);
    }

    #[Route('/create-school', name: 'app_create_school', methods: ['POST'])]
    public function createSchool(
        Request $request,
        SchoolRepository $schoolRepo,
        EntityManagerInterface $em,
        ImageOptimizer $imageOptimizer,
        OperationLogger $operationLogger,
        StudiesTypeRepository $studiesTypeRepo
    ) {
        if (!$this->isGranted('perm', 'schools.create')) {
            return $this->json(['success' => false, 'message' => 'Accès refusé'], 403);
        }

        if (!$this->csrfValid($request)) {
            return $this->csrfFailureJson();
        }

        // Récupération des données du formulaire
        $name = $request->request->get('name');
        $acronym = $request->request->get('acronym');
        $address = $request->request->get('address');
        $contactName = $request->request->get('contactName');
        $contactEmail = $request->request->get('contactEmail');
        $contactPhone = $request->request->get('contactPhone');
        $logoFile = $request->files->get('logo');

        // Validation minimale
        if (!$name || !$acronym || !$address || !$contactName || !$contactEmail || !$contactPhone) {
            return $this->json(['success' => false, 'message' => 'Tous les champs sont obligatoires.']);
        }

        $school = new School();
        $school->setName($name);
        $school->setAcronym($acronym);
        $school->setAddress($address);
        $school->setContactName($contactName);
        $school->setContactEmail($contactEmail);
        $school->setContactPhone($contactPhone);
        $school->setCreatedAt(new \DateTime());

        // Gestion du logo (optionnel)
        if ($logoFile) {
            // Supprimer l'ancien logo si l'école existe déjà et a un logo
            if ($school->getLogo()) {
                $oldLogoPath = $this->getParameter('kernel.project_dir') . '/public/uploads/logos/' . $school->getLogo();
                if (file_exists($oldLogoPath)) {
                    unlink($oldLogoPath);
                }
            }
            $logoName = uniqid() . '.' . $logoFile->guessExtension();
            $logoFile->move($this->getParameter('kernel.project_dir') . '/public/uploads/logos', $logoName);

            // Optimisation de l'image
            $imageOptimizer->optimize($this->getParameter('kernel.project_dir') . '/public/uploads/logos/' . $logoName);

            $school->setLogo($logoName);
        }

        // Génération d'un numéro unique pour l'école
        do {
            $schoolNumber = $acronym . random_int(100000, 999999);
            $existing = $schoolRepo->findOneBy(['schoolNumber' => $schoolNumber]);
        } while ($existing);

        $school->setSchoolNumber($schoolNumber);

        $em->persist($school);
        $em->flush();

        // Enregistrement des types d'enseignement
        $studytypeIds = $request->request->all('studytypeid');
        foreach ($studytypeIds as $studytypeId) {
            $studiesType = $studiesTypeRepo->find($studytypeId);
            if ($studiesType) {
                $schoolStudyType = new SchoolStudyType();
                $schoolStudyType->setSchool($school);
                $schoolStudyType->setStudiesType($studiesType);
                $em->persist($schoolStudyType);
            }
        }
        $em->flush();

        // La licence couvre l'INSTALLATION entière : aucune licence par école.
        // L'activation se fait sur la page Licence (app_licence_index).

        // Enregistrement du log APRÈS toutes les opérations
        $operationLogger->log(
            'Création d\'une école',
            'success',
            'School',
            $school->getId(),
            null,
            [
                'schoolNumber' => $school->getSchoolNumber(),
                'name' => $school->getName(),
                'studytypes' => $studytypeIds
            ]
        );

        return $this->json(['success' => true, 'school_id' => $school->getId()]);
    }

    #[Route('/create-period', name: 'period_create', methods: ['POST'])]
    public function createPeriod(
        Request $request,
        EntityManagerInterface $em,
        OperationLogger $operationLogger, // <-- Ajout ici
        SchoolPeriodRepository $periodRepository,
        ValidatorInterface $validator
    ) {
        if (!$this->isGranted('perm', 'periods.create')) {
            return $this->json(['success' => false, 'message' => 'Accès refusé'], 403);
        }

        if (!$this->csrfValid($request)) {
            return $this->csrfFailureJson();
        }

        $name = trim((string) $request->request->get('name'));
        $enabled = $request->request->get('enabled', 0);

        if ($name === '') {
            return $this->json(['success' => false, 'message' => "Le nom de l'année scolaire est obligatoire."]);
        }

        $period = new \App\Entity\SchoolPeriod();
        $period->setName($name);
        $period->setEnabled((bool)$enabled);

        $violations = $validator->validate($period);
        if (count($violations) > 0) {
            $messages = [];
            foreach ($violations as $violation) {
                $messages[] = $violation->getMessage();
            }
            return $this->json(['success' => false, 'message' => implode(' ', $messages)]);
        }

        $expected = $periodRepository->getExpectedNextName();
        if ($expected !== null && $name !== $expected) {
            return $this->json(['success' => false, 'message' => sprintf(
                'La nouvelle période doit être « %s », successeure directe de la dernière période existante.',
                $expected
            )]);
        }

        $period->setPreviousPeriod($periodRepository->findLatest());
        $em->persist($period);
        try {
            $em->flush();
        } catch (\Exception $e) {
            return $this->json(['success' => false, 'message' => 'Cette période scolaire existe déjà ou une erreur est survenue.']);
        }

        $operationLogger->log(
            'Création d\'une année scolaire',
            'success',
            'SchoolPeriod',
            $period->getId(),
            null,
            ['name' => $period->getName(), 'previous' => $period->getPreviousPeriod()?->getName()]
        );

        return $this->json(['success' => true, 'period_id' => $period->getId()]);
    }
}
