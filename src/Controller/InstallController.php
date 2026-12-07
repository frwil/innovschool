<?php

namespace App\Controller;

use App\Contract\GenderEnum;
use App\Entity\School;
use App\Entity\SchoolClassPeriod;
use App\Entity\SchoolPeriod;
use App\Entity\User;
use App\EventSubscriber\FpmReloadSubscriber;
use App\Repository\AppLicenseRepository;
use App\Repository\SchoolPeriodRepository;
use App\Service\LicenseCrypto;
use App\Service\LicenseManager;
use App\Service\PermissionSyncService;
use App\Service\ReferenceDataSeeder;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Wizard d'installation (premier démarrage) et de réinstallation.
 * Accessible uniquement quand `installed.lock` est absent (voir
 * InstallationCheckListener). Sans licence valide, l'application est
 * bloquée : la licence d'installation signée est activée ici.
 */
#[Route('/install')]
class InstallController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserPasswordHasherInterface $passwordHasher,
        private LicenseManager $licenseManager,
        private LicenseCrypto $licenseCrypto,
        private AppLicenseRepository $licenseRepo,
        private SchoolPeriodRepository $periodRepo,
        private FpmReloadSubscriber $fpmReload,
        private PermissionSyncService $permissionSync,
        private ReferenceDataSeeder $referenceData,
        private string $projectDir,
    ) {}

    #[Route('', name: 'app_install', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('install/wizard.html.twig', $this->buildViewData());
    }

    #[Route('', name: 'app_install_action', methods: ['POST'])]
    public function action(Request $request): Response
    {
        $action = (string) $request->request->get('action', '');

        try {
            match ($action) {
                'generate_install_id' => $this->generateInstallId(),
                'create_superadmin'    => $this->createSuperadmin($request),
                'create_school'        => $this->createSchool($request),
                'create_period'        => $this->createPeriod($request),
                'change_db_password'   => $this->changeDbPassword($request),
                'activate_license'     => $this->activateLicense($request),
                'issue_license'        => $this->issueLicense($request),
                'wipe_confirm'         => $this->wipe($request),
                'sync_schema'          => $this->syncSchema(),
                'finish'               => $this->finish(),
                default                => throw new \InvalidArgumentException('Action inconnue.'),
            };
        } catch (\Throwable $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('app_install');
    }

    // ── Actions ─────────────────────────────────────────────────────────────

    private function generateInstallId(): void
    {
        if ($this->licenseManager->getInstallId() !== '') {
            $this->addFlash('info', 'Un identifiant d\'installation existe déjà (APP_INSTALL_ID).');
            return;
        }
        $id = 'INST-' . strtoupper(bin2hex(random_bytes(6)));
        $this->writeEnvLine('APP_INSTALL_ID', $id);
        $this->addFlash('success', sprintf(
            'Identifiant d\'installation généré (%s) et écrit dans .env. Il sera actif après le redémarrage du conteneur php (automatique en fin de setup).',
            $id
        ));
    }

    private function createSuperadmin(Request $request): void
    {
        $username = trim((string) $request->request->get('username'));
        $email    = trim((string) $request->request->get('email'));
        $fullName = trim((string) $request->request->get('full_name'));
        $gender   = in_array($request->request->get('gender'), ['male', 'female'], true)
            ? GenderEnum::from((string) $request->request->get('gender'))
            : GenderEnum::MALE;
        $password = (string) $request->request->get('password');
        $confirm  = (string) $request->request->get('password_confirm');

        if ($username === '' || $email === '' || $fullName === '') {
            throw new \InvalidArgumentException('Nom d\'utilisateur, email et nom complet sont requis.');
        }
        if (strlen($password) < 8 || $password !== $confirm) {
            throw new \InvalidArgumentException('Le mot de passe doit faire au moins 8 caractères et être identique dans les deux champs.');
        }
        if ($this->em->getRepository(User::class)->findOneBy(['username' => $username])
            || $this->em->getRepository(User::class)->findOneBy(['email' => $email])) {
            throw new \InvalidArgumentException('Un compte avec cet identifiant ou cet email existe déjà.');
        }

        $user = new User();
        $user->setUsername($username);
        $user->setEmail($email);
        $user->setFullName($fullName);
        $user->setGender($gender);
        $user->setRoles(['ROLE_SUPER_ADMIN', 'ROLE_ADMIN', 'ROLE_BASE']);
        $user->setEnabled(true);
        $user->setRepeated(false);
        $user->setResetPassword(false);
        $user->setCreatedAt(new \DateTime());
        $user->setPassword($this->passwordHasher->hashPassword($user, $password));

        $this->em->persist($user);
        $this->em->flush();
        $this->addFlash('success', sprintf('Compte superadmin « %s » créé.', $username));
    }

    private function createSchool(Request $request): void
    {
        $name         = trim((string) $request->request->get('name'));
        $acronym      = trim((string) $request->request->get('acronym'));
        $address      = trim((string) $request->request->get('address'));
        $contactName  = trim((string) $request->request->get('contact_name'));
        $contactEmail = trim((string) $request->request->get('contact_email'));
        $contactPhone = trim((string) $request->request->get('contact_phone'));

        if ($name === '' || $acronym === '' || $address === '' || $contactName === '' || $contactEmail === '') {
            throw new \InvalidArgumentException('Tous les champs de l\'établissement sont obligatoires.');
        }

        $repo = $this->em->getRepository(School::class);
        do {
            $schoolNumber = strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $acronym) ?: 'SCH', 0, 5)) . random_int(100000, 999999);
            $existing = $repo->findOneBy(['schoolNumber' => $schoolNumber]);
        } while ($existing);

        $school = new School();
        $school->setName($name);
        $school->setAcronym($acronym);
        $school->setAddress($address);
        $school->setContactName($contactName);
        $school->setContactEmail($contactEmail);
        $school->setContactPhone($contactPhone);
        $school->setSchoolNumber($schoolNumber);
        $school->setCreatedAt(new \DateTime());

        $this->em->persist($school);
        $this->em->flush();
        $this->addFlash('success', sprintf('Établissement « %s » créé.', $name));
    }

    private function createPeriod(Request $request): void
    {
        $name = trim((string) $request->request->get('name'));
        if ($name === '') {
            throw new \InvalidArgumentException('Le nom de l\'année scolaire est requis.');
        }
        if ($this->periodRepo->findOneBy(['name' => $name])) {
            throw new \InvalidArgumentException('Cette année scolaire existe déjà.');
        }

        $period = new SchoolPeriod();
        $period->setName($name);
        $period->setEnabled(true);
        $period->setPreviousPeriod($this->periodRepo->findLatest());

        $this->em->persist($period);
        $this->em->flush();
        $this->addFlash('success', sprintf('Année scolaire « %s » créée.', $name));
    }

    private function changeDbPassword(Request $request): void
    {
        $new1 = (string) $request->request->get('new_password');
        $new2 = (string) $request->request->get('new_password_confirm');

        if (strlen($new1) < 8 || $new1 !== $new2) {
            throw new \InvalidArgumentException('Le mot de passe MySQL doit faire au moins 8 caractères et être identique dans les deux champs.');
        }

        $dsn  = $this->parseDatabaseUrl();
        $conn = $this->em->getConnection();

        try {
            $conn->executeStatement(sprintf("ALTER USER '%s'@'%%' IDENTIFIED BY :pwd", $dsn['user']), ['pwd' => $new1]);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Impossible de changer le mot de passe MySQL : ' . $e->getMessage());
        }

        // MySQL a DEUX comptes root distincts : 'root'@'%' (TCP distant) et
        // 'root'@'localhost' (socket/127.0.0.1). Sans ce second ALTER, les
        // connexions locales (mysqldump sans -h, backup.ps1, -h 127.0.0.1)
        // échouent en « access denied for user 'root'@'localhost' ».
        try {
            $conn->executeStatement(sprintf("ALTER USER '%s'@'localhost' IDENTIFIED BY :pwd", $dsn['user']), ['pwd' => $new1]);
        } catch (\Throwable) {
            // Compte absent sur certaines installations : rien à faire.
        }

        // Vérification avec le nouveau mot de passe avant de toucher aux fichiers.
        $pdo = new \PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s', $dsn['host'], $dsn['port'], $dsn['dbname']),
            $dsn['user'],
            $new1
        );
        $pdo->query('SELECT 1');

        $backupEnv  = is_file($this->projectDir . '/.env') ? file_get_contents($this->projectDir . '/.env') : null;
        $backupProd = is_file($this->projectDir . '/.env.prod') ? file_get_contents($this->projectDir . '/.env.prod') : null;

        try {
            $this->writeDatabaseUrlIn($this->projectDir . '/.env', $dsn, $new1);
            $this->writeDatabaseUrlIn($this->projectDir . '/.env.prod', $dsn, $new1);
            @unlink($this->projectDir . '/.env.local.php');
        } catch (\Throwable $e) {
            // Rollback du mot de passe si l'écriture échoue (les deux comptes).
            try {
                $conn->executeStatement(sprintf("ALTER USER '%s'@'%%' IDENTIFIED BY :pwd", $dsn['user']), ['pwd' => $dsn['password']]);
            } catch (\Throwable) {
            }
            try {
                $conn->executeStatement(sprintf("ALTER USER '%s'@'localhost' IDENTIFIED BY :pwd", $dsn['user']), ['pwd' => $dsn['password']]);
            } catch (\Throwable) {
            }
            if ($backupEnv !== null) {
                file_put_contents($this->projectDir . '/.env', $backupEnv);
            }
            if ($backupProd !== null) {
                file_put_contents($this->projectDir . '/.env.prod', $backupProd);
            }
            throw new \RuntimeException('Écriture de la configuration impossible (rollback effectué) : ' . $e->getMessage());
        }

        // Rechargement PHP-FPM différé à la fin de la requête (kernel.terminate) :
        // les nouveaux workers liront le nouveau DATABASE_URL sans couper la
        // réponse en cours (un SIGUSR2 immédiat provoquait un 502 Bad Gateway).
        $this->fpmReload->requestReload();

        $this->addFlash('success', 'Mot de passe MySQL modifié. Les fichiers .env/.env.prod ont été mis à jour et PHP-FPM rechargé. ATTENTION : ne supprimez pas le volume database_data, sinon le conteneur réinitialisera le mot de passe par défaut.');
    }

    private function activateLicense(Request $request): void
    {
        /** @var UploadedFile|null $file */
        $file = $request->files->get('license_file');
        if (!$file || !$file->isValid()) {
            throw new \InvalidArgumentException('Veuillez sélectionner un fichier de licence valide.');
        }
        if ($file->getSize() > 65536) {
            throw new \InvalidArgumentException('Fichier de licence trop volumineux.');
        }
        $document = $this->licenseCrypto->parseDocument($file->getContent());
        $license  = $this->licenseManager->applyDocument($document, $this->em);
        $this->addFlash('success', sprintf('Licence activée (type %s).', strtoupper($license->getLicenseType())));
    }

    private function issueLicense(Request $request): void
    {
        $secretKey = null;
        /** @var UploadedFile|null $keyFile */
        $keyFile = $request->files->get('private_key_file');
        if ($keyFile && $keyFile->isValid()) {
            if ($keyFile->getSize() > 16384) {
                throw new \InvalidArgumentException('Fichier de clé privée trop volumineux.');
            }
            $secretKey = $keyFile->getContent();
        }
        if ($secretKey === null || $secretKey === '') {
            $secretKey = trim((string) $request->request->get('private_key', ''));
        }
        if ($secretKey === '') {
            throw new \InvalidArgumentException('La clé privée est requise (collée ou fichier).');
        }

        $passphrase = $request->request->get('passphrase');
        $passphrase = $passphrase !== null && $passphrase !== '' ? (string) $passphrase : null;

        $unlimited = $request->request->getBoolean('unlimited');
        $duration  = max(1, (int) $request->request->get('duration', 0));
        $type      = in_array($request->request->get('type'), ['trial', 'pro'], true)
            ? (string) $request->request->get('type')
            : 'pro';

        $document = $this->licenseManager->issueDocument($secretKey, $passphrase, $unlimited ? 0 : $duration, $unlimited, $type);
        $license  = $this->licenseManager->applyDocument($document, $this->em);
        $this->addFlash('success', sprintf('Licence %s émise et appliquée.', $unlimited ? 'illimitée' : sprintf('de %d jour(s)', $duration)));
    }

    private function wipe(Request $request): void
    {
        $password = (string) $request->request->get('password');
        if ($password === '') {
            throw new \InvalidArgumentException('Le mot de passe du superadmin est requis pour réinitialiser.');
        }

        $superadmins = $this->em->getRepository(User::class)->createQueryBuilder('u')
            ->where('u.roles LIKE :role')
            ->setParameter('role', '%"ROLE_SUPER_ADMIN"%')
            ->getQuery()
            ->getResult();

        $authorized = false;
        foreach ($superadmins as $admin) {
            if ($admin->getPassword() !== null && $this->passwordHasher->isPasswordValid($admin, $password)) {
                $authorized = true;
                break;
            }
        }
        if (!$authorized) {
            throw new \InvalidArgumentException('Mot de passe superadmin incorrect.');
        }

        $conn = $this->em->getConnection();
        $tables = $conn->createSchemaManager()->listTableNames();
        $skip = ['user', 'doctrine_migration_versions'];

        $conn->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $conn->beginTransaction();
        try {
            foreach ($tables as $table) {
                if (in_array($table, $skip, true)) {
                    continue;
                }
                $conn->executeStatement(sprintf('DELETE FROM `%s`', $table));
            }
            $conn->executeStatement("DELETE FROM `user` WHERE NOT JSON_CONTAINS(roles, '\"ROLE_SUPER_ADMIN\"')");
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw new \RuntimeException('Réinitialisation impossible : ' . $e->getMessage());
        } finally {
            $conn->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }

        // Après réinitialisation, la machine repart d'un état vierge :
        // le marqueur de finalisation précédente n'a plus de raison d'être.
        @unlink($this->projectDir . '/installed.marker');

        $this->addFlash('success', 'Base de données réinitialisée : toutes les données ont été supprimées, seul(s) le(s) compte(s) superadmin sont conservés.');
    }

    /**
     * Synchronise le schéma de la base avec les entités : crée uniquement les
     * tables et colonnes manquantes (jamais destructif). C'est le complément
     * des migrations pour les machines dont la base a pris du retard.
     */
    private function syncSchema(): void
    {
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();

        try {
            $pending = $tool->getUpdateSchemaSql($metadata);
            if (count($pending) === 0) {
                $this->addFlash('info', 'Le schéma de la base est déjà à jour.');
                return;
            }
            $tool->updateSchema($metadata);
        } catch (\Throwable $e) {
            $this->addFlash('danger', 'Synchronisation du schéma impossible : ' . $e->getMessage());
            return;
        }

        $this->addFlash('success', sprintf(
            'Schéma synchronisé : %d instruction(s) appliquée(s) (tables/colonnes manquantes créées, aucune suppression).',
            count($pending)
        ));
    }

    private function finish(): void
    {
        $data = $this->buildViewData();

        if (!$data['licenseValid']) {
            throw new \InvalidArgumentException('Impossible de terminer : aucune licence valide n\'est activée.');
        }
        if (!$data['dbProtected']) {
            throw new \InvalidArgumentException('Impossible de terminer : changez d\'abord le mot de passe MySQL (toujours à la valeur par défaut).');
        }
        if (!$data['hasSuperadmin']) {
            throw new \InvalidArgumentException('Impossible de terminer : aucun compte superadmin (étape 2). Sans lui, personne ne peut se connecter — ni réinitialiser.');
        }
        if ($data['schoolCount'] < 1) {
            throw new \InvalidArgumentException('Impossible de terminer : aucun établissement (étape 3).');
        }
        if ($data['periodCount'] < 1) {
            throw new \InvalidArgumentException('Impossible de terminer : aucune année scolaire (étape 4).');
        }

        // Schéma de la base : les migrations ne couvrent pas tout — on crée
        // les tables/colonnes manquantes avant de seeder (jamais destructif).
        try {
            $this->syncSchema();
        } catch (\Throwable $e) {
            $this->addFlash('warning', 'Synchronisation du schéma impossible : ' . $e->getMessage());
        }

        // Données de référence et système de droits : intégrés à
        // l'installation (idempotents — rejouables sans risque).
        try {
            $this->permissionSync->sync();
        } catch (\Throwable $e) {
            $this->addFlash('warning', 'Synchronisation des permissions impossible : ' . $e->getMessage());
        }
        try {
            $this->referenceData->seed();
        } catch (\Throwable $e) {
            $this->addFlash('warning', 'Seed des données de référence impossible : ' . $e->getMessage());
        }

        $lock = $this->projectDir . '/installed.lock';
        file_put_contents($lock, json_encode([
            'installed_at' => (new \DateTimeImmutable())->format('c'),
            'install_id'   => $this->licenseManager->getInstallId(),
        ], JSON_PRETTY_PRINT));
        // Marqueur de « finalisation déjà effectuée au moins une fois » :
        // distinct d'installed.lock (supprimé pour réinstaller), il permet au
        // wizard de distinguer une réinstallation d'une première installation.
        file_put_contents($this->projectDir . '/installed.marker', (new \DateTimeImmutable())->format('c'));

        $this->addFlash('success', 'Installation terminée ! L\'application est prête.');
    }

    // ── Données de vue / vérifications ──────────────────────────────────────

    private function buildViewData(): array
    {
        // Vérifications environnement (ne doivent jamais faire échouer la page)
        $checks = [
            'php'         => ['label' => 'PHP', 'ok' => version_compare(PHP_VERSION, '8.1.0', '>='), 'detail' => PHP_VERSION],
            'sodium'      => ['label' => 'Extension sodium (licences)', 'ok' => extension_loaded('sodium')],
            'pdo_mysql'   => ['label' => 'Extension pdo_mysql', 'ok' => extension_loaded('pdo_mysql')],
            'mbstring'    => ['label' => 'Extension mbstring', 'ok' => extension_loaded('mbstring')],
            'gd'          => ['label' => 'Extension gd', 'ok' => extension_loaded('gd')],
            'intl'        => ['label' => 'Extension intl', 'ok' => extension_loaded('intl')],
            'zip'         => ['label' => 'Extension zip', 'ok' => extension_loaded('zip')],
            'bcmath'      => ['label' => 'Extension bcmath', 'ok' => extension_loaded('bcmath')],
            'pcntl'       => ['label' => 'Extension pcntl (rechargement FPM)', 'ok' => extension_loaded('pcntl')],
            'var_writable' => ['label' => 'Dossier var/ accessible en écriture', 'ok' => is_writable($this->projectDir . '/var')],
        ];

        try {
            $this->em->getConnection()->executeQuery('SELECT 1');
            $checks['mysql'] = ['label' => 'Connexion MySQL', 'ok' => true, 'detail' => 'OK'];
        } catch (ConnectionException $e) {
            $checks['mysql'] = ['label' => 'Connexion MySQL', 'ok' => false, 'detail' => $e->getMessage()];
        } catch (\Throwable $e) {
            $checks['mysql'] = ['label' => 'Connexion MySQL', 'ok' => false, 'detail' => $e->getMessage()];
        }

        $redisOk = false;
        $fp = @fsockopen('redis', 6379, $errno, $errstr, 2);
        if ($fp) {
            $redisOk = true;
            fclose($fp);
        }
        $checks['redis'] = ['label' => 'Redis (messagerie asynchrone)', 'ok' => $redisOk, 'detail' => $redisOk ? 'OK' : 'Injoignable (file async désactivée)'];

        $checks['install_id'] = [
            'label'  => 'Identifiant d\'installation (APP_INSTALL_ID)',
            'ok'     => $this->licenseManager->getInstallId() !== '',
            'detail' => $this->licenseManager->getInstallId() !== '' ? $this->licenseManager->getInstallId() : 'Absent — à générer',
        ];
        $checks['public_key'] = [
            'label'  => 'Clé publique de licences (APP_LICENSE_PUBLIC_KEY)',
            'ok'     => $this->licenseManager->isConfigured(),
            'detail' => $this->licenseManager->isConfigured() ? 'Présente' : 'Absente — à fournir par l\'éditeur (license:keygen)',
        ];

        // État des données de base
        $hasSuperadmin = $this->countWhere(User::class, "e.roles LIKE '%\"ROLE_SUPER_ADMIN\"%' AND e.deletedAt IS NULL") > 0;
        $schoolCount   = $this->countWhere(School::class);
        $periodCount   = $this->countWhere(SchoolPeriod::class, 'e.enabled = 1');

        // Licence
        $license = null;
        $licenseInfo = null;
        try {
            $license = $this->licenseRepo->findInstallationLicense();
            $licenseInfo = $license ? $this->licenseManager->getLicenseInfo($license) : null;
        } catch (\Throwable) {
        }

        $dsn = null;
        try {
            $dsn = $this->parseDatabaseUrl();
        } catch (\Throwable) {
        }

        $periodSuggestion = date('Y') . '/' . (date('Y') + 1);
        try {
            $periodSuggestion = $this->periodRepo->suggestNextName();
        } catch (\Throwable) {
        }

        return [
            'checks'        => $checks,
            'hasSuperadmin' => $hasSuperadmin,
            'superadmins'   => $hasSuperadmin ? $this->findSuperadminNames() : [],
            'schoolCount'   => $schoolCount,
            'periodCount'   => $periodCount,
            'periodSuggestion' => $periodSuggestion,
            'license'       => $license,
            'licenseInfo'   => $licenseInfo,
            'licenseValid'  => $licenseInfo !== null && $licenseInfo['valid'],
            'installId'     => $this->licenseManager->getInstallId(),
            'dbDsn'         => $dsn,
            'dbProtected'   => $dsn !== null && $dsn['password'] !== 'root',
            'hasData'       => $this->hasPreviousInstallation(),
        ];
    }

    /**
     * ⚠️ Le $where DOIT être préfixé par l'alias « e. » (ex. « e.enabled = 1 ») :
     * un champ nu lève une erreur DQL, silencieusement avalée ici → compteur à 0.
     */
    private function countWhere(string $entityClass, ?string $where = null): int
    {
        try {
            $qb = $this->em->getRepository($entityClass)->createQueryBuilder('e')->select('COUNT(e.id)');
            if ($where) {
                $qb->where($where);
            }
            return (int) $qb->getQuery()->getSingleScalarResult();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Une installation existante est détectée uniquement si :
     * - la machine a déjà été finalisée au moins une fois (marqueur posé par
     *   finish(), conservé quand installed.lock est supprimé pour réinstaller), ou
     * - la base contient des données que le wizard ne crée jamais (des classes).
     * Les créations du wizard lui-même (superadmin, établissement, année,
     * licence) ne déclenchent donc PAS la carte « installation existante »
     * pendant une première installation.
     */
    private function hasPreviousInstallation(): bool
    {
        if (is_file($this->projectDir . '/installed.marker')) {
            return true;
        }

        return $this->countWhere(SchoolClassPeriod::class) > 0;
    }

    private function findSuperadminNames(): array
    {
        try {
            return $this->em->getRepository(User::class)->createQueryBuilder('u')
                ->select('u.username')
                ->where('u.roles LIKE :role')
                ->andWhere('u.deletedAt IS NULL')
                ->setParameter('role', '%"ROLE_SUPER_ADMIN"%')
                ->getQuery()
                ->getSingleColumnResult();
        } catch (\Throwable) {
            return [];
        }
    }

    // ── Helpers fichiers/env ────────────────────────────────────────────────

    /** Écrit ou remplace une ligne VAR=valeur dans le .env du projet. */
    private function writeEnvLine(string $key, string $value): void
    {
        $path = $this->projectDir . '/.env';
        if (!is_writable($path)) {
            throw new \RuntimeException(sprintf('Le fichier %s n\'est pas accessible en écriture pour le conteneur.', $path));
        }
        $content = is_file($path) ? (string) file_get_contents($path) : '';
        $pattern = '/^' . preg_quote($key, '/') . '=.*$/m';
        if (preg_match($pattern, $content)) {
            $content = preg_replace($pattern, $key . '=' . $value, $content);
        } else {
            $content = rtrim($content) . "\n" . $key . '=' . $value . "\n";
        }
        file_put_contents($path, $content);
    }

    /** Réécrit la ligne DATABASE_URL d'un fichier env avec un nouveau mot de passe. */
    private function writeDatabaseUrlIn(string $path, array $dsn, string $newPassword): void
    {
        if (!is_file($path)) {
            return;
        }
        if (!is_writable($path)) {
            throw new \RuntimeException(sprintf('%s non accessible en écriture.', $path));
        }
        $newDsn = $this->buildDatabaseUrl($dsn, $newPassword);
        $content = (string) file_get_contents($path);
        $content = preg_replace('/^DATABASE_URL=.*$/m', 'DATABASE_URL=' . $newDsn, $content, 1, $count);
        if ($count === 0) {
            $content = rtrim($content) . "\nDATABASE_URL=" . $newDsn . "\n";
        }
        file_put_contents($path, $content);
    }

    /** @return array{user: string, password: string, host: string, port: int, dbname: string} */
    private function parseDatabaseUrl(): array
    {
        $url = (string) ($_ENV['DATABASE_URL'] ?? $_SERVER['DATABASE_URL'] ?? getenv('DATABASE_URL'));
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            throw new \RuntimeException('DATABASE_URL illisible ou absente.');
        }
        return [
            'user'     => (string) ($parts['user'] ?? 'root'),
            'password' => (string) ($parts['pass'] ?? ''),
            'host'     => (string) $parts['host'],
            'port'     => (int) ($parts['port'] ?? 3306),
            'dbname'   => ltrim((string) ($parts['path'] ?? 'innovsh'), '/'),
        ];
    }

    private function buildDatabaseUrl(array $dsn, string $password): string
    {
        return sprintf(
            'mysql://%s:%s@%s:%d/%s?serverVersion=8.0.42&charset=utf8mb4&ssl-mode=DISABLED',
            $dsn['user'],
            $password,
            $dsn['host'],
            $dsn['port'],
            $dsn['dbname']
        );
    }
}
