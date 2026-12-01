<?php

namespace App\EventSubscriber;

use App\Entity\AppLicense;
use App\Repository\AppLicenseRepository;
use App\Service\LicenseManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Twig\Environment;

class GlobalTemplateVariablesSubscriber implements EventSubscriberInterface
{
    /**
     * Routes exclues de la vérification de licence : authentification,
     * sélection d'école (accessible au superadmin même à licence expirée,
     * le reste des utilisateurs n'y trouve que la page de blocage) et les
     * pages de gestion de licence elles-mêmes (évite les boucles).
     */
    private const EXCLUDED_ROUTES = [
        // Auth
        'app_login',
        'app_logout',
        'app_register',
        'app_force_password_reset',
        'api_login_check',
        // Gestion de licence (activation, émission, tableau de bord)
        'app_licence_index',
        'app_licence_activate',
        'app_licence_issue',
        'app_licence_add_payment',
        // Wizard d'installation (pas de licence à la première installation)
        'app_install',
        'app_install_action',
    ];

    public function __construct(
        private Environment            $twig,
        private LicenseManager         $licenseManager,
        private Security               $security,
        private AppLicenseRepository   $appLicenseRepo,
        private EntityManagerInterface $entityManager,
    ) {}

    public function onKernelController(ControllerEvent $event): void
    {
        // Ignorer les sous-requêtes et les routes de debug
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $route   = (string) $request->attributes->get('_route', '');

        // Routes internes Symfony (_wdt, _profiler…) et routes exclues
        if (str_starts_with($route, '_') || in_array($route, self::EXCLUDED_ROUTES, true)) {
            return;
        }

        // Pas d'utilisateur authentifié → le firewall s'en charge
        if (!$this->security->getUser()) {
            return;
        }

        // ── Vérification de la licence d'INSTALLATION ───────────────────────
        // Une seule clé active couvre toute l'application, indépendamment de
        // l'école en session : expirée ou incohérente → tout se bloque.
        $license = $this->appLicenseRepo->findInstallationLicense();

        try {
            if (!$license) {
                throw new \RuntimeException(
                    'Aucune licence active pour cette installation. Une clé d\'activation est requise.'
                );
            }

            $this->licenseManager->checkLicense($license);

            // Persiste lastCheckedAt (anti-retour arrière d'horloge)
            $this->entityManager->persist($license);
            $this->entityManager->flush();

        } catch (\RuntimeException $e) {
            $this->renderExpiredPage($event, $e->getMessage(), $license);
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Remplace le contrôleur courant par la page de blocage licence.
     * Le superadmin y trouve le formulaire d'activation ; les autres
     * utilisateurs un message leur demandant de contacter l'administrateur.
     * Ne modifie PAS la licence en base.
     */
    private function renderExpiredPage(
        ControllerEvent $event,
        string          $message,
        ?AppLicense     $license
    ): void {
        $user  = $this->security->getUser();
        $roles = $user && method_exists($user, 'getRoles') ? $user->getRoles() : [];

        $canActivate = in_array('ROLE_SUPER_ADMIN', $roles, true)
            || $this->security->isGranted('perm', 'licence.renew');

        $template = $canActivate
            ? 'license/expired_superadmin.html.twig'
            : 'license/expired.html.twig';

        $response = new Response(
            $this->twig->render($template, [
                'message' => $message,
            ]),
            Response::HTTP_FORBIDDEN
        );

        $event->setController(static fn() => $response);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'kernel.controller' => 'onKernelController',
        ];
    }
}
