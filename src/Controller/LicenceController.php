<?php

namespace App\Controller;

use App\Repository\AppLicenseRepository;
use App\Service\LicenseCrypto;
use App\Service\LicenseManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

#[Route('/licence')]
class LicenceController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $em,
        private LicenseManager $licenseManager,
        private LicenseCrypto $licenseCrypto,
        private AppLicenseRepository $licenseRepo,
    ) {}

    /** Tableau de bord : état de la licence d'installation + activation + paiements */
    #[Route('', name: 'app_licence_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted('perm', 'licence.view');

        $license = $this->licenseRepo->findInstallationLicense();
        $info    = $license ? $this->licenseManager->getLicenseInfo($license) : null;

        return $this->render('license/index.html.twig', [
            'license'       => $license,
            'info'          => $info,
            'installId'     => $this->licenseManager->getInstallId(),
            'configured'    => $this->licenseManager->isConfigured(),
            'canActivate'   => $this->isGranted('perm', 'licence.renew'),
            'payments'      => $license ? $license->getPayments()->toArray() : [],
        ]);
    }

    /**
     * Activation par fichier de licence (.license généré sur une machine
     * tierce via license:issue, ou en local). Vérifié contre la clé publique.
     */
    #[Route('/activate', name: 'app_licence_activate', methods: ['POST'])]
    public function activate(Request $request): Response
    {
        $this->denyAccessUnlessGranted('perm', 'licence.renew');

        if (!$this->isCsrfTokenValid('licence_activate', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Token CSRF invalide.');
            return $this->redirectToRoute('app_licence_index');
        }

        /** @var UploadedFile|null $file */
        $file = $request->files->get('license_file');
        if (!$file || !$file->isValid()) {
            $this->addFlash('danger', 'Veuillez sélectionner un fichier de licence valide.');
            return $this->redirectToRoute('app_licence_index');
        }
        if ($file->getSize() > 65536) {
            $this->addFlash('danger', 'Fichier de licence trop volumineux.');
            return $this->redirectToRoute('app_licence_index');
        }

        try {
            $document = $this->licenseCrypto->parseDocument($file->getContent());
            $license  = $this->licenseManager->applyDocument($document, $this->em);
        } catch (\Throwable $e) {
            $this->addFlash('danger', 'Activation refusée : ' . $e->getMessage());
            return $this->redirectToRoute('app_licence_index');
        }

        $this->addFlash('success', sprintf(
            'Licence activée avec succès (type %s, valide à partir du %s).',
            strtoupper($license->getLicenseType()),
            $license->getLicenceStartAt()->format('d/m/Y')
        ));
        return $this->redirectToRoute('app_licence_index');
    }

    /**
     * Génération sur place : le superadmin fournit la clé privée (jamais
     * stockée) + les paramètres. La signature produite est vérifiée contre
     * la clé publique du serveur avant application.
     */
    #[Route('/issue', name: 'app_licence_issue', methods: ['POST'])]
    public function issue(Request $request): Response
    {
        $this->denyAccessUnlessGranted('perm', 'licence.renew');

        if (!$this->isCsrfTokenValid('licence_issue', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Token CSRF invalide.');
            return $this->redirectToRoute('app_licence_index');
        }

        $secretKey = null;
        /** @var UploadedFile|null $keyFile */
        $keyFile = $request->files->get('private_key_file');
        if ($keyFile && $keyFile->isValid()) {
            if ($keyFile->getSize() > 16384) {
                $this->addFlash('danger', 'Fichier de clé privée trop volumineux.');
                return $this->redirectToRoute('app_licence_index');
            }
            $secretKey = $keyFile->getContent();
        }
        if ($secretKey === null || $secretKey === '') {
            $secretKey = trim((string) $request->request->get('private_key', ''));
        }

        $passphrase = $request->request->get('passphrase');
        $passphrase = $passphrase !== null && $passphrase !== '' ? (string) $passphrase : null;

        $unlimited = $request->request->getBoolean('unlimited');
        $duration  = max(1, (int) $request->request->get('duration', 0));
        $type      = in_array($request->request->get('type'), ['trial', 'pro'], true)
            ? (string) $request->request->get('type')
            : 'pro';

        if ($secretKey === '') {
            $this->addFlash('danger', 'La clé privée est requise (collée ou fichier).');
            return $this->redirectToRoute('app_licence_index');
        }

        try {
            $document = $this->licenseManager->issueDocument(
                $secretKey,
                $passphrase,
                $unlimited ? 0 : $duration,
                $unlimited,
                $type
            );
            $license  = $this->licenseManager->applyDocument($document, $this->em);
        } catch (\Throwable $e) {
            $this->addFlash('danger', 'Émission refusée : ' . $e->getMessage());
            return $this->redirectToRoute('app_licence_index');
        }

        $this->addFlash('success', sprintf(
            'Licence %s émise et appliquée (%s).',
            $unlimited ? 'illimitée' : sprintf('de %d jour(s)', $duration),
            strtoupper($license->getLicenseType())
        ));
        return $this->redirectToRoute('app_licence_index');
    }

    /** Enregistrement d'un paiement */
    #[Route('/payment/add', name: 'app_licence_add_payment', methods: ['POST'])]
    public function addPayment(Request $request): Response
    {
        $this->denyAccessUnlessGranted('perm', 'licence.payments');

        if (!$this->isCsrfTokenValid('add_payment', $request->request->get('_token'))) {
            $this->addFlash('danger', 'Token CSRF invalide.');
            return $this->redirectToRoute('app_licence_index');
        }

        $license = $this->licenseRepo->findInstallationLicense();
        if (!$license) {
            $this->addFlash('danger', 'Aucune licence active trouvée.');
            return $this->redirectToRoute('app_licence_index');
        }

        $amount        = (int) $request->request->get('amount', 0);
        $paymentMethod = $request->request->get('payment_method', 'cash');
        $dateStr       = $request->request->get('payment_date');
        $date          = $dateStr ? new \DateTime($dateStr) : new \DateTime();

        if ($amount <= 0) {
            $this->addFlash('danger', 'Le montant doit être supérieur à zéro.');
            return $this->redirectToRoute('app_licence_index');
        }

        $this->licenseManager->recordPayment($license, $amount, $paymentMethod, $this->em, $date);
        $this->addFlash('success', 'Paiement enregistré avec succès.');

        return $this->redirectToRoute('app_licence_index');
    }
}
