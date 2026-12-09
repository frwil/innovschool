<?php

namespace App\Controller;

use App\Contract\GenderEnum;
use App\Entity\ClassOccurence;
use App\Entity\SchoolClassPeriod;
use App\Entity\SchoolClassSubject;
use App\Entity\SchoolPeriod;
use App\Entity\StudentClass;
use App\Entity\StudyLevel;
use App\Entity\User;
use App\Entity\UserStatusHistory;
use App\Form\UserType; // Ensure this class exists in the App.Form namespace
use App\Service\UserManager;
use App\Entity\UserBaseConfiguration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Filesystem\Filesystem;
use App\Service\ImageOptimizer;
use Symfony\Component\HttpFoundation\StreamedResponse;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use App\Entity\School;
use App\Entity\SchoolClassPaymentModal;
use App\Entity\SchoolClassAdmissionPayment;
use App\Service\StringHelper;
use App\Service\OperationLogger;
use App\Service\AccessRightsService;
use App\Service\StudentStatusService;
use App\Service\ModuleManager;
use App\Service\PermissionCatalog;
use App\Entity\AdmissionReductions;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use App\Controller\Traits\CsrfProtectionTrait;

#[Route('/users')]
final class UserController extends AbstractController
{
    use CsrfProtectionTrait;
    private ImageOptimizer $imageOptimizer;
    private SchoolPeriod $currentPeriod;
    private School $currentSchool;
    private SessionInterface $session;
    private EntityManagerInterface $entityManager;
    private UserPasswordHasherInterface $userPasswordHasher;
    private $sectionRepository;
    private PermissionCatalog $catalog;
    private ModuleManager $moduleManager;

    public function __construct(
        UserPasswordHasherInterface $userPasswordHasher,
        \App\Repository\StudyLevelRepository $sectionRepository,
        PermissionCatalog $catalog,
        ModuleManager $moduleManager,
    ) {
        $this->userPasswordHasher = $userPasswordHasher;
        $this->imageOptimizer = new ImageOptimizer();
        $this->sectionRepository = $sectionRepository;
        $this->catalog = $catalog;
        $this->moduleManager = $moduleManager;
    }

    /** @return list<string> catégories dont le module est désactivé (gel) */
    private function getFrozenCategories(): array
    {
        $frozen = [];
        foreach (PermissionCatalog::MODULE_CATEGORIES as $category) {
            if (!$this->moduleManager->isEnabled($category)) {
                $frozen[] = $category;
            }
        }

        return $frozen;
    }

    #[Route('/student', name: 'app_student_index', methods: ['GET'])]
    public function studentIndex(
        EntityManagerInterface $entityManager,
        Request $request,
        SessionInterface $session,
        StudentStatusService $studentStatusService
    ): Response {
        $this->denyAccessUnlessGranted('perm', 'students.view');

        $this->session = $session;
        $this->entityManager = $entityManager;
        $this->currentSchool = $this->entityManager->getRepository(School::class)->find($this->session->get('school_id'));
        $this->currentPeriod = $this->entityManager->getRepository(SchoolPeriod::class)->find($this->session->get('period_id'));

        /** @var \App\Entity\User */
        $currentUser = $this->getUser();


        $period = $this->currentPeriod;
        $classId = $request->query->get('classId');
        $status = $request->query->get('status', 'all');
        if (!in_array($status, ['all', 'active', 'disabled'], true)) {
            $status = 'all';
        }
        $classes = $entityManager->getRepository(SchoolClassPeriod::class)->findBy(['school' => $this->currentSchool, 'period' => $period]);
        $students = $entityManager->getRepository(StudentClass::class)
            ->findBy(['schoolClassPeriod' => $classes]);

        // Liste ordonnée par classe puis par nom (le DataTable trie par défaut
        // sur la colonne Classe pour conserver cet ordre).
        usort($students, function (StudentClass $a, StudentClass $b) {
            $classA = $a->getSchoolClassPeriod()?->getClassOccurence()?->getName() ?? '';
            $classB = $b->getSchoolClassPeriod()?->getClassOccurence()?->getName() ?? '';
            $byClass = strnatcasecmp($classA, $classB);
            if ($byClass !== 0) {
                return $byClass;
            }
            return strnatcasecmp($a->getStudent()?->getFullName() ?? '', $b->getStudent()?->getFullName() ?? '');
        });

        // Filtre par statut : actif / désactivé scopé par la période de la
        // classe (même règle que les exports et les bulletins).
        if ($status !== 'all') {
            $students = array_filter($students, function (StudentClass $studentClass) use ($studentStatusService, $status) {
                $student = $studentClass->getStudent();
                $schoolClassPeriod = $studentClass->getSchoolClassPeriod();
                if ($student === null || $schoolClassPeriod === null) {
                    return $status === 'disabled';
                }
                $active = $studentStatusService->isActiveIn($student, $schoolClassPeriod);
                return $status === 'active' ? $active : !$active;
            });
        }

        $genders = GenderEnum::cases();
        $selClass = null;
        if ($classId) {
            $selClass = $entityManager->getRepository(SchoolClassPeriod::class)->find($classId);
        }

        return $this->render('user/index.student.html.twig', [
            'classes' => $classes,
            'students' => $students,
            'genders' => $genders,
            'selClass' => $selClass ? $selClass->getClassOccurence()->getName() ?? null : $selClass,
            'status' => $status,
        ]);
    }

    #[Route('/student/new', name: 'app_student_new', methods: ['POST'])]
    public function new(SessionInterface $session, Request $request, EntityManagerInterface $entityManager, OperationLogger $operationLogger): JsonResponse
    {
        if (!$this->isGranted('perm', 'students.create')) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        if ($request->isMethod('POST') && !$this->csrfValid($request)) {
            return $this->csrfFailureRedirect($request);
        }

        $this->session = $session;
        $this->entityManager = $entityManager;
        $this->currentSchool = $this->entityManager->getRepository(School::class)->find($this->session->get('school_id'));
        $this->currentPeriod = $this->entityManager->getRepository(SchoolPeriod::class)->find($this->session->get('period_id'));
        $name = $request->request->get('lastName');
        $schoolClassId = $request->request->get('schoolClassPeriod');
        $parentPhone = $request->request->get('parentPhone');
        $parentName = $request->request->get('parentName');
        $parentType = $request->request->get('parentType');
        $tutorId = $request->request->get('tutor_id');
        $isRepeating = $request->request->get('isRepeating');
        $gender = $request->request->get('gender');
        $tutorGender = $request->request->get('parentGender');
        // Récupération du fichier photo
        /** @var UploadedFile|null $photoFile */
        $photoFile = $request->files->get('photo');

        // Détection d'un ancien élève (départ puis retour dans l'établissement) :
        // un nom complet ou un matricule national déjà connu ne doit pas aboutir
        // à un doublon de compte. La création est refusée (409) et la
        // réhabilitation proposée ; « Créer quand même » passe avec force=1
        // (homonymes réels).
        $natRegNumber = $request->request->get('natRegNumber') ?: $request->request->get('nationalRegistrationNumber');
        if ($request->request->get('force') !== '1') {
            $duplicates = [];
            if ($natRegNumber) {
                foreach ($entityManager->getRepository(User::class)->findBy(['nationalRegistrationNumber' => $natRegNumber]) as $existing) {
                    if (in_array('ROLE_STUDENT', $existing->getRoles())) {
                        $duplicates[$existing->getId()] = $existing;
                    }
                }
            }
            if (trim((string) $name) !== '') {
                $sameName = $entityManager->getRepository(User::class)->createQueryBuilder('u')
                    ->where('LOWER(u.fullName) = :name')
                    ->setParameter('name', mb_strtolower(trim($name)))
                    ->getQuery()
                    ->getResult();
                foreach ($sameName as $existing) {
                    if (in_array('ROLE_STUDENT', $existing->getRoles())) {
                        $duplicates[$existing->getId()] = $existing;
                    }
                }
            }
            if ($duplicates) {
                $candidates = array_map(fn($existing) => $this->studentCandidate($existing, $entityManager), array_values($duplicates));
                return new JsonResponse([
                    'status' => 'duplicate',
                    'message' => 'Un ancien élève correspondant existe déjà. Réhabilitez-le plutôt que de créer un doublon.',
                    'candidates' => $candidates,
                ], 409);
            }
        }

        $regNumber = trim((string) $request->request->get('registrationNumber'));
        if ($regNumber !== '') {
            // Matricule fourni : contrôle d'unicité.
            $checkRegNumber = $entityManager->getRepository(User::class)->findOneBy(['registrationNumber' => $regNumber]);
            if ($checkRegNumber) {
                return $this->json(['status' => 'error', 'message' => 'Ce matricule est déjà utilisé.'], 409);
            }
        } else {
            // Sinon génération automatique
            $regNumber = $this->currentSchool->getAcronym() . 'E' . rand(1000, 9999);
            $checkRegNumber = $entityManager->getRepository(User::class)->findOneBy(['registrationNumber' => $regNumber]);
            // Si le numéro d'enregistrement existe déjà, on en génère un nouveau
            while ($checkRegNumber) {
                $regNumber = $this->currentSchool->getAcronym() . 'E' . rand(1000, 9999);
                $checkRegNumber = $entityManager->getRepository(User::class)->findOneBy(['registrationNumber' => $regNumber]);
            }
        }
        if (!$tutorId) {
            // Si aucun tuteur n'est sélectionné, on crée un nouvel utilisateur pour le parent
            $tutor = new User();
            $tutor->setPhone($parentPhone);
            $tutor->setFullName($parentName ?: 'Parent inconnu');
            $tutor->setRoles(['ROLE_TUTOR']);
            $tutor->setSchool($this->currentSchool);
            $tutor->setResetPassword(true); // Oblige le parent à changer son mot de passe à la première connexion
            $tutor->setInfos(json_encode([
                'type' => $parentType,
            ]));
            $tutorRegNumber = $this->currentSchool->getAcronym() . 'P' . rand(1000, 9999);
            $checkTutorRegNumber = $entityManager->getRepository(User::class)->findOneBy(['registrationNumber' => $tutorRegNumber]);
            // Si le numéro d'enregistrement du tuteur existe déjà, on en génère un nouveau
            while ($checkTutorRegNumber) {
                $tutorRegNumber = $this->currentSchool->getAcronym() . 'P' . rand(1000, 9999);
                $checkTutorRegNumber = $entityManager->getRepository(User::class)->findOneBy(['registrationNumber' => $tutorRegNumber]);
            }
            $tutor->setRegistrationNumber($tutorRegNumber);
            $tutor->setNationalRegistrationNumber($request->request->get('parentNationalRegistrationNumber') ?: null);
            $tutorEmail = str_replace(' ', '.', strtolower($parentName)) . rand(1000, 9999) . '@parent.local';
            $checkTutorEmail = $entityManager->getRepository(User::class)->findOneBy(['username' => $tutorEmail]);
            while ($checkTutorEmail) {
                $tutorEmail = str_replace(' ', '.', strtolower($parentName)) . rand(1000, 9999) . '@parent.local';
                $checkTutorEmail = $entityManager->getRepository(User::class)->findOneBy(['username' => $tutorEmail]);
            }
            // Use a default password directly if Utils::getDefaultPassword() is not available
            $tutor->setPassword($this->userPasswordHasher->hashPassword($tutor, '000000'));
            $tutor->setUsername($tutorEmail);
            $tutor->setGender(\App\Contract\GenderEnum::fromAny($tutorGender));
            $entityManager->persist($tutor);
        }

        // Validation simple
        if (!$name || !$schoolClassId) {
            return $this->json(['status' => 'error', 'message' => 'Champs obligatoires manquants.'], 400);
        }

        // Génération automatique de l'email
        $email = str_replace(' ', '.', strtolower($name)) . rand(1000, 9999) . '@eleve.local';
        $checkEmail = $entityManager->getRepository(User::class)->findOneBy(['username' => $email]);
        while ($checkEmail) {
            $email = str_replace(' ', '.', strtolower($name)) . rand(1000, 9999) . '@eleve.local';
            $checkEmail = $entityManager->getRepository(User::class)->findOneBy(['username' => $email]);
        }

        // Création de l'élève
        $user = new User();
        $user->setFullName($name);
        $user->setEmail($email);
        $user->setRoles(['ROLE_STUDENT']);
        $user->setPhone($request->request->get('phone'));
        $user->setAddress($request->request->get('address'));
        $user->setSchool($this->currentSchool);
        $user->setUsername($email);
        $user->setEmail($email);
        $birthDate = $request->request->get('birthDate') ?: $request->request->get('dateOfBirth');
        if ($birthDate) {
            $user->setDateOfBirth(new \DateTime($birthDate));
        }
        $user->setPlaceOfBirth($request->request->get('birthPlace') ?: ($request->request->get('placeOfBirth') ?: null));
        $user->setResetPassword(true); // Oblige l'utilisateur à changer son mot de passe à la première connexion
        $user->setRegistrationNumber($regNumber);
        $user->setPassword($this->userPasswordHasher->hashPassword($user, '111111')); // Mot de passe vide, à changer par l'utilisateur
        $user->setNationalRegistrationNumber($natRegNumber ?: null);
        $user->setInfos(json_encode([
            'isRepeating' => (bool)$isRepeating,
            'tutorId' => $tutorId,
            'parentType' => $parentType,
        ]));
        $user->setGender(\App\Contract\GenderEnum::fromAny($gender));
        // Si un tuteur est sélectionné, on le lie à l'élève
        if ($tutorId) {
            $tutor = $entityManager->getRepository(User::class)->find($tutorId);
            if ($tutor) {
                $user->setTutor($tutor);
            } else {
                return $this->json(['status' => 'error', 'message' => 'Tuteur non trouvé.'], 404);
            }
        } else {
            // Si pas de tuteur, on lie l'élève au parent créé
            $user->setTutor($tutor);
        }
        if ($photoFile) {
            $uploadsDir = $this->getParameter('kernel.project_dir') . '/public/uploads/';
            $filesystem = new Filesystem();

            // Suppression de l'ancienne photo si elle existe
            if ($user->getPhoto()) {
                $oldPhotoPath = $uploadsDir . $user->getPhoto();
                if ($filesystem->exists($oldPhotoPath)) {
                    $filesystem->remove($oldPhotoPath);
                }
            }

            // Génération d'un nom de fichier unique
            $newFilename = uniqid('student_', true) . '.' . $photoFile->guessExtension();

            // Déplacement du fichier uploadé
            $photoFile->move($uploadsDir, $newFilename);

            $this->imageOptimizer->optimize($uploadsDir . $newFilename);

            // Enregistrement du nom de fichier dans l'entité
            $user->setPhoto($newFilename);
        }

        $period = $this->currentPeriod;

        // Affectation à la classe
        $schoolClassPeriod = $entityManager->getRepository(\App\Entity\SchoolClassPeriod::class)->find($schoolClassId);
        if ($schoolClassPeriod) {
            $studentClass = new StudentClass();
            $studentClass->setStudent($user);
            $studentClass->setSchoolClassPeriod($schoolClassPeriod);
            $entityManager->persist($studentClass);
        }

        // Stocke la valeur sur l'entité élève
        $user->setRepeated((bool)$isRepeating);

        $entityManager->persist($user);
        try{
            $entityManager->flush();
            // Log the operation
            $operationLogger->log(
                'Enregistrement de l\'élève ' . $user->getFullName(),
                'INFO',
                'User',
                $user->getId(),
                null,
                [
                    'school' => $this->currentSchool->getId(),
                    'period' => $this->currentPeriod->getId()
                ]
            );
        } catch (\Exception $e) {
            // log the error
            $operationLogger->log(
                'Erreur lors de la création de l\'utilisateur ' . $user->getFullName(),
                'ERROR',
                'User',
                $user->getId(),
                $e->getMessage(),
                [
                    'school' => $this->currentSchool->getId(),
                    'period' => $this->currentPeriod->getId()
                ]
            );
            return $this->json(['status' => 'error', 'message' => 'Erreur lors de la création de l\'élève.'], 500);
        }

        $this->addFlash('success', 'Élève enregistré avec succès.');
        return $this->json(['status' => 'success', 'message' => 'Élève enregistré avec succès.']);
    }

    /**
     * Profil personnel : chaque utilisateur met à jour ses informations de
     * base (nom, email, téléphone, adresse, mot de passe). Les droits
     * d'accès (rôles/permissions) ne sont JAMAIS lus depuis ce formulaire,
     * même si des champs étaient injectés — ils restent du ressort de
     * l'administration (cahier des charges, phase D).
     */
    #[Route('/profil', name: 'app_profile', methods: ['GET', 'POST'])]
    public function profile(Request $request, EntityManagerInterface $entityManager): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        if ($request->isMethod('POST')) {
            try {
                if (!$this->isCsrfTokenValid('profile_edit', (string) $request->request->get('_token'))) {
                    throw new \InvalidArgumentException('Session expirée : rechargez le formulaire et réessayez.');
                }

                $fullName = trim((string) $request->request->get('fullname'));
                $email    = strtolower(trim((string) $request->request->get('email')));
                $phone    = trim((string) $request->request->get('phone'));
                $address  = trim((string) $request->request->get('address'));

                if ($fullName === '' || $email === '') {
                    throw new \InvalidArgumentException('Nom complet et email sont requis.');
                }
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new \InvalidArgumentException('Adresse email invalide.');
                }
                $existing = $entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
                if ($existing && $existing->getId() !== $user->getId()) {
                    throw new \InvalidArgumentException('Cet email est déjà utilisé par un autre compte.');
                }

                // Changement de mot de passe : traité seulement si au moins un
                // des trois champs est rempli (sinon le mot de passe est conservé).
                $current = (string) $request->request->get('current_password');
                $new     = (string) $request->request->get('new_password');
                $confirm = (string) $request->request->get('new_password_confirm');
                if ($current !== '' || $new !== '' || $confirm !== '') {
                    if (!$this->userPasswordHasher->isPasswordValid($user, $current)) {
                        throw new \InvalidArgumentException('Mot de passe actuel incorrect.');
                    }
                    if (strlen($new) < 8 || $new !== $confirm) {
                        throw new \InvalidArgumentException('Le nouveau mot de passe doit faire au moins 8 caractères et être identique dans les deux champs.');
                    }
                    $user->setPassword($this->userPasswordHasher->hashPassword($user, $new));
                }

                $user->setFullName(strtoupper($fullName));
                $user->setEmail($email);
                $user->setUsername($email);
                $user->setPhone($phone !== '' ? $phone : null);
                $user->setAddress($address !== '' ? $address : null);
                $entityManager->flush();

                $this->addFlash('success', 'Profil mis à jour.');
                return $this->redirectToRoute('app_profile');
            } catch (\InvalidArgumentException $e) {
                $this->addFlash('danger', $e->getMessage());
            }
        }

        return $this->render('user/profile.html.twig', [
            'user' => $user,
        ]);
    }

    #[Route('/user/{id}/show', name: 'app_user_show_by_id', methods: ['GET'])]
    public function showById(SessionInterface $session, User $user, EntityManagerInterface $entityManager): Response
    {
        // Distinction population / comptes (même logique que manageEdit) :
        // la fiche d'un élève se voit avec students.view, celle d'un
        // enseignant avec teachers.view, sans exiger users.view.
        $populationView = false;
        if (in_array('ROLE_STUDENT', $user->getRoles(), true)) {
            $populationView = $this->isGranted('perm', 'students.view');
        } elseif (in_array('ROLE_TEACHER', $user->getRoles(), true)) {
            $populationView = $this->isGranted('perm', 'teachers.view');
        }
        if (!$this->isGranted('perm', 'users.view') && !$populationView) {
            throw $this->createAccessDeniedException('Accès refusé.');
        }

        $this->session = $session;
        $this->entityManager = $entityManager;
        $this->currentSchool = $this->entityManager->getRepository(School::class)->find($this->session->get('school_id'));
        $this->currentPeriod = $this->entityManager->getRepository(SchoolPeriod::class)->find($this->session->get('period_id'));
        $period = $this->currentPeriod;
        $userClass = [];
        $classes = $entityManager->getRepository(SchoolClassPeriod::class)->findBy(['period' => $period, 'school' => $this->currentSchool]);
        if (in_array('ROLE_TEACHER', $user->getRoles())) {
            $teacherClass = $entityManager->getRepository(SchoolClassSubject::class)->findOneBy(['teacher' => $user, 'schoolClassPeriod' => $classes]);
            if ($teacherClass) {
                foreach ($teacherClass as $teacherC) {
                    if ($teacherC->getPeriod() === $period) {
                        $userClass[] = $teacherC;
                    }
                }
            }
        } elseif (in_array('ROLE_STUDENT', $user->getRoles())) {
            $userClass = $entityManager->getRepository(StudentClass::class)->findOneBy(['student' => $user, 'schoolClassPeriod' => $classes]);
        }
        $currentUserClass = $userClass ? $userClass->getSchoolClassPeriod() : [];
        $parentInfos = $user->getTutor() ? json_decode($user->getTutor()->getInfos(), true) : null;
        return $this->render('user/show.html.twig', [
            'user' => $user,
            'currentClass' => $currentUserClass,
            'classes' => $classes,
            'parentInfos' => $parentInfos,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_user_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, User $user, EntityManagerInterface $entityManager): Response
    {
        $this->denyAccessUnlessGranted('perm', 'users.edit');

        $form = $this->createForm(UserType::class, $user);
        $form->handleRequest($request);



        return $this->render('user/edit.html.twig', [
            'user' => $user,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_user_delete', methods: ['POST'])]
    public function delete(Request $request, User $user, EntityManagerInterface $entityManager, OperationLogger $operationLogger, SessionInterface $session, \Doctrine\Persistence\ManagerRegistry $doctrine): Response
    {
        $this->denyAccessUnlessGranted('perm', 'users.delete');

        $user_role = in_array('ROLE_STUDENT', $user->getRoles()) ? 'student' : (in_array('ROLE_TEACHER', $user->getRoles()) ? 'teacher' : 'admin');
        if ($this->isCsrfTokenValid('delete' . $user->getId(), $request->getPayload()->getString('_token'))) {
            $session = $session;
            $this->entityManager = $entityManager;
            $this->currentSchool = $this->entityManager->getRepository(School::class)->find($session->get('school_id'));
            $this->currentPeriod = $this->entityManager->getRepository(SchoolPeriod::class)->find($session->get('period_id'));
            
            $entityManager->remove($user);
            try{
                $entityManager->flush();
                $this->addFlash('success', 'Utilisateur supprimé avec succès.');
                // Log the operation
                $operationLogger->log(
                    'Suppression de l\'utilisateur ' . $user->getFullName(),
                    'INFO',
                    'User',
                    $user->getId(),
                    null,
                    ['school' => $this->currentSchool->getId(), 'period' => $this->currentPeriod->getId()]
                );
                return $this->redirectToRoute($user_role == 'student' ? 'app_student_index' : 'app_teacher_index', [], Response::HTTP_SEE_OTHER);
            }catch (\Exception $e) {
                if (!$this->entityManager->isOpen()) {
                    $this->entityManager = $doctrine->resetManager();
                }
                // Log the error
                $operationLogger->log(
                    'Erreur lors de la suppression de l\'utilisateur ' . $user->getFullName(),
                    'ERROR',
                    'User',
                    $user->getId(),
                    $e->getMessage(),
                    ['school' => $this->currentSchool->getId(), 'period' => $this->currentPeriod->getId()]
                );
                // cas de l'erreur 1451
                if ($e->getCode() === 1451) {
                    $this->addFlash('danger', 'Cet '.($user_role=='student' ? 'élève' : 'enseignant').' ne peut pas être supprimé car il est lié à d\'autres entités. Veuillez d\'abord dissocier cet utilisateur des entités associées : Paiements, Classes, Notes, etc.');
                }else {
                    $this->addFlash('danger', 'Erreur lors de la suppression de l\'utilisateur : ' . $e->getMessage());
                }
                return $this->redirectToRoute($user_role == 'student' ? 'app_student_index' : 'app_teacher_index', [], Response::HTTP_SEE_OTHER);
            }
        }else{
            $this->addFlash('danger', 'Token CSRF invalide. Veuillez réessayer.');
            return $this->redirectToRoute($user_role == 'student' ? 'app_student_index' : 'app_teacher_index', [], Response::HTTP_SEE_OTHER);
        }
    }

    #[Route('/user/manage', name: 'app_user_manage')]
    public function manage(Request $request, EntityManagerInterface $entityManager, AccessRightsService $accessRightsService): Response
    {
        // NB : un subject string de #[IsGranted] serait lu comme un nom
        // d'argument de contrôleur (Symfony 6.4) → check en corps de méthode.
        $this->denyAccessUnlessGranted('perm', 'users.view');

        $actor = $this->getUser();
        assert($actor instanceof User);

        $isSuperAdmin = in_array('ROLE_SUPER_ADMIN', $actor->getRoles(), true);
        $showTrash = $isSuperAdmin && (bool) $request->query->get('trash');

        // Utilisateurs actifs (soft-delete exclu) ; corbeille réservée au superadmin.
        $users = $entityManager->getRepository(User::class)->findActive();
        $deletedUsers = $showTrash ? $entityManager->getRepository(User::class)->findDeleted() : [];

        if (in_array('ROLE_SUPER_ADMIN', $actor->getRoles())) {
            // Récupérer les sections et les classes depuis la base de données
            $sections = $entityManager->getRepository(StudyLevel::class)->findAll();
            $classes = $entityManager->getRepository(SchoolClassPeriod::class)->findAll();
        } else {
            $user = $this->getUser();
            $config = $entityManager->getRepository(UserBaseConfiguration::class)->findBy(['user' => $user]);
            // Sans configuration (ou liste vide) : toutes les sections et classes.
            $sectionIds = (count($config) > 0 && count($config[0]->getSectionList()) > 0)
                ? $config[0]->getSectionList()
                : array_map(fn($sl) => $sl->getId(), $entityManager->getRepository(StudyLevel::class)->findAll());
            $classIds = (count($config) > 0 && count($config[0]->getClassList()) > 0)
                ? $config[0]->getClassList()
                : array_map(fn($sc) => $sc->getId(), $entityManager->getRepository(SchoolClassPeriod::class)->findAll());
            $sections = $entityManager->getRepository(StudyLevel::class)->findBy(['id' => $sectionIds]);
            $classes = $entityManager->getRepository(SchoolClassPeriod::class)->findBy(['id' => $classIds]);
        }

        return $this->render('user/manage.html.twig', [
            'users' => $users,
            'deleted_users' => $deletedUsers,
            'show_trash' => $showTrash,
            'is_super_admin' => $isSuperAdmin,
            'sections' => $sections,
            'classes' => $classes,
            'assignable_roles' => $accessRightsService->getAssignableRoles($actor),
            'can_assign_roles' => $accessRightsService->canAssignRoles($actor),
            'permissions_by_category' => $this->catalog->getPermissions(),
            'category_labels' => $this->catalog->getCategoryLabels(),
            'frozen_categories' => $this->getFrozenCategories(),
        ]);
    }

    #[Route('/user/{id}/soft-delete', name: 'app_user_soft_delete', methods: ['POST'])]
    public function softDelete(int $id, Request $request, EntityManagerInterface $entityManager, AccessRightsService $accessRightsService, OperationLogger $operationLogger, SessionInterface $session): Response
    {
        $this->denyAccessUnlessGranted('perm', 'users.delete');

        if (!$this->isCsrfTokenValid('user_delete', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Token CSRF invalide.');
            return $this->redirectToRoute('app_user_manage');
        }

        $actor = $this->getUser();
        assert($actor instanceof User);

        $user = $entityManager->getRepository(User::class)->find($id);
        if (!$user) {
            $this->addFlash('danger', 'Utilisateur introuvable.');
            return $this->redirectToRoute('app_user_manage');
        }
        if ($user->getId() === $actor->getId()) {
            $this->addFlash('danger', 'Vous ne pouvez pas supprimer votre propre compte.');
            return $this->redirectToRoute('app_user_manage');
        }
        if ($accessRightsService->isLastSuperAdmin($user)) {
            $this->addFlash('danger', 'Impossible de supprimer le dernier super-administrateur.');
            return $this->redirectToRoute('app_user_manage');
        }
        if ($user->isDeleted()) {
            $this->addFlash('info', 'Cet utilisateur est déjà supprimé.');
            return $this->redirectToRoute('app_user_manage');
        }

        $user->setDeletedAt(new \DateTime());
        $entityManager->flush();

        $operationLogger->log(
            'Suppression (soft-delete) de l\'utilisateur ' . $user->getFullName(),
            'INFO', 'User', $user->getId(), null,
            ['school' => $session->get('school_id'), 'period' => $session->get('period_id')]
        );

        $this->addFlash('success', sprintf('Utilisateur « %s » supprimé (réversible depuis la corbeille du super-administrateur).', $user->getFullName()));
        return $this->redirectToRoute('app_user_manage');
    }

    #[Route('/user/{id}/restore', name: 'app_user_restore', methods: ['POST'])]
    public function restore(int $id, Request $request, EntityManagerInterface $entityManager, OperationLogger $operationLogger, SessionInterface $session): Response
    {
        // Un admin peut annuler sa propre suppression (undo), la corbeille
        // elle-même reste réservée au superadmin.
        $this->denyAccessUnlessGranted('perm', 'users.delete');

        if (!$this->isCsrfTokenValid('user_restore', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Token CSRF invalide.');
            return $this->redirectToRoute('app_user_manage');
        }

        $user = $entityManager->getRepository(User::class)->find($id);
        if (!$user) {
            $this->addFlash('danger', 'Utilisateur introuvable.');
            return $this->redirectToRoute('app_user_manage');
        }
        if (!$user->isDeleted()) {
            $this->addFlash('info', 'Cet utilisateur n\'est pas supprimé.');
            return $this->redirectToRoute('app_user_manage');
        }

        $user->setDeletedAt(null);
        $entityManager->flush();

        $operationLogger->log(
            'Restauration de l\'utilisateur ' . $user->getFullName(),
            'INFO', 'User', $user->getId(), null,
            ['school' => $session->get('school_id'), 'period' => $session->get('period_id')]
        );

        $this->addFlash('success', sprintf('Utilisateur « %s » restauré.', $user->getFullName()));
        return $this->redirectToRoute('app_user_manage', ['trash' => 1]);
    }

    #[Route('/user/{id}/hard-delete', name: 'app_user_hard_delete', methods: ['POST'])]
    public function hardDelete(int $id, Request $request, EntityManagerInterface $entityManager): Response
    {
        // Suppression réelle : réservée au superadmin (cahier des charges).
        $actor = $this->getUser();
        if (!$actor instanceof User || !in_array('ROLE_SUPER_ADMIN', $actor->getRoles(), true)) {
            throw $this->createAccessDeniedException('Suppression définitive réservée au super-administrateur.');
        }

        if (!$this->isCsrfTokenValid('user_hard_delete', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Token CSRF invalide.');
            return $this->redirectToRoute('app_user_manage');
        }

        $user = $entityManager->getRepository(User::class)->find($id);
        if (!$user) {
            $this->addFlash('danger', 'Utilisateur introuvable.');
            return $this->redirectToRoute('app_user_manage');
        }
        if ($user->getId() === $actor->getId()) {
            $this->addFlash('danger', 'Vous ne pouvez pas supprimer votre propre compte.');
            return $this->redirectToRoute('app_user_manage');
        }
        if (!$user->isDeleted()) {
            $this->addFlash('info', 'Supprimez d\'abord l\'utilisateur (suppression réversible), puis purgez-le depuis la corbeille.');
            return $this->redirectToRoute('app_user_manage');
        }

        try {
            $entityManager->remove($user);
            $entityManager->flush();
            $this->addFlash('success', 'Utilisateur supprimé définitivement.');
        } catch (\Throwable $e) {
            $this->addFlash('danger', 'Suppression définitive impossible : des données lui sont encore liées (élèves, évaluations, paiements…). Le compte reste supprimé (réversible).');
        }

        return $this->redirectToRoute('app_user_manage', ['trash' => 1]);
    }

    #[Route('/user/manage/new', name: 'app_user_manage_new', methods: ['GET', 'POST'])]
    public function manageNew(
        Request $request,
        EntityManagerInterface $entityManager,
        AccessRightsService $accessRightsService,
        SessionInterface $session,
    ): Response {
        $this->denyAccessUnlessGranted('perm', 'users.create');

        $actor = $this->getUser();
        assert($actor instanceof User);

        if ($request->isMethod('POST')) {
            try {
                if (!$this->isCsrfTokenValid('user_create', (string) $request->request->get('_token'))) {
                    throw new \InvalidArgumentException('Session expirée : rechargez le formulaire et réessayez.');
                }

                $username = strtolower(trim((string) $request->request->get('username')));
                $email    = strtolower(trim((string) $request->request->get('email')));
                $fullName = trim((string) $request->request->get('fullname'));
                $password = (string) $request->request->get('password');
                $confirm  = (string) $request->request->get('password_confirm');

                if ($username === '' || $email === '' || $fullName === '') {
                    throw new \InvalidArgumentException('Nom d\'utilisateur, email et nom complet sont requis.');
                }
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new \InvalidArgumentException('Adresse email invalide.');
                }
                if (strlen($password) < 8 || $password !== $confirm) {
                    throw new \InvalidArgumentException('Le mot de passe doit faire au moins 8 caractères et être identique dans les deux champs.');
                }

                $repo = $entityManager->getRepository(User::class);
                if ($repo->findOneBy(['username' => $username]) || $repo->findOneBy(['email' => $email])) {
                    throw new \InvalidArgumentException('Un compte avec cet identifiant ou cet email existe déjà.');
                }

                $genderValue = (string) $request->request->get('gender', 'unknown');
                $gender = match ($genderValue) {
                    'male'   => GenderEnum::MALE,
                    'female' => GenderEnum::FEMALE,
                    default  => GenderEnum::UNKNOWN,
                };

                $phone   = trim((string) $request->request->get('phone'));
                $address = trim((string) $request->request->get('address'));

                $school = $entityManager->getRepository(School::class)->find($session->get('school_id'));

                $user = new User();
                $user->setUsername($username);
                $user->setEmail($email);
                $user->setFullName(strtoupper($fullName));
                $user->setGender($gender);
                $user->setPhone($phone !== '' ? $phone : null);
                $user->setAddress($address !== '' ? $address : null);
                $user->setPassword($this->userPasswordHasher->hashPassword($user, $password));
                $user->setEnabled(true);
                $user->setRepeated(false);
                $user->setResetPassword(false);
                $user->setSchool($school);
                $user->setRoles([]); // appliqués par AccessRightsService (anti-escalade + audit)
                $entityManager->persist($user);
                $entityManager->flush();

                // Droits d'accès : via le service dédié (vérifications + ROLE_USER + audit) ;
                // si l'acteur n'a pas la permission d'attribuer des rôles, le compte
                // reste en ROLE_USER seul.
                if ($accessRightsService->canAssignRoles($actor)) {
                    $accessRightsService->applyRoles($actor, $user, $request->request->all('roles') ?: [], [
                        'school' => $school?->getId(),
                        'period' => $session->get('period_id'),
                    ]);
                    // Droits directs par rubrique (en plus des rôles).
                    $accessRightsService->applyUserOverrides($actor, $user, $request->request->all('permissions') ?: [], [
                        'school' => $school?->getId(),
                        'period' => $session->get('period_id'),
                    ]);
                } else {
                    $user->setRoles(['ROLE_USER']);
                    $entityManager->flush();
                }

                $this->addFlash('success', sprintf('Utilisateur « %s » créé.', $user->getFullName()));
                return $this->redirectToRoute('app_user_manage');
            } catch (\InvalidArgumentException $e) {
                $this->addFlash('danger', $e->getMessage());
            } catch (AccessDeniedException $e) {
                $this->addFlash('danger', 'Attribution de rôles refusée : ' . $e->getMessage());
            }
        }

        return $this->render('user/new.html.twig', [
            'assignable_roles' => $accessRightsService->getAssignableRoles($actor),
            'can_assign_roles' => $accessRightsService->canAssignRoles($actor),
            'permissions_by_category' => $this->catalog->getPermissions(),
            'category_labels' => $this->catalog->getCategoryLabels(),
            'frozen_categories' => $this->getFrozenCategories(),
            'old' => $request->request->all(),
        ]);
    }

    #[Route('/user/{id}/manage', name: 'app_user_manage_edit', methods: ['GET', 'POST'])]
    public function manageEdit(int $id, Request $request, EntityManagerInterface $entityManager, OperationLogger $operationLogger, SessionInterface $session, AccessRightsService $accessRightsService): JsonResponse
    {
        $this->session = $session;
        $this->entityManager = $entityManager;
        $this->currentSchool = $this->entityManager->getRepository(School::class)->find($this->session->get('school_id'));
        $this->currentPeriod = $this->entityManager->getRepository(SchoolPeriod::class)->find($this->session->get('period_id'));
        $user = $entityManager->getRepository(User::class)->find($id);

        if (!$user) {
            return $this->json(['error' => 'Utilisateur introuvable.'], Response::HTTP_NOT_FOUND);
        }

        // Distinction population / comptes : la fiche d'un élève est modifiable
        // avec students.edit, celle d'un enseignant avec teachers.edit, sans
        // qu'il soit nécessaire d'avoir users.edit (gestion des comptes).
        $populationEdit = false;
        if (in_array('ROLE_STUDENT', $user->getRoles(), true)) {
            $populationEdit = $this->isGranted('perm', 'students.edit');
        } elseif (in_array('ROLE_TEACHER', $user->getRoles(), true)) {
            $populationEdit = $this->isGranted('perm', 'teachers.edit');
        }
        if (!$this->isGranted('perm', 'users.edit') && !$populationEdit) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        if ($request->isMethod('POST')) {
            if (!$this->csrfValid($request)) {
                return $this->csrfFailureJson();
            }

            // Récupérer les données du formulaire
            $data = $request->request->all();
            $user->setFullname(strtoupper($data['lastName']) ?? $user->getFullname());
            $user->setEmail(strtolower($data['email']) ?? $user->getEmail());
            $user->setPhone($data['phone'] ?? $user->getPhone());
            $user->setAddress($data['address'] ?? $user->getAddress());
            $user->setUserName(strtolower($data['email']) ?? $user->getUsername());
            $user->setGender(\App\Contract\GenderEnum::fromAny($data['gender'] ?? $user->getGender()->value));
            $user->setDateOfBirth((isset($data['birthDate']) ? new \DateTime($data['birthDate']) ?? $user->getDateOfBirth() : null));
            $user->setPlaceOfBirth($data['birthPlace'] ?? $user->getPlaceOfBirth());
            $user->setRepeated($data['isRepeating'] ?? $user->isRepeated());
            $user->setNationalRegistrationNumber($data['nationalRegistrationNumber'] ? $data['nationalRegistrationNumber'] : null);
            if (isset($data['parentPhone'])) {
                $user->getTutor() ? $user->getTutor()->setPhone($data['parentPhone'] ?? $user->getTutor()->getPhone()) : ($data['parentPhone'] ? $user->setTutor((new User())
                        ->setPhone($data['parentPhone'])
                        ->setFullName(strtoupper($data['parentName']) ?? null)
                        ->setRoles(['ROLE_TUTOR'])
                        ->setSchool($this->currentSchool)
                        ->setResetPassword(true)
                        ->setInfos(json_encode(['type' => $data['parentType'] ?? '']))
                        ->setGender(\App\Contract\GenderEnum::fromAny($data['parentGender'] ?? 'unknown'))
                        ->setNationalRegistrationNumber($data['parentNationalRegistrationNumber'] ?? null)
                ) : null);
                $user->getTutor()->setFullName(strtoupper($data['parentName']) ?? $user->getTutor()->getFullName());
                $user->getTutor()->setGender(\App\Contract\GenderEnum::fromAny($data['parentGender'] ?? $user->getTutor()->getGender()->value));
                $user->getTutor()->setInfos(json_encode([
                    'type' => $data['parentType'] ?? null,
                ]));
            }
            $photoFile = $request->files->get('photo');
            if ($photoFile instanceof UploadedFile) {
                $uploadsDir = $this->getParameter('kernel.project_dir') . '/public/uploads/';
                $filesystem = new Filesystem();

                // Suppression de l'ancienne photo si elle existe
                if ($user->getPhoto()) {
                    $oldPhotoPath = $uploadsDir . $user->getPhoto();
                    if ($filesystem->exists($oldPhotoPath)) {
                        $filesystem->remove($oldPhotoPath);
                    }
                }

                // Génération d'un nom de fichier unique
                $newFilename = uniqid('user_', true) . '.' . $photoFile->guessExtension();

                // Déplacement du fichier uploadé
                $photoFile->move($uploadsDir, $newFilename);
                $this->imageOptimizer->optimize($uploadsDir . $newFilename);

                // Enregistrement du nom de fichier dans l'entité
                $user->setPhoto($newFilename);
                if ($data['password'] !== '' && $data['password'] !== null) {
                    $password = $data['password'];
                    $user->setPassword($this->userPasswordHasher->hashPassword($user, $password));
                }
            }
            if(isset($data["currentSchoolPeriod"]) && $data['currentSchoolPeriod'] !== null){
                $schoolClassPeriod = $entityManager->getRepository(SchoolClassPeriod::class)->find($data['currentSchoolPeriod']);
                $currentSchoolClassPeriod=$schoolClassPeriod;
                if ($schoolClassPeriod) {
                    // Vérifier si l'utilisateur est déjà affecté à cette classe
                    $existingStudentClass = $entityManager->getRepository(StudentClass::class)->findOneBy(['student' => $user, 'schoolClassPeriod' => $schoolClassPeriod]);
                    if (!$existingStudentClass) {
                        // Si l'utilisateur n'est pas déjà affecté, on crée une nouvelle relation
                        $studentClass = new StudentClass();
                        $studentClass->setStudent($user);
                        $studentClass->setSchoolClassPeriod($schoolClassPeriod);
                        $entityManager->persist($studentClass);
                    }else {
                        $schoolClassPeriod= $entityManager->getRepository(SchoolClassPeriod::class)->find($data['schoolClassPeriod']);
                        // Si l'utilisateur est déjà affecté, on met à jour la classe
                        $existingStudentClass->setSchoolClassPeriod($schoolClassPeriod);
                        $entityManager->persist($existingStudentClass);
                    }
                    // tous les paiements effectués par l'élève sont transférés vers la nouvelle classe
                    $payments = array_filter($user->getAdmissionPayments()->toArray(), fn($payment) => $payment->getSchoolClass() === $currentSchoolClassPeriod);
                    foreach ($payments as $payment) {
                        $payment->setSchoolClass($schoolClassPeriod);
                        $entityManager->persist($payment);
                    }
            }
        }

            // Enregistrer les modifications
            $entityManager->persist($user);
            try {
                $entityManager->flush();
                // Log the operation
                $operationLogger->log(
                    'Mise à jour de l\'utilisateur ' . $user->getFullName(),
                    'INFO',
                    'User',
                    $user->getId(),
                    null,
                    ['school' => $this->currentSchool->getId(), 'period' => $this->currentPeriod->getId()]
                );
            } catch (\Exception $e) {
                // Log the error
                $operationLogger->log(
                    'Erreur lors de la mise à jour de l\'utilisateur ' . $user->getFullName(),
                    'ERROR',
                    'User',
                    $user->getId(),
                    $e->getMessage(),
                    ['school' => $this->currentSchool->getId(), 'period' => $this->currentPeriod->getId()]
                );
                return $this->json(['error' => 'Erreur lors de la mise à jour de l\'utilisateur : ' . $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            return $this->json(['success' => 'Utilisateur mis à jour avec succès.']);
        }

        // Récupérer la configuration de base de l'utilisateur
        $configuration = $entityManager->getRepository(UserBaseConfiguration::class)->findOneBy(['user' => $user]);

        $sections = [];
        $classes = [];

        if ($configuration) {
            $sections = array_map(fn($section) => $section, count($configuration->getSectionList()) > 0 ? $configuration->getSectionList() : array_map(fn($sl)=> $sl->getId(), $this->sectionRepository->findAll()));
            $classes = array_map(fn($class) => $class, count($configuration->getClassList()) > 0 ? $configuration->getClassList() : array_map(fn($sc) => $sc->getId(), $entityManager->getRepository(SchoolClassPeriod::class)->findAll()));
        }

        // Retourner les données utilisateur sous forme de JSON
        return $this->json([
            'id' => $user->getId(),
            'username' => $user->getUsername(),
            'fullname' => $user->getFullname(),
            'email' => $user->getEmail(),
            'phone' => $user->getPhone(),
            'address' => $user->getAddress(),
            'sections' => $sections,
            'classes' => $classes,
            'roles' => $user->getRoles(),
            'overrides' => $accessRightsService->getUserOverrideNames($user),
            'inherited' => $entityManager->getRepository(\App\Entity\Permission::class)->findNamesByRoleNames($user->getRoles()),
        ]);
    }

    #[Route('/user/{id}/permissions', name: 'app_user_manage_permissions', methods: ['POST'])]
    public function managePermissions(int $id, Request $request, EntityManagerInterface $entityManager, AccessRightsService $accessRightsService, SessionInterface $session): JsonResponse
    {
        if (!$this->isGranted('perm', 'roles.assign')) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        if (!$this->isCsrfTokenValid('user_permissions', (string) $request->request->get('_token'))) {
            return $this->json(['error' => 'Token CSRF invalide.'], Response::HTTP_BAD_REQUEST);
        }

        $actor = $this->getUser();
        assert($actor instanceof User);
        $target = $entityManager->getRepository(User::class)->find($id);
        if (!$target) {
            return $this->json(['error' => 'Utilisateur introuvable.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $accessRightsService->applyUserOverrides($actor, $target, $request->request->all('permissions') ?: [], [
                'school' => $session->get('school_id'),
                'period' => $session->get('period_id'),
            ]);
        } catch (AccessDeniedException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        }

        return $this->json(['success' => 'Droits directs enregistrés.']);
    }

    #[Route('/user/get-classes', name: 'app_get_classes', methods: ['POST'])]
    public function getClasses(SessionInterface $session, Request $request, EntityManagerInterface $entityManager): JsonResponse
    {
        if (!$this->isGranted('perm', 'users.view')) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        $sectionIds = $request->request->all('sections');
        $this->session = $session;
        $this->currentPeriod = $entityManager->getRepository(SchoolPeriod::class)->find($this->session->get('period_id'));
        $this->currentSchool = $entityManager->getRepository(School::class)->find($this->session->get('school_id'));
        //dd($sectionIds);

        if (empty($sectionIds)) {
            return $this->json(['error' => 'Aucune section sélectionnée.'], Response::HTTP_BAD_REQUEST);
        }

        // Récupérer les classes associées aux sections sélectionnées
        $classes = $entityManager->getRepository(SchoolClassPeriod::class)
            ->createQueryBuilder('c')
            ->innerJoin('c.classOccurence', 's')
            ->innerJoin('s.classe', 'cl')
            ->where('cl.studyLevel IN (:sections)')
            ->andWhere('c.period = :period')
            ->andWhere('c.school = :school')
            ->setParameter('sections', $sectionIds)
            ->setParameter('school', $this->currentSchool)
            ->setParameter('period', $this->currentPeriod)
            ->getQuery()
            ->getResult();

        $classData = [];
        foreach ($classes as $class) {
            $classData[] = [
                'id' => $class->getId(),
                'name' => $class->getClassOccurence()->getName(),
            ];
        }

        return $this->json($classData);
    }

    #[Route('/user/save-configuration', name: 'app_user_save_configuration', methods: ['POST'])]
    public function saveUserConfiguration(Request $request, EntityManagerInterface $entityManager, OperationLogger $operationLogger, SessionInterface $session): JsonResponse
    {
        if (!$this->isGranted('perm', 'users.edit')) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        if (!$this->csrfValid($request)) {
            return $this->csrfFailureJson();
        }

        $this->session = $session;
        $this->currentSchool = $entityManager->getRepository(School::class)->find($this->session->get('school_id'));
        $this->currentPeriod = $entityManager->getRepository(SchoolPeriod::class)->find($this->session->get('period_id'));

        // Décoder le contenu JSON de la requête
        $data = json_decode($request->getContent(), true);

        // Récupérer les données nécessaires
        $userId = $data['id'] ?? null;
        $sectionIds = $data['sections'] ?? [];
        $classIds = $data['classes'] ?? [];

        // Vérifier que l'utilisateur existe
        $user = $entityManager->getRepository(User::class)->find($userId);
        if (!$user) {
            return $this->json(['error' => 'Utilisateur introuvable.'], Response::HTTP_NOT_FOUND);
        }

        // Vérifier que les sections ne sont pas vides
        if (empty($sectionIds)) {
            return $this->json(['error' => 'La section ne peut pas être vide.'], Response::HTTP_BAD_REQUEST);
        }

        // Récupérer les sections et classes depuis la base de données
        $sections = $entityManager->getRepository(StudyLevel::class)->findBy(['id' => $sectionIds]);
        $classes = $entityManager->getRepository(SchoolClassPeriod::class)->findBy(['id' => $classIds]);

        // Extraire uniquement les IDs des sections et classes
        $sectionsArray = array_map(fn($section) => $section->getId(), $sections);
        $classesArray = array_map(fn($class) => $class->getId(), $classes);

        // Vérifier si une configuration existe déjà pour cet utilisateur
        $configuration = $entityManager->getRepository(UserBaseConfiguration::class)->findOneBy(['user' => $user]);

        if (!$configuration) {
            // Créer une nouvelle configuration si elle n'existe pas
            $configuration = new UserBaseConfiguration();
            $configuration->setUser($user);
        }

        // Mettre à jour les sections et classes dans la configuration
        $configuration->setSectionList($sectionsArray); // Sections sous forme d'IDs
        $configuration->setClassList($classesArray);    // Classes sous forme d'IDs
        $configuration->setSchool($this->currentSchool);

        // Sauvegarder la configuration
        $entityManager->persist($configuration);
        try{
            $entityManager->flush();
            // Log the operation
            $operationLogger->log(
                'Enregistrement de la configuration utilisateur pour ' . $user->getFullName(),
                'INFO',
                'UserBaseConfiguration',
                $configuration->getId(),
                null,
                ['school' => $this->currentSchool->getId(), 'period' => $this->currentPeriod->getId()]
            );
        } catch (\Exception $e) {
            // Log the error
            $operationLogger->log(
                'Erreur lors de la sauvegarde de la configuration utilisateur pour ' . $user->getFullName(),
                'ERROR',
                'UserBaseConfiguration',
                $configuration->getId(),
                $e->getMessage(),
                ['school' => $this->currentSchool->getId(), 'period' => $this->currentPeriod->getId()]
            );
            return $this->json(['error' => 'Erreur lors de la sauvegarde de la configuration : ' . $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json(['success' => 'Configuration enregistrée avec succès.']);
    }

    #[Route('/parent/search', name: 'app_parent_search')]
    public function searchParent(Request $request, EntityManagerInterface $em): JsonResponse
    {
        if (!$this->isGranted('perm', 'users.view') && !$this->isGranted('perm', 'students.view')) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        $phone = $request->query->get('phone');
        $parents = $em->getRepository(User::class)->createQueryBuilder('u')
            ->where('u.phone LIKE :phone')
            ->andWhere('u.roles LIKE :role')
            ->setParameter('phone', '%' . $phone . '%')
            ->setParameter('role', '%ROLE_TUTOR%')
            ->setMaxResults(10)
            ->getQuery()
            ->getResult();

        $result = [];
        foreach ($parents as $parent) {
            $type = null;
            $infos = $parent->getInfos();
            if ($infos) {
                // $infos peut être un string JSON ou déjà un array
                if (is_string($infos)) {
                    $infosArr = json_decode($infos, true);
                } else {
                    $infosArr = $infos;
                }
                if (isset($infosArr['type'])) {
                    $type = $infosArr['type'];
                }
            }
            $result[] = [
                'id' => $parent->getId(),
                'fullName' => $parent->getFullName(),
                'phone' => $parent->getPhone(),
                'type' => $type,
                'gender' => $parent->getGender()->value,
            ];
        }
        return new JsonResponse($result);
    }

    #[Route('/user/{id}/reset-password', name: 'app_user_reset_password', methods: ['POST'])]
    public function resetPassword(Request $request, User $user, EntityManagerInterface $entityManager, UserPasswordHasherInterface $passwordHasher, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'users.reset_password');

        if (!$this->csrfValid($request)) {
            return $this->csrfFailureRedirect($request);
        }

        // Nouveau mot de passe temporaire (exemple : 111111)
        $newPassword = '111111';
        $user->setPassword($passwordHasher->hashPassword($user, $newPassword));
        $user->setResetPassword(true); // Oblige l'utilisateur à changer son mot de passe à la prochaine connexion

        try{
            $entityManager->flush();
            // Log the operation
            $operationLogger->log(
                'Réinitialisation du mot de passe pour ' . $user->getFullName(),
                'INFO',
                'User',
                $user->getId(),
                null,
                ['school' => $this->currentSchool->getId(), 'period' => $this->currentPeriod->getId()]
            );

        $this->addFlash('success', 'Le mot de passe a été réinitialisé. L\'utilisateur devra le changer à la prochaine connexion.');


        // Redirection vers la page de l'utilisateur
        return $this->redirectToRoute('app_user_show_by_id', ['id' => $user->getId()]);
        } catch (\Exception $e) {
            // log the operation
            $operationLogger->log(
                'Erreur lors de la réinitialisation du mot de passe pour ' . $user->getFullName(),
                'ERROR',
                'User',
                $user->getId(),
                $e->getMessage(),
                ['school' => $this->currentSchool->getId(), 'period' => $this->currentPeriod->getId()]
            );
            $this->addFlash('error', 'Erreur lors de la réinitialisation du mot de passe : ' . $e->getMessage());
            return $this->redirectToRoute('app_user_show_by_id', ['id' => $user->getId()]);
        }
    }

    #[Route('/user/{id}/force-password-reset', name: 'app_force_password_reset', methods: ['GET', 'POST'])]
    public function forcePasswordReset(Request $request, User $user, EntityManagerInterface $entityManager, UserPasswordHasherInterface $passwordHasher, OperationLogger $operationLogger): Response
    {
        if ($request->isMethod('POST')) {
            if (!$this->csrfValid($request)) {
                return $this->csrfFailureRedirect($request);
            }
            $newPassword = $request->request->get('newPassword');
            $confirmPassword = $request->request->get('confirmPassword');

            if (!$newPassword || $newPassword !== $confirmPassword) {
                $this->addFlash('danger', 'Les mots de passe ne correspondent pas.');
            } else {
                $user->setPassword($passwordHasher->hashPassword($user, $newPassword));
                $user->setResetPassword(false);
                try{
                    $entityManager->flush();
                // Log the operation
                $operationLogger->log(
                    'Modification du mot de passe pour ' . $user->getFullName(),
                    'INFO',
                    'User',
                    $user->getId(),
                    null,
                    ['school' => $this->currentSchool->getId(), 'period' => $this->currentPeriod->getId()]
                );
                $this->addFlash('success', 'Votre mot de passe a été modifié avec succès. Vous pouvez maintenant vous connecter.');
                return $this->redirectToRoute('app_login');
                } catch (\Exception $e) {
                    // Log the error
                    $operationLogger->log(
                        'Erreur lors de la modification du mot de passe pour ' . $user->getFullName(),
                        'ERROR',
                        'User',
                        $user->getId(),
                        $e->getMessage(),
                        ['school' => $this->currentSchool->getId(), 'period' => $this->currentPeriod->getId()]
                    );
                    $this->addFlash('error', 'Erreur lors de la modification du mot de passe : ' . $e->getMessage());
                    return $this->redirectToRoute('app_force_password_reset', ['id' => $user->getId()]);
                }
            }
        }

        return $this->render('user/force_password_reset.html.twig', [
            'user' => $user,
        ]);
    }

    #[Route('/teacher', name: 'app_teacher_index')]
    public function teacherIndex(SessionInterface $session, EntityManagerInterface $entityManager): Response
    {
        $this->denyAccessUnlessGranted('perm', 'teachers.view');

        $this->session = $session;
        $this->entityManager = $entityManager;
        $this->currentSchool = $this->entityManager->getRepository(School::class)->find($this->session->get('school_id'));
        $this->currentPeriod = $this->entityManager->getRepository(SchoolPeriod::class)->find($this->session->get('period_id'));
        $currentUser = $this->getUser();
        $period = $this->currentPeriod;
        $classes = $entityManager->getRepository(SchoolClassPeriod::class)
            ->findBy(['school' => $this->currentSchool, 'period' => $period]);
        $teachers = $entityManager->getRepository(User::class)
            ->createQueryBuilder('u')
            ->where('u.roles LIKE :role')
            ->andWhere('u.school = :school')
            ->setParameter('role', '%ROLE_TEACHER%')
            ->setParameter('school', $this->currentSchool)
            ->getQuery()
            ->getResult();


        return $this->render('user/index.teacher.html.twig', [
            'classes' => $classes,
            'teachers' => $teachers,
        ]);
    }

    #[Route('/teacher/new', name: 'app_teacher_new', methods: ['POST'])]
    public function teacherNew(SessionInterface $session, Request $request, EntityManagerInterface $entityManager, UserPasswordHasherInterface $passwordHasher, OperationLogger $operationLogger): JsonResponse
    {
        if (!$this->isGranted('perm', 'teachers.create')) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        if (!$this->csrfValid($request)) {
            return $this->csrfFailureJson();
        }

        $lastName = $request->request->get('lastName');
        $phone = $request->request->get('phone');
        $gender = $request->request->get('gender');

        $this->session = $session;
        $this->entityManager = $entityManager;
        $this->currentSchool = $this->entityManager->getRepository(School::class)->find($this->session->get('school_id'));
        $this->currentPeriod = $this->entityManager->getRepository(SchoolPeriod::class)->find($this->session->get('period_id'));

        if (!$lastName) {
            return $this->json(['status' => 'error', 'message' => 'Champs obligatoires manquants.'], 400);
        }

        $email = str_replace(' ', '.', strtolower($lastName)) . rand(1000, 9999) . '@teacher.local';
        $checkEmail = $entityManager->getRepository(User::class)->findBy(['email' => $email]);
        while ($checkEmail) {
            $email = str_replace(' ', '.', strtolower($lastName)) . rand(1000, 9999) . '@teacher.local';
            $checkEmail = $entityManager->getRepository(User::class)->findBy(['email' => $email]);
        }

        $regNumber = $this->currentSchool->getAcronym() . rand(1000, 9999);
        $checkRegNumber = $entityManager->getRepository(User::class)->findBy(['registrationNumber' => $regNumber]);
        while ($checkRegNumber) {
            $regNumber = $this->currentSchool->getAcronym() . rand(1000, 9999);
            $checkRegNumber = $entityManager->getRepository(User::class)->findBy(['registrationNumber' => $regNumber]);
        }

        $user = new User();
        $user->setFullName(strtoupper($lastName));
        $user->setEmail(strtolower($email));
        $user->setUsername(strtolower($email));
        $user->setPhone($phone);
        $user->setRoles(['ROLE_TEACHER']);
        $user->setSchool($this->currentSchool);
        $user->setGender(\App\Contract\GenderEnum::fromAny($gender));
        $user->setRegistrationNumber($regNumber);
        $user->setPassword($passwordHasher->hashPassword($user, '222222')); // Mot de passe temporaire

        $entityManager->persist($user);
        try {
            $entityManager->flush();
            // Log the operation
            $operationLogger->log(
                'Enregistrement de l\'enseignant ' . $user->getFullName(),
                'INFO',
                'User',
                $user->getId(),
                null,
                ['school' => $this->currentSchool->getId(), 'period' => $this->currentPeriod->getId()]
            );
        } catch (\Exception $e) {
            // Log the error
            $operationLogger->log(
                'Erreur lors de l\'enregistrement de l\'enseignant ' . $user->getFullName(),
                'ERROR',
                'User',
                $user->getId(),
                $e->getMessage(),
                ['school' => $this->currentSchool->getId(), 'period' => $this->currentPeriod->getId()]
            );
            $this->addFlash('error', 'Erreur lors de l\'enregistrement de l\'enseignant : ' . $e->getMessage());
            return $this->json(['status' => 'error', 'message' => 'Erreur lors de l\'enregistrement de l\'enseignant.'], 500);
        }

        $this->addFlash('success', 'Enseignant enregistré avec succès.');
        return $this->json(['status' => 'success', 'message' => 'Enseignant enregistré avec succès.']);
    }

    #[Route('/student/export', name: 'app_student_export', methods: ['POST'])]
    public function exportStudents(SessionInterface $session, EntityManagerInterface $entityManager, Request $request): StreamedResponse
    {
        $this->denyAccessUnlessGranted('perm', 'users.export');

        $this->session = $session;
        $this->entityManager = $entityManager;
        $this->currentSchool = $this->entityManager->getRepository(School::class)->find($this->session->get('school_id'));
        $this->currentPeriod = $this->entityManager->getRepository(SchoolPeriod::class)->find($this->session->get('period_id'));
        $period = $this->currentPeriod;
        $classId = $request->request->get('exportClass');
        if ($classId !== 'all' && $classId !== null) {
            // Si une classe spécifique est sélectionnée, on la récupère
            /** @var SchoolClassPeriod|null */
            $class = $entityManager->getRepository(SchoolClassPeriod::class)->findBy(['classOccurence'=>$classId]);
        } else {
            $class = $entityManager->getRepository(SchoolClassPeriod::class)->findBy(['period' => $period, 'school' => $this->currentSchool]);
        }
        // Export opérationnel : les comptes désactivés en sont exclus
        $studentClassRepo = $entityManager->getRepository(StudentClass::class);
        $students = [];
        foreach ($class as $scp) {
            $students = array_merge($students, $studentClassRepo->findActiveBySchoolClassPeriod($scp));
        }

        $gender = $request->request->get('exportGender');
        if ($gender !== 'all' && $gender !== null) {
            // Filtrer les étudiants par genre si un genre spécifique est sélectionné
            $students = array_filter($students, function (StudentClass $studentClass) use ($gender) {
                return $studentClass->getStudent()->getGender()->value === $gender;
            });
        }
        
        $format = $request->request->get('exportFormat');

        if ($format === 'csv') {
            $response = new StreamedResponse(function () use ($students) {
                $handle = fopen('php://output', 'w+');
                // En-tête CSV
                fputcsv($handle, ['Nom', 'Email', 'Telephone', 'Classe', 'Sexe', 'Matricule', 'Adresse', 'Parent', 'Contact Parent']);

                foreach ($students as $studentClass) {
                    $student = $studentClass->getStudent();
                    $class = $studentClass->getSchoolClass();
                    fputcsv($handle, [
                        $student->getFullName(),
                        $student->getEmail(),
                        $student->getPhone(),
                        $class ? $class->getName() : '',
                        $student->getGender() ? ($student->getGender()->value === 'male' ? 'Homme' : ($student->getGender()->value === 'female' ? 'Femme' : 'Inconnu')) : '',
                        $student->getRegistrationNumber(),
                        $student->getAddress() ?: '',
                        $student->getTutor() ? $student->getTutor()->getFullName() : '-',
                        $student->getTutor() ? $student->getTutor()->getPhone() : '-',
                    ]);
                }
                fclose($handle);
            });

            $filename = 'eleves_' . str_replace(' ', '_', is_array($class) ? 'toutes_classes' : $class->getClassOccurence()->getName()) . '_' . date('Ymd_His') . '.csv';
            $response->headers->set('Content-Type', 'text/csv; charset=utf-8');
            $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
        } else if ($format === 'xlsx') {
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            // En-tête
            $sheet->setCellValue('A1', 'Liste des élèves de la classe ' . (is_array($class) ? '(toutes_classes)' : $class->getClassOccurence()->getName()) . ' - Année scolaire ' . $period->getName() . ' - ' . $this->currentSchool->getName());
            $sheet->mergeCells('A1:I1');
            $sheet->getStyle('A1:I1')->getFont()->setBold(true);
            $sheet->fromArray(['Nom', 'Email', 'Telephone', 'Classe', 'Sexe', 'Matricule', 'Adresse', 'Parent', 'Contact Parent'], null, 'A2');
            $row = 3;
            foreach ($students as $studentClass) {
                $student = $studentClass->getStudent();
                $classObj = $studentClass->getSchoolClassPeriod();
                $sheet->setCellValue('A' . $row, $student->getFullName());
                $sheet->setCellValue('B' . $row, $student->getEmail());
                $sheet->setCellValue('C' . $row, $student->getPhone());
                $sheet->setCellValue('D' . $row, $classObj ? $classObj->getClassOccurence()->getName() : '');
                $sheet->setCellValue('E' . $row, $student->getGender() ? ($student->getGender()->value === 'male' ? 'Homme' : ($student->getGender()->value === 'female' ? 'Femme' : 'Inconnu')) : '');
                $sheet->setCellValue('F' . $row, $student->getRegistrationNumber());
                $sheet->setCellValue('G' . $row, $student->getAddress() ?: '');
                $sheet->setCellValue('H' . $row, $student->getTutor() ? $student->getTutor()->getFullName() : '-');
                $sheet->setCellValue('I' . $row, $student->getTutor() ? $student->getTutor()->getPhone() : '-');
                $row++;
            }

            $writer = new Xlsx($spreadsheet);
            $filename = 'eleves_' . str_replace(' ', '_', is_array($class) ? 'toutes_classes' : $class->getClassOccurence()->getName()) . '_' . date('Ymd_His') . '.xlsx';

            $response = new StreamedResponse(function () use ($writer) {
                $writer->save('php://output');
            });

            $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
        } else {
            // Gérer le cas d'un format inconnu
            throw new \InvalidArgumentException('Format d\'export inconnu.');
        }

        return $response;
    }

    #[Route('/teacher/export', name: 'app_teacher_export', methods: ['POST'])]
    public function exportTeachers(Request $request, EntityManagerInterface $entityManager): Response
    {
        $this->denyAccessUnlessGranted('perm', 'users.export');

        $format = $request->request->get('exportFormat', 'csv');
        $teachers = $entityManager->getRepository(User::class)
            ->createQueryBuilder('u')
            ->where('u.roles LIKE :role')
            ->setParameter('role', '%ROLE_TEACHER%')
            ->getQuery()
            ->getResult();

        if ($format === 'csv') {
            $response = new StreamedResponse(function () use ($teachers) {
                $handle = fopen('php://output', 'w+');
                fputcsv($handle, ['Nom', 'Email', 'Téléphone', 'Sexe', 'Matricule', 'Classes']);
                foreach ($teachers as $teacher) {
                    fputcsv($handle, [
                        $teacher->getFullName(),
                        $teacher->getEmail(),
                        $teacher->getPhone(),
                        $teacher->getGender() ? $teacher->getGender()->value : '',
                        $teacher->getRegistrationNumber(),
                        implode(chr(10), array_merge(array_map(function ($classSubject) {
                            return $classSubject ? $classSubject->getName() . ' (Professeur Principal)' : '';
                        }, $teacher->getClassMasters()->toArray()), array_map(function ($classSubject) {
                            return $classSubject->getSchoolClass() ? $classSubject->getSchoolClass()->getName() : '';
                        }, $teacher->getTeacherSchoolClassSubjects()->toArray()))), // Utilisation de chr(10) pour le retour à la ligne dans CSV
                    ]);
                }
                fclose($handle);
            });
            $filename = 'enseignants_' . date('Ymd_His') . '.csv';
            $response->headers->set('Content-Type', 'text/csv; charset=utf-8');
            $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
            return $response;
        } elseif ($format === 'xlsx') {
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->fromArray(['Nom', 'Email', 'Téléphone', 'Sexe', 'Matricule', 'Classes'], null, 'A1');
            $row = 2;
            foreach ($teachers as $teacher) {
                $sheet->setCellValue('A' . $row, $teacher->getFullName());
                $sheet->setCellValue('B' . $row, $teacher->getEmail());
                $sheet->setCellValue('C' . $row, $teacher->getPhone());
                $sheet->setCellValue('D' . $row, $teacher->getGender() ? ($teacher->getGender()->value === 'male' ? 'Homme' : ($teacher->getGender()->value === 'female' ? 'Femme' : 'Inconnu')) : '');
                $sheet->setCellValue('E' . $row, $teacher->getRegistrationNumber());
                $classes = [];
                $classMasters = array_map(function ($classSubject) {
                    return $classSubject ? $classSubject->getClassOccurence()->getName() . ' (Professeur Principal)' : '';
                }, $teacher->getClassMasters()->toArray());
                $classSubjects = array_map(function ($classSubject) {
                    return $classSubject->getSchoolClassPeriod() ? $classSubject->getSchoolClassPeriod()->getClassOccurence()->getName() : '';
                }, $teacher->getTeacherSchoolClassSubjects()->toArray());
                $classes = array_merge($classMasters, $classSubjects);
                $sheet->setCellValue('F' . $row, implode(chr(10), $classes));
                $sheet->getStyle('F' . $row)->getAlignment()->setWrapText(true); // Pour le retour à la ligne dans Excel
                $row++;
            }
            $writer = new Xlsx($spreadsheet);
            $filename = 'enseignants_' . date('Ymd_His') . '.xlsx';
            $response = new StreamedResponse(function () use ($writer) {
                $writer->save('php://output');
            });
            $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
            return $response;
        } else {
            throw new \InvalidArgumentException('Format d\'export inconnu.');
        }
    }

    #[Route('/student/import/excel', name: 'app_student_import_excel', methods: ['POST'])]
    public function importStudentsExcel(SessionInterface $session, Request $request, EntityManagerInterface $entityManager, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'users.import');

        if (!$this->csrfValid($request)) {
            return $this->csrfFailureRedirect($request);
        }

        $this->session = $session;
        $this->entityManager = $entityManager;
        $this->currentSchool = $this->entityManager->getRepository(School::class)->find($this->session->get('school_id'));
        $this->currentPeriod = $this->entityManager->getRepository(SchoolPeriod::class)->find($this->session->get('period_id'));
        /** @var UploadedFile $file */
        $file = $request->files->get('importFile');
        if (!$file) {
            $this->addFlash('danger', 'Aucun fichier envoyé.');
            return $this->redirectToRoute('app_student_index');
        }
        ini_set('max_execution_time', 300); // Augmente le temps d'exécution pour les gros fichiers
        ini_set('memory_limit', '512M'); // Augmente la mémoire disponible pour le script

        try {
            $spreadsheet = IOFactory::load($file->getPathname());
            $sheet = $spreadsheet->getActiveSheet();
            $rows = $sheet->toArray();

            // Supposons que la première ligne est l'en-tête
            foreach (array_slice($rows, 2) as $row) {
                // Adapte l'index selon la structure de ton fichier Excel
                $fullName = $row[1] ?? null;
                $email = null;
                $phone = $row[8] ?? null;
                $className = $row[3] ?? null;
                $gender = strtolower($row[6]) ?? null;
                $regNumber = $row[0] ?? null;
                $fullNameArray = explode(' ', $fullName);
                $fullName = "";
                $i = 0;
                foreach ($fullNameArray as $fname) {
                    if ($i > 0) $fullName .= ' ';
                    $fullName .= trim(str_replace(' ', '', $fname));
                    $i++;
                }
                $fullName = trim($fullName);
                if ($regNumber) {
                    $existingUser = $entityManager->getRepository(User::class)->findOneBy(['registrationNumber' => $regNumber]);
                    if ($existingUser) {
                        continue; // Ignore this row if the registration number already exists
                    }
                }
                $tutorName = $row[4] ?? null;
                $dateOfBirth = $row[5] ?? null; // Date de naissance, si disponible
                $placeOfBirth = $row[9] ?? null; // Lieu de naissance, si disponible

                if (!$fullName || !$className) {
                    continue;
                }

                /*$class = $entityManager->getRepository(ClassOccurence::class)->findOneBy(['name' => $className]);
                if (!$class) {
                    continue;
                }*/

                $period = $this->currentPeriod;

                /*$schoolClassPeriod = $entityManager->getRepository(SchoolClassPeriod::class)->findOneBy(['classOccurence' => $class, 'period' => $period, 'school' => $this->currentSchool]);
                if (!$schoolClassPeriod) {
                    continue; // Ignore this row if the class does not exist in the current period
                }*/

                $user = new User();
                $user->setFullName($fullName);
                $user->setEmail($email ?: strtolower(str_replace(' ', '.', $fullName)) . rand(1000, 9999) . '@eleve.local');
                $user->setUsername($user->getEmail());
                $user->setPhone($phone);
                $user->setRoles(['ROLE_STUDENT']);
                $user->setSchool($this->currentSchool);
                $user->setPassword($this->userPasswordHasher->hashPassword($user, '111111'));
                $user->setResetPassword(true); // Force le changement de mot de passe à la première connexion
                $user->setGender(\App\Contract\GenderEnum::fromAny($gender ?? 'unknown'));
                $user->setRegistrationNumber($regNumber);
                $user->setDateOfBirth(new \DateTime($dateOfBirth)); // Date de naissance, si disponible
                $user->setPlaceOfBirth($placeOfBirth); // Lieu de naissance, si disponible
                $tutorEmailTemplate=strtolower(str_replace(' ', '.', $tutorName ?: $fullName)) . rand(1000, 9999) . '@parent.local';
                $tutorCheck = $entityManager->getRepository(User::class)->findOneBy(['email' => $tutorEmailTemplate]);
                while ($tutorCheck) {
                    $tutorEmailTemplate = strtolower(str_replace(' ', '.', $tutorName ?: $fullName)) . rand(1000, 9999) . '@parent.local';
                    $tutorCheck = $entityManager->getRepository(User::class)->findOneBy(['email' => $tutorEmailTemplate]);
                }
                $user->setTutor((new User())
                        ->setFullName($tutorName ?: strtoupper($fullName) . ' Parent')
                        ->setPassword($this->userPasswordHasher->hashPassword(new User(), '000000')) // Mot de passe temporaire pour le parent
                        ->setEmail($tutorEmailTemplate)
                        ->setUsername($tutorEmailTemplate)
                        ->setRoles(['ROLE_TUTOR'])
                        ->setSchool($this->currentSchool)
                        ->setResetPassword(true)
                        ->setInfos(json_encode(['type' => 'parent']))
                        ->setGender(\App\Contract\GenderEnum::fromAny('male'))
                );
                $entityManager->persist($user);

                $period = $this->currentPeriod;
                /*$studentClass = new StudentClass();
                $studentClass->setStudent($user);
                $studentClass->setSchoolClassPeriod($schoolClassPeriod);
                $entityManager->persist($studentClass);*/
            }

            $entityManager->flush();
            // Log the operation
            $operationLogger->log(
                'Importation des élèves depuis Excel',
                'INFO',
                'User',
                null,
                null,
                ['school' => $this->currentSchool->getId(), 'period' => $this->currentPeriod->getId()]
            );
            $this->addFlash('success', 'Importation Excel réussie.');
        } catch (\Exception $e) {
            // Log the error
            $operationLogger->log(
                'Erreur lors de l\'importation des élèves depuis Excel',
                'ERROR',
                'User',
                null,
                $e->getMessage(),
                ['school' => $this->currentSchool->getId(), 'period' => $this->currentPeriod->getId()]
            );
            $this->addFlash('danger', 'Erreur lors de l\'importation : ' . $e->getMessage());
        }

        return $this->redirectToRoute('app_student_index');
    }

    #[Route('/student/import/json', name: 'app_student_import_json', methods: ['POST'])]
    public function importStudentsJson(SessionInterface $session, Request $request, EntityManagerInterface $entityManager, OperationLogger $operationLogger): Response
    {
        $this->denyAccessUnlessGranted('perm', 'users.import');

        if (!$this->csrfValid($request)) {
            return $this->csrfFailureRedirect($request);
        }

        $this->session = $session;
        $this->currentSchool = $this->entityManager->getRepository(School::class)->find($this->session->get('school_id'));
        $this->currentPeriod = $this->entityManager->getRepository(SchoolPeriod::class)->find($this->session->get('period_id'));

        /** @var UploadedFile $file */
        $file = $request->files->get('importFile');
        if (!$file) {
            $this->addFlash('danger', 'Aucun fichier envoyé.');
            return $this->redirectToRoute('app_student_index');
        }

        try {
            $jsonContent = file_get_contents($file->getPathname());
            $students = json_decode($jsonContent, true);

            if (!is_array($students)) {
                throw new \Exception('Le fichier JSON n\'est pas valide.');
            }

            foreach ($students as $studentData) {
                $fullName = $studentData['fullName'] ?? null;
                $email = $studentData['email'] ?? null;
                $phone = $studentData['phone'] ?? null;
                $className = $studentData['className'] ?? null;

                if (!$fullName || !$className) {
                    continue;
                }

                $class = $entityManager->getRepository(ClassOccurence::class)->findOneBy(['name' => $className]);
                if (!$class) {
                    continue;
                }

                $user = new \App\Entity\User();
                $user->setFullName($fullName);
                $user->setEmail($email ?: strtolower(str_replace(' ', '.', $fullName)) . rand(1000, 9999) . '@eleve.local');
                $user->setUsername($user->getEmail());
                $user->setPhone($phone);
                $user->setRoles(['ROLE_STUDENT']);
                $user->setSchool($class->getSchool());
                $user->setPassword($this->userPasswordHasher->hashPassword($user, '111111'));
                $entityManager->persist($user);

                $period = $this->currentPeriod;
                $studentClass = new \App\Entity\StudentClass();
                $studentClass->setStudent($user);
                $studentClass->setSchoolClassPeriod($entityManager->getRepository(SchoolClassPeriod::class)
                    ->findOneBy(['classOccurence' => $class, 'period' => $period, 'school' => $this->currentSchool]));
                $entityManager->persist($studentClass);
            }

            $entityManager->flush();
            // Log the operation
            $operationLogger->log(
                'Importation des élèves depuis JSON',
                'INFO',
                'User',
                null,
                null,
                ['school' => $this->currentSchool->getId(), 'period' => $this->currentPeriod->getId()]
            );
            $this->addFlash('success', 'Importation JSON réussie.');
        } catch (\Exception $e) {
            // Log the error
            $operationLogger->log(
                'Erreur lors de l\'importation des élèves depuis JSON',
                'ERROR',
                'User',
                null,
                $e->getMessage(),
                ['school' => $this->currentSchool->getId(), 'period' => $this->currentPeriod->getId()]
            );
            $this->addFlash('danger', 'Erreur lors de l\'importation : ' . $e->getMessage());
        }

        return $this->redirectToRoute('app_student_index');
    }

    #[Route('/student/check', name: 'app_student_check', methods: ['GET'])]
    public function checkStudent(Request $request, EntityManagerInterface $em): JsonResponse
    {
        if (!$this->isGranted('perm', 'users.view')) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        $fullName = $request->query->get('fullName');
        if (!$fullName) {
            return new JsonResponse(['exists' => false]);
        }
        $student = $em->getRepository(User::class)->createQueryBuilder('u')
            ->where('LOWER(u.fullName) = :fullName')
            ->setParameter('fullName', mb_strtolower($fullName))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if (!$student) {
            return new JsonResponse(['exists' => false]);
        }

        // Préparation des infos tuteur si existant
        $tutorPhone = null;
        $tutorName = null;
        $tutorType = null;
        $tutorGender = null;
        if ($student->getTutor()) {
            $tutor = $student->getTutor();
            $tutorPhone = $tutor->getPhone();
            $tutorName = $tutor->getFullName();
            $tutorGender = $tutor->getGender()->value;
            $infos = $tutor->getInfos();
            if ($infos) {
                if (is_string($infos)) {
                    $infosArr = json_decode($infos, true);
                } else {
                    $infosArr = $infos;
                }
                if (isset($infosArr['type'])) {
                    $tutorType = $infosArr['type'];
                }
            }
        }

        return new JsonResponse([
            'exists' => true,
            'dateOfBirth' => $student->getDateOfBirth() ? $student->getDateOfBirth()->format('Y-m-d') : null,
            'placeOfBirth' => $student->getPlaceOfBirth(),
            'gender' => $student->getGender(),
            'tutorPhone' => $tutorPhone,
            'tutorName' => $tutorName,
            'tutorType' => $tutorType,
            'tutorGender' => $tutorGender,
        ]);
    }

    #[Route('/student/duplicate-candidates', name: 'app_student_duplicate_candidates', methods: ['GET'])]
    public function duplicateStudentCandidates(Request $request, EntityManagerInterface $em, \App\Service\StudentNameSimilarityService $similarityService): JsonResponse
    {
        if (!$this->isGranted('perm', 'users.view') && !$this->isGranted('perm', 'students.view')) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        $input = trim($request->query->get('name', ''));
        if (mb_strlen($input) < 5) {
            return $this->json([]);
        }

        // Anciens élèves (comptes ROLE_STUDENT) dont le nom est identique ou
        // proche (seuil 90) de la saisie : réhabiliter plutôt que recréer.
        $allStudents = array_filter($em->getRepository(User::class)->findAll(), function ($user) {
            return in_array('ROLE_STUDENT', $user->getRoles());
        });
        $byName = [];
        $names = [];
        foreach ($allStudents as $user) {
            $byName[mb_strtolower(trim($user->getFullName()))][] = $user;
            $names[trim($user->getFullName())] = true;
        }
        $matched = [];
        foreach ($byName[mb_strtolower($input)] ?? [] as $user) {
            $matched[$user->getId()] = $user;
        }
        foreach ($similarityService->findSimilarNames($input, array_keys($names), 90) as $similarName) {
            foreach ($byName[mb_strtolower(trim($similarName))] ?? [] as $user) {
                $matched[$user->getId()] = $user;
            }
        }

        $candidates = array_map(fn($user) => $this->studentCandidate($user, $em), array_values($matched));
        return $this->json($candidates);
    }

    #[Route('/student/{id}/toggle-enabled', name: 'app_student_toggle_enabled', methods: ['POST'])]
    public function toggleStudentEnabled(User $student, EntityManagerInterface $em, OperationLogger $operationLogger, Request $request, SessionInterface $session): JsonResponse
    {
        if (!$this->isGranted('perm', 'users.edit')) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        if (!$this->csrfValid($request)) {
            return $this->csrfFailureJson();
        }

        /** @var \App\Entity\User|null $currentUser */
        $currentUser = $this->getUser();
        if ($currentUser && $student->getId() === $currentUser->getId()) {
            return new JsonResponse(['error' => 'Vous ne pouvez pas désactiver votre propre compte.'], 400);
        }
        if (in_array('ROLE_SUPER_ADMIN', $student->getRoles())) {
            return new JsonResponse(['error' => 'Impossible de désactiver un super-administrateur.'], 400);
        }

        // La raison est obligatoire pour toute désactivation comme réactivation.
        $reason = trim($request->request->get('reason', ''));
        if ('' === $reason) {
            return new JsonResponse(['error' => 'La raison est obligatoire pour désactiver ou réactiver un compte.'], 400);
        }
        if (mb_strlen($reason) > 255) {
            return new JsonResponse(['error' => 'La raison est trop longue (255 caractères maximum).'], 400);
        }

        $newEnabled = !($student->isEnabled() ?? true);
        $student->setEnabled($newEnabled);
        // Historique de statut (désactivation / réactivation) consultable
        // depuis la page des élèves. L'école et la période de l'action (depuis
        // la session) scopent la désactivation par année scolaire : une
        // réactivation ne comptera que pour l'année où elle a lieu.
        $history = new UserStatusHistory();
        $history->setUser($student);
        $history->setEnabled($newEnabled);
        $history->setPerformedBy($currentUser);
        $history->setReason($reason);
        $schoolPeriod = $em->getRepository(SchoolPeriod::class)->find($session->get('period_id'));
        $school = $em->getRepository(School::class)->find($session->get('school_id'));
        $history->setSchoolPeriod($schoolPeriod);
        // Sans contexte de session (école non choisie) : école du compte.
        $history->setSchool($school ?? $student->getSchool());
        $em->persist($student);
        $em->persist($history);
        try {
            $em->flush();
            $operationLogger->log(
                ($newEnabled ? 'Activation' : 'Désactivation') . ' du compte de ' . $student->getFullName(),
                'SUCCESS',
                'User',
                $student->getId(),
                null,
                ['enabled' => $newEnabled, 'reason' => $reason]
            );
        } catch (\Exception $e) {
            $operationLogger->log(
                'Erreur lors du changement de statut du compte de ' . $student->getFullName(),
                'ERROR',
                'User',
                $student->getId(),
                $e->getMessage(),
                []
            );
            return new JsonResponse(['error' => 'Erreur lors de la mise à jour du compte.'], 500);
        }

        return new JsonResponse([
            'success' => true,
            'enabled' => $newEnabled,
            'message' => $newEnabled ? 'Compte réactivé.' : 'Compte désactivé : la connexion est désormais bloquée.',
        ]);
    }

    #[Route('/student/{id}/status-history', name: 'app_student_status_history', methods: ['GET'])]
    public function studentStatusHistory(User $student, EntityManagerInterface $em): JsonResponse
    {
        if (!$this->isGranted('perm', 'users.view') && !$this->isGranted('perm', 'students.view')) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        $history = $em->getRepository(UserStatusHistory::class)->findBy(['user' => $student], ['id' => 'DESC']);
        $events = array_map(fn($entry) => [
            'enabled' => $entry->isEnabled(),
            'changedAt' => $entry->getChangedAt() ? $entry->getChangedAt()->format('d/m/Y H:i') : null,
            'performedBy' => $entry->getPerformedBy() ? $entry->getPerformedBy()->getFullName() : null,
            'schoolPeriod' => $entry->getSchoolPeriod() ? $entry->getSchoolPeriod()->getName() : null,
            'school' => $entry->getSchool() ? $entry->getSchool()->getName() : null,
            'reason' => $entry->getReason(),
        ], $history);
        return $this->json($events);
    }

    #[Route('/student/rehabilitate', name: 'app_student_rehabilitate', methods: ['POST'])]
    public function rehabilitateStudent(Request $request, EntityManagerInterface $em, SessionInterface $session, OperationLogger $operationLogger): JsonResponse
    {
        // Réhabilitation d'un ancien élève : le compte existe déjà, seule
        // l'inscription est (re)créée → students.create comme l'inscription.
        if (!$this->isGranted('perm', 'students.create')) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        if (!$this->csrfValid($request)) {
            return $this->csrfFailureJson();
        }

        $this->session = $session;
        $this->currentSchool = $em->getRepository(School::class)->find($this->session->get('school_id'));
        $this->currentPeriod = $em->getRepository(SchoolPeriod::class)->find($this->session->get('period_id'));

        $student = $em->getRepository(User::class)->find($request->request->get('userId'));
        $classPeriod = $em->getRepository(SchoolClassPeriod::class)->find($request->request->get('classId'));
        if (!$student) {
            return new JsonResponse(['error' => 'Élève non trouvé.'], 404);
        }
        if (!$classPeriod) {
            return new JsonResponse(['error' => 'Classe non trouvée.'], 404);
        }

        // Déjà inscrit dans une classe de la période en cours ?
        $existing = $em->getRepository(StudentClass::class)->createQueryBuilder('sc')
            ->join('sc.schoolClassPeriod', 'scp')
            ->where('sc.student = :student')
            ->andWhere('scp.period = :period')
            ->andWhere('scp.school = :school')
            ->setParameter('student', $student)
            ->setParameter('period', $this->currentPeriod)
            ->setParameter('school', $this->currentSchool)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        if ($existing) {
            $className = $existing->getSchoolClassPeriod() && $existing->getSchoolClassPeriod()->getClassOccurence()
                ? $existing->getSchoolClassPeriod()->getClassOccurence()->getName()
                : 'inconnue';
            return new JsonResponse([
                'error' => 'Cet élève est déjà inscrit dans la classe ' . $className . ' pour la période en cours.',
            ], 409);
        }

        // Réactivation du compte s'il avait été désactivé au départ de l'élève
        // (la réactivation rejoint alors l'historique de statut).
        if (false === $student->isEnabled()) {
            $student->setEnabled(true);
            $history = new UserStatusHistory();
            $history->setUser($student);
            $history->setEnabled(true);
            $history->setPerformedBy($this->getUser());
            // La réactivation est scopée par l'année scolaire de la
            // réhabilitation : elle ne comptera que pour cette année.
            $history->setSchoolPeriod($this->currentPeriod);
            $history->setSchool($this->currentSchool);
            // Raison automatique : le retour de l'élève est la réactivation.
            $history->setReason('Réhabilitation : réinscription dans la classe '
                . ($classPeriod->getClassOccurence() ? $classPeriod->getClassOccurence()->getName() : 'inconnue'));
            $em->persist($student);
            $em->persist($history);
        }
        $studentClass = new StudentClass();
        $studentClass->setStudent($student);
        $studentClass->setSchoolClassPeriod($classPeriod);
        $em->persist($studentClass);
        try {
            $em->flush();
            $operationLogger->log(
                'Réhabilitation de l\'élève ' . $student->getFullName() . ' dans la classe ' . $classPeriod->getClassOccurence()->getName(),
                'SUCCESS',
                'User',
                $student->getId(),
                null,
                [
                    'school' => $this->currentSchool->getId(),
                    'period' => $this->currentPeriod->getId(),
                    'class' => $classPeriod->getId(),
                ]
            );
        } catch (\Exception $e) {
            $operationLogger->log(
                'Erreur lors de la réhabilitation de l\'élève ' . $student->getFullName(),
                'ERROR',
                'User',
                $student->getId(),
                $e->getMessage(),
                []
            );
            return new JsonResponse(['error' => 'Erreur lors de la réhabilitation.'], 500);
        }

        return new JsonResponse([
            'success' => true,
            'message' => 'Élève réhabilité et inscrit dans la classe ' . $classPeriod->getClassOccurence()->getName() . '.',
        ]);
    }

    #[Route('/study-levels/list', name: 'app_study_levels_list', methods: ['GET'])]
    public function studyLevelsList(EntityManagerInterface $em): JsonResponse
    {
        if (!$this->isGranted('perm', 'users.view')) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        $levels = $em->getRepository(\App\Entity\StudyLevel::class)->findAll();
        $result = [];
        foreach ($levels as $level) {
            $result[] = [
                'id' => $level->getId(),
                'name' => $level->getName(),
            ];
        }
        return new JsonResponse($result);
    }

    #[Route('/classes/by-level', name: 'app_classes_by_level', methods: ['GET'])]
    public function classesByLevel(SessionInterface $session, Request $request, EntityManagerInterface $em): JsonResponse
    {
        if (!$this->isGranted('perm', 'users.view')) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        $levelId = $request->query->get('level');
        if (!$levelId) {
            return new JsonResponse([]);
        }
        $this->session = $session;
        $this->currentPeriod = $em->getRepository(SchoolPeriod::class)->find($this->session->get('period_id'));
        $this->currentSchool = $em->getRepository(School::class)->find($this->session->get('school_id'));
        $classes = $em->getRepository(\App\Entity\SchoolClassPeriod::class)
            ->createQueryBuilder('c')
            ->join('c.classOccurence', 'co')
            ->join('co.classe', 'cl')
            ->join('cl.studyLevel', 'sl')
            ->where('sl.id = :level')
            ->andWhere('c.period = :period')
            ->andWhere('c.school=:school')
            ->setParameter('level', $levelId)
            ->setParameter('period', $this->currentPeriod)
            ->setParameter('school', $this->currentSchool)
            ->getQuery()
            ->getResult();
        $result = [];
        foreach ($classes as $class) {
            $result[] = [
                'id' => $class->getId(),
                'name' => $class->getClassOccurence()->getName(),
            ];
        }
        return new JsonResponse($result);
    }

    #[Route('/class/payment-modals', name: 'app_class_payment_modals', methods: ['GET'])]
    public function classPaymentModals(Request $request, EntityManagerInterface $em): JsonResponse
    {
        if (!$this->isGranted('perm', 'users.view')) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        $classId = $request->query->get('classId');
        if (!$classId) {
            return new JsonResponse([]);
        }
        $classPeriod = $em->getRepository(\App\Entity\SchoolClassPeriod::class)->find($classId);
        if (!$classPeriod) {
            return new JsonResponse([]);
        }
        $modals = $classPeriod->getPaymentModals()->toArray();
        $result = [];
        //tri des modals par priorité
        usort($modals, function ($a, $b) {
            return $a->getModalPriority() <=> $b->getModalPriority();
        });
        foreach ($modals as $modal) {
            $result[] = [
                'label' => $modal->getLabel(),
                'amount' => $modal->getAmount(),
                'modalType' => $modal->getModalType(),
                'dueDate' => $modal->getDueDate() ? $modal->getDueDate()->format('Y-m-d') : null,
            ];
        }
        return new JsonResponse($result);
    }

    #[Route('/student/register', name: 'app_student_register', methods: ['POST'])]
    public function registerStudent(Request $request, EntityManagerInterface $em, SessionInterface $session, StringHelper $stringHelper, OperationLogger $operationLogger): JsonResponse
    {
        // Inscription d'un élève (existant ou nouveau) : le compte est créé
        // côté back-office, la permission pertinente est students.create
        // (comme le formulaire de création d'élève).
        if (!$this->isGranted('perm', 'students.create')) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        if (!$this->csrfValid($request)) {
            return $this->csrfFailureJson();
        }

        $data = $request->request;
        $this->session = $session;
        $this->currentSchool = $em->getRepository(School::class)->find($this->session->get('school_id'));
        $this->currentPeriod = $em->getRepository(SchoolPeriod::class)->find($this->session->get('period_id'));

        // Cas élève existant (sélectionné dans le DataTable)
        if ($request->request->get('studentId')) {
            $student = $em->getRepository(User::class)->find($request->request->get('studentId'));
            if (!$student) {
                return $this->json(['error' => 'Élève non trouvé.'], 404);
            }
            // Lier à la classe sélectionnée (StudentClass)
            $classPeriod = $em->getRepository(SchoolClassPeriod::class)->find($data->get('classSelect'));
            if ($classPeriod) {
                $studentClass = new StudentClass();
                $studentClass->setStudent($student);
                $studentClass->setSchoolClassPeriod($classPeriod);
                // Log the operation
                        $operationLogger->log(
                            'Enregistrement de l\'élève '.$student->getFullName(),
                            'Success',
                            'User',
                            $studentClass->getId(),
                            null,
                            [
                                'student'=>$student->getId(),
                                'school'=>$this->currentSchool->getId()
                            ]
                        );
                $em->persist($studentClass);
            }
            // Paiement initial (SchoolClassAdmissionPayment)
            $initialPayment = floatval($data->get('initialPayment'));
            $paymentDate = $data->get('dateInscription') ? new \DateTime($data->get('dateInscription')) : new \DateTime();
            if ($initialPayment > 0 && $classPeriod) {
                $modalities = $em->getRepository(SchoolClassPaymentModal::class)->findBy(
                    ['schoolClassPeriod' => $classPeriod, 'school' => $this->currentSchool, 'schoolPeriod' => $this->currentPeriod, 'modalType' => 'base'],
                    ['modalPriority' => 'ASC']
                );
                if (!$modalities) {
                    return $this->json(['error' => 'Aucune modalité trouvée pour cette classe.'], Response::HTTP_NOT_FOUND);
                }
                $totalToPay = array_reduce($modalities, function ($carry, $modal) {
                    return $carry + $modal->getAmount();
                }, 0);
                $school = $this->currentSchool;
                $schoolPeriod = $this->currentPeriod;
                $totalRemainingToPay = array_reduce($modalities, function ($carry, $modal) use ($em, $student, $classPeriod, $school, $schoolPeriod) {
                    $totalPaidForModal = $em->getRepository(SchoolClassAdmissionPayment::class)->getTotalPaidForModal($modal, $student, $classPeriod, $school, $schoolPeriod);
                    $remainingToPay = $modal->getAmount() - $totalPaidForModal;
                    return $carry + max(0, $remainingToPay);
                }, 0);
                if ($initialPayment > $totalToPay) {
                    return $this->json([
                        'error' => 'Le montant émis dépasse le total à payer global pour les modalités de type base. Total à payer : ' . number_format($totalToPay, 2, ',', ' ') . ' €',
                    ], Response::HTTP_BAD_REQUEST);
                }
                if ($initialPayment > $totalRemainingToPay) {
                    return $this->json([
                        'error' => 'Le montant émis dépasse le reste à payer global pour les modalités de base. Reste à payer : ' . number_format($totalRemainingToPay, 2, ',', ' ') . ' €',
                    ], Response::HTTP_BAD_REQUEST);
                }
                $remainingAmount = $initialPayment;
                foreach ($modalities as $modal) {
                    // Récupère le montant total des réductions approuvées pour cette modalité et cet élève
                    $totalReduction = $em->getRepository(AdmissionReductions::class)
                        ->getTotalReductionForModal($modal, $student, $classPeriod, $school, $schoolPeriod, true);

                    // Montant à payer pour la modalité après réduction
                    $modalAmount = max(0, $modal->getAmount() - $totalReduction);

                    $totalPaidForModal = $em->getRepository(SchoolClassAdmissionPayment::class)
                        ->getTotalPaidForModal($modal, $student, $classPeriod, $school, $schoolPeriod);

                    $remainingToPay = $modalAmount - $totalPaidForModal;

                    if ($remainingToPay > 0 && $remainingAmount > 0) {
                        $paymentAmount = min($remainingToPay, $remainingAmount);
                        $payment = new SchoolClassAdmissionPayment();
                        $payment->setPaymentModal($modal);
                        $payment->setPaymentAmount($paymentAmount);
                        $payment->setPaymentDate($paymentDate);
                        $payment->setSchoolClass($classPeriod);
                        $payment->setSchool($school);
                        $payment->setSchoolPeriod($schoolPeriod);
                        $payment->setStudent($student);
                        $payment->setModalType('base');
                        $em->persist($payment);
                        $remainingAmount -= $paymentAmount;
                        // Log the operation
                        $operationLogger->log(
                            'Paiement pour modalité ' . $modal->getLabel() . ' de l\'élève ' . $student->getFullName(),
                            'Success',
                            'SchoolClassAdmissionPayment',
                            $payment->getId(),
                            null,
                            [
                                'student' => $student->getId(),
                                'schoolclassperiod' => $classPeriod->getId(),
                                'school' => $this->currentSchool->getId(),
                                'period' => $this->currentPeriod->getId(),
                                'amount' => $paymentAmount,
                            ]
                        );
                    }
                    if ($remainingAmount <= 0) {
                        break;
                    }
                }
            }
            try {
                $em->flush();
                // Log the operation
                $operationLogger->log(
                    'Enregistrement de l\'élève ' . $student->getFullName(),
                    'INFO',
                    'User',
                    $student->getId(),
                    null,
                    [
                        'student' => $student->getId(),
                        'schoolclassperiod' => $classPeriod->getId(),
                        'school' => $this->currentSchool->getId(),
                        'period' => $this->currentPeriod->getId()
                    ]
                );
            } catch (\Exception $e) {
                // Log the error
                $operationLogger->log(
                    'Erreur lors de la sauvegarde des paiements',
                    'ERROR',
                    'SchoolClassAdmissionPayment',
                    null,
                    $e->getMessage(),
                    [
                        'student' => $student->getId(),
                        'schoolclassperiod' => $classPeriod->getId(),
                        'school' => $this->currentSchool->getId(),
                        'period' => $this->currentPeriod->getId()
                    ]
                );
                return $this->json([
                    'error' => "Erreur lors de la sauvegarde des paiements : " . $e->getMessage()
                ], Response::HTTP_INTERNAL_SERVER_ERROR);
            }
            // Récupérer le dernier paiement créé pour cet élève, cette classe, cette période
            $lastPayment = $em->getRepository(SchoolClassAdmissionPayment::class)->findBy([
                'student' => $student,
                'schoolClassPeriod' => $classPeriod,
                'schoolPeriod' => $this->currentPeriod
            ], ['id' => 'DESC']);
            $paymentIds = "[";
            $i = 0;
            foreach ($lastPayment as $payment) {
                if ($i > 0) {
                    $paymentIds .= ",";
                }
                $paymentIds .= $payment->getId();
                $i++;
            }
            $paymentIds .= "]";
            return $this->json([
                'success' => true,
                'message' => 'Inscription élève existant réussie.',
                'paymentId' => $paymentIds,
                'studentId' => $student->getId(),
                'classId' => $classPeriod ? $classPeriod->getId() : null
            ]);
        }

        // Création de l'élève (User)
        $student = new User();
        $student->setDateOfBirth($data->get('dateOfBirth') ? new \DateTime($data->get('dateOfBirth')) : null);
        $student->setPlaceOfBirth($data->get('placeOfBirth'));
        $student->setGender(GenderEnum::fromAny($data->get('gender')));
        $student->setNationalRegistrationNumber($data->get('nationalRegistrationNumber') ?? null);
        // Génération du registrationNumber unique
        $acronym = $this->currentSchool->getAcronym();
        $registrationNumber = null;
        $maxTries = 10;
        do {
            $random = str_pad(strval(random_int(0, 9999)), 4, '0', STR_PAD_LEFT);
            $candidate = $acronym . $random;
            $exists = $em->getRepository(User::class)->findOneBy(['registrationNumber' => $candidate]);
            if (!$exists) {
                $registrationNumber = $candidate;
                break;
            }
            $maxTries--;
        } while ($maxTries > 0);
        $student->setRegistrationNumber($registrationNumber);
        $photo = $request->files->get('photo');
        if ($photo instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
            try {
                $photoFile = $photo->getClientOriginalName();
                $photoPath = 'uploads/' . $photoFile;
                $photo->move('public/' . $photoPath);
                $student->setPhoto($photoFile);
                $imageOptimizer = new ImageOptimizer();
                $imageOptimizer->optimize('public/' . $photoPath);
            } catch (\Exception $e) {
                return $this->json([
                    'error' => "Erreur lors de l'upload de la photo : " . $e->getMessage()
                ], \Symfony\Component\HttpFoundation\Response::HTTP_INTERNAL_SERVER_ERROR);
            }
        }
        $student->setRoles(['ROLE_STUDENT']);
        $student->setSchool($this->currentSchool);
        $student->setEnabled(true);

        // Nettoyage du nom de l'élève avec StringHelper
        $fullName = $stringHelper->toUpperNoAccent($data->get('fullName'));
        $student->setFullName($fullName);

        // Génération automatique de l'email de l'élève (un seul point entre les éléments, email unique)
        $studentEmailBase = strtolower(preg_replace('/\s+/', '.', trim($data->get('fullName'))));
        do {
            $studentEmail = $studentEmailBase . random_int(1000, 9999) . '@eleve.local';
            $emailExists = $em->getRepository(User::class)->findOneBy(['email' => $studentEmail]);
        } while ($emailExists);
        $student->setEmail($studentEmail);
        $student->setUsername($studentEmail);
        $student->setPassword($this->userPasswordHasher->hashPassword($student, '111111')); // Mot de passe temporaire

        // Gestion du tuteur
        $tutorName = $data->get('tutorName') ? $stringHelper->toUpperNoAccent($data->get('tutorName')) : null;
        $tutorPhone = $data->get('tutorPhone');
        $tutorType = $data->get('tutorType');
        $tutorGender = $data->get('tutorGender');
        $tutor = null;
        if ($tutorPhone) {
            $tutor = $em->getRepository(User::class)->findOneBy(['phone' => $tutorPhone, 'fullName' => $tutorName]);
            if (!$tutor) {
                $tutor = new User();
                $tutor->setFullName($tutorName);
                $tutor->setPhone($tutorPhone);
                $tutor->setGender(GenderEnum::fromAny($tutorGender));
                $tutor->setRoles(['ROLE_TUTOR']);
                $tutor->setSchool($this->currentSchool);
                $tutor->setEnabled(true);
                $tutor->setInfos(json_encode(['type' => $tutorType]));
                // Génération automatique de l'email du tuteur (un seul point entre les éléments, email unique)
                $tutorEmailBase = strtolower(preg_replace('/\s+/', '.', trim($data->get('tutorName'))));
                do {
                    $tutorEmail = $tutorEmailBase . random_int(1000, 9999) . '@parent.local';
                    $emailExists = $em->getRepository(User::class)->findOneBy(['email' => $tutorEmail]);
                } while ($emailExists);
                $tutor->setEmail($tutorEmail);
                $tutor->setUsername($tutorEmail);
                $tutor->setPassword($this->userPasswordHasher->hashPassword($tutor, '000000')); // Mot de passe temporaire
                $em->persist($tutor);
                // Log the operation
                $operationLogger->log(
                    'Enregistrement du parent de l\'élève ' . $student->getFullName(),
                    'Success',
                    'User',
                    $tutor->getId(),
                    null,
                    [
                        'student' => $student->getId(),
                        'school' => $this->currentSchool->getId(),
                        'period' => $this->currentPeriod->getId()
                    ]
                );
            }
            $student->setTutor($tutor);
        }
        $em->persist($student);
        try{
            $em->flush();
        // Log the operation
        $operationLogger->log(
            'Enregistrement de l\'élève ' . $student->getFullName(),
            'Success',
            'User',
            $student->getId(),
            null,
            [
                'tutor' => $tutor->getId(),
                'school' => $this->currentSchool->getId(),
                'period' => $this->currentPeriod->getId()
            ]
        );
        } catch (\Exception $e) {
            // log the error
            $operationLogger->log(
                'Enregistrement de l\'élève ' . $student->getFullName(),
                'ERROR',
                'User',
                $student->getId(),
                $e->getMessage(),
                [
                    'tutor' => $tutor->getId(),
                    'school' => $this->currentSchool->getId()
                ]
            );
            return $this->json([
                'error' => "Erreur lors de l'enregistrement de l'élève : " . $e->getMessage()
            ], \Symfony\Component\HttpFoundation\Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        // Lier à la classe sélectionnée (StudentClass)
        $classPeriod = $em->getRepository(SchoolClassPeriod::class)->find($data->get('classSelect'));
        if ($classPeriod) {
            $studentClass = new StudentClass();
            $studentClass->setStudent($student);
            $studentClass->setSchoolClassPeriod($classPeriod);
            $em->persist($studentClass);
        }

        // Paiement initial (SchoolClassAdmissionPayment)
        $initialPayment = floatval($data->get('initialPayment'));
        if ($initialPayment > 0 && $classPeriod) {
            $modalities = $em->getRepository(SchoolClassPaymentModal::class)->findBy(
                ['schoolClassPeriod' => $classPeriod, 'school' => $this->currentSchool, 'schoolPeriod' => $this->currentPeriod, 'modalType' => 'base'],
                ['modalPriority' => 'ASC']
            );

            if (!$modalities) {
                return $this->json(['error' => 'Aucune modalité trouvée pour cette classe.'], Response::HTTP_NOT_FOUND);
            }

            // Calculer le total global à payer pour les modalités de type 'base'
            $totalToPay = array_reduce($modalities, function ($carry, $modal) {
                return $carry + $modal->getAmount();
            }, 0);

            $school = $this->currentSchool;
            $schoolPeriod = $this->currentPeriod;

            // Calculer le reste à payer global pour les modalités de type 'base'
            $totalRemainingToPay = array_reduce($modalities, function ($carry, $modal) use ($em, $student, $classPeriod, $school, $schoolPeriod) {
                $totalPaidForModal = $em->getRepository(SchoolClassAdmissionPayment::class)->getTotalPaidForModal($modal, $student, $classPeriod, $school, $schoolPeriod);
                $remainingToPay = $modal->getAmount() - $totalPaidForModal;
                return $carry + max(0, $remainingToPay); // Ajouter uniquement les montants restants positifs
            }, 0);

            // Vérifier que le montant émis n'est pas supérieur au total global
            if ($initialPayment > $totalToPay) {
                return $this->json([
                    'error' => 'Le montant émis dépasse le total à payer global pour les modalités de type base. Total à payer : ' . number_format($totalToPay, 2, ',', ' ') . ' €',
                ], Response::HTTP_BAD_REQUEST);
            }

            // Vérifier que le montant émis n'est pas supérieur au reste à payer global
            if ($initialPayment > $totalRemainingToPay) {
                return $this->json([
                    'error' => 'Le montant émis dépasse le reste à payer global pour les modalités de base. Reste à payer : ' . number_format($totalRemainingToPay, 2, ',', ' ') . ' €',
                ], Response::HTTP_BAD_REQUEST);
            }

            $remainingAmount = $initialPayment; // Montant restant à allouer
            $payments = []; // Stocker les paiements effectués
            foreach ($modalities as $modal) {
                // Récupère le montant total des réductions approuvées pour cette modalité et cet élève
                $totalReduction = $em->getRepository(AdmissionReductions::class)
                    ->getTotalReductionForModal($modal, $student, $classPeriod, $school, $schoolPeriod, true);

                // Montant à payer pour la modalité après réduction
                $modalAmount = max(0, $modal->getAmount() - $totalReduction);

                $totalPaidForModal = $em->getRepository(SchoolClassAdmissionPayment::class)
                    ->getTotalPaidForModal($modal, $student, $classPeriod, $school, $schoolPeriod);

                $remainingToPay = $modalAmount - $totalPaidForModal;

                if ($remainingToPay > 0 && $remainingAmount > 0) {
                    $paymentAmount = min($remainingToPay, $remainingAmount);
                    $payment = new SchoolClassAdmissionPayment();
                    $payment->setPaymentModal($modal);
                    $payment->setPaymentAmount($paymentAmount);
                    $payment->setPaymentDate(new \DateTime());
                    $payment->setSchoolClass($classPeriod);
                    $payment->setSchool($school);
                    $payment->setSchoolPeriod($schoolPeriod);
                    $payment->setStudent($student);
                    $payment->setModalType('base');

                    $em->persist($payment);

                    // Ajouter le paiement à la liste des paiements
                    $payments[] = [
                        'modalId' => $modal->getId(),
                        'modalLabel' => $modal->getLabel(),
                        'paidAmount' => $paymentAmount,
                    ];

                    // Décrémenter le montant restant
                    $remainingAmount -= $paymentAmount;
                    // Log the operation
                    $operationLogger->log(
                        'Paiement pour modalité',
                        'Success',
                        'SchoolClassAdmissionPayment',
                        $payment->getId(),
                        null,
                        [
                            'student' => $student->getId(),
                            'schoolclassperiod' => $classPeriod->getId()
                        ]
                    );
                }



                // Si le montant restant est 0, arrêter la boucle
                if ($remainingAmount <= 0) {
                    break;
                }
            }
        }

        try{
            $em->flush();
            // log the operation
            $operationLogger->log(
                'Enregistrement de l\'élève ' . $student->getFullName(),
                'SUCCESS',
                'User',
                $student->getId(),
                null,
                [
                    'tutor' => $tutor->getId(),
                    'school' => $this->currentSchool->getId(),
                    'period' => $this->currentPeriod->getId()
                ]
            );
        } catch (\Exception $e) {
            // log the error
            $operationLogger->log(
                'Erreur lors de l\'enregistrement de l\'élève ' . $student->getFullName(),
                'ERROR',
                'User',
                $student->getId(),
                $e->getMessage(),
                [
                    'tutor' => $tutor->getId(),
                    'school' => $this->currentSchool->getId(),
                    'period' => $this->currentPeriod->getId()
                ]
            );
            return $this->json([
                'error' => "Erreur lors de l'enregistrement de l'élève : " . $e->getMessage()
            ], \Symfony\Component\HttpFoundation\Response::HTTP_INTERNAL_SERVER_ERROR);
        }
        // Récupérer le dernier paiement créé pour cet élève, cette classe, cette période
        $lastPayment = $em->getRepository(SchoolClassAdmissionPayment::class)->findBy([
            'student' => $student,
            'schoolClassPeriod' => $classPeriod,
            'schoolPeriod' => $this->currentPeriod
        ], ['id' => 'DESC']);
        $paymentIds = "[";
        $i = 0;
        foreach ($lastPayment as $payment) {
            if ($i > 0) $paymentIds .= ",";
            $paymentIds .= $payment->getId();
            $i++;
        }
        $paymentIds .= "]";
        return new JsonResponse([
            'success' => true,
            'message' => 'Élève inscrit avec succès.',
            'paymentId' => $paymentIds,
            'studentId' => $student->getId(),
            'classId' => $classPeriod ? $classPeriod->getId() : null
        ]);
    }

    #[Route('/student/similar-names', name: 'app_student_similar_names', methods: ['GET'])]
    public function getSimilarStudentNames(Request $request, EntityManagerInterface $em, \App\Service\StudentNameSimilarityService $similarityService): JsonResponse
    {
        if (!$this->isGranted('perm', 'users.view')) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        $input = trim($request->query->get('name', ''));
        if (mb_strlen($input) < 5) {
            return $this->json([]);
        }
        $students = $em->getRepository(User::class)->findAll();
        $students = array_filter($students, function ($student) {
            return in_array('ROLE_STUDENT', $student->getRoles());
        });
        $names = array_unique(array_map(fn($s) => $s->getFullName(), $students));
        $matches = $similarityService->findSimilarNames($input, $names, 90);
        return $this->json($matches);
    }

    #[Route('/user/update', name: 'app_user_update', methods: ['POST'])]
    public function updateUser(
        Request $request,
        EntityManagerInterface $entityManager,
        UserPasswordHasherInterface $passwordHasher,
        OperationLogger $operationLogger
    ): JsonResponse
    {
        if (!$this->isGranted('perm', 'users.edit')) {
            return new JsonResponse(['error' => 'Accès refusé'], 403);
        }

        if (!$this->csrfValid($request)) {
            return $this->csrfFailureJson();
        }

        $userId = $request->request->get('id');
        $username = $request->request->get('username');
        $fullname = $request->request->get('fullname');
        $email = $request->request->get('email');
        $phone = $request->request->get('phone');
        $address = $request->request->get('address');
        $password = $request->request->get('password');

        if (!$userId) {
            return new JsonResponse(['error' => 'Utilisateur introuvable.'], 404);
        }
        $user = $entityManager->getRepository(User::class)->find($userId);
        if (!$user) {
            return new JsonResponse(['error' => 'Utilisateur introuvable.'], 404);
        }

        $user->setUsername($username);
        $user->setFullName($fullname);
        $user->setEmail($email);
        $user->setPhone($phone);
        $user->setAddress($address);
        if ($password) {
            $user->setPassword($passwordHasher->hashPassword($user, $password));
        }

        $entityManager->persist($user);
        try{
            $entityManager->flush();
            // log the operation
            $operationLogger->log(
                'Mise à jour de l\'utilisateur ' . $user->getFullName(),
                'SUCCESS',
                'User',
                $user->getId(),
                null,
                [
                    'school' => $this->currentSchool->getId(),
                    'period' => $this->currentPeriod->getId()
                ]
            );
        } catch (\Exception $e) {
            // log the error
            $operationLogger->log(
                'Erreur lors de la mise à jour de l\'utilisateur ' . $user->getFullName(),
                'ERROR',
                'User',
                $user->getId(),
                $e->getMessage(),
                [
                    'school' => $this->currentSchool->getId(),
                    'period' => $this->currentPeriod->getId()
                ]
            );
            return new JsonResponse(['error' => 'Erreur lors de la mise à jour de l\'utilisateur : ' . $e->getMessage()], 500);
        }

        return new JsonResponse(['success' => 'Utilisateur mis à jour avec succès.']);
    }

    /**
     * Fiche « ancien élève » affichée dans la détection de doublons :
     * identité, matricule, statut du compte et dernière classe connue.
     */
    private function studentCandidate(User $student, EntityManagerInterface $em): array
    {
        $lastClass = $em->getRepository(StudentClass::class)->findOneBy(
            ['student' => $student],
            ['id' => 'DESC']
        );
        $lastClassPeriod = $lastClass ? $lastClass->getSchoolClassPeriod() : null;
        return [
            'id' => $student->getId(),
            'fullName' => $student->getFullName(),
            'nationalRegistrationNumber' => $student->getNationalRegistrationNumber(),
            'disabled' => false === $student->isEnabled(),
            'lastClass' => $lastClassPeriod && $lastClassPeriod->getClassOccurence()
                ? $lastClassPeriod->getClassOccurence()->getName()
                : null,
            'lastPeriod' => $lastClassPeriod && $lastClassPeriod->getPeriod()
                ? $lastClassPeriod->getPeriod()->getName()
                : null,
        ];
    }
}
