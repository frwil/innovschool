<?php
// src/Twig/AppExtension.php
namespace App\Twig;

use Twig\TwigFunction;
use App\Service\LicenseManager;
use App\Repository\SchoolRepository;
use Twig\Extension\GlobalsInterface;
use Twig\Extension\AbstractExtension;
use App\Repository\AppLicenseRepository;
use App\Repository\SchoolPeriodRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

class AppExtension extends AbstractExtension implements GlobalsInterface
{
    private $schoolRepo;
    private $periodRepo;
    private $security;
    private $requestStack;
    private $appLicenseRepo;
    private $licenseManager;
    private $currentPeriod;
    private $currentSchool;

    public function __construct(SchoolRepository $schoolRepo, SchoolPeriodRepository $periodRepo, Security $security, RequestStack $requestStack, AppLicenseRepository $appLicenseRepo, LicenseManager $licenseManager)
    {
        $this->schoolRepo = $schoolRepo;
        $this->periodRepo = $periodRepo;
        $this->security = $security;
        $this->requestStack = $requestStack;
        $this->appLicenseRepo = $appLicenseRepo;
        $this->licenseManager = $licenseManager;
    }

    public function getGlobals(): array
    {
        // Une page d'erreur peut être rendue sans session (ex. 404 avant
        // connexion) : le rendu ne doit jamais échouer pour cette raison.
        try {
            $session = $this->requestStack->getSession();
        } catch (\Throwable) {
            $session = null;
        }

        // Toutes les lectures en base sont protégées : la page /install doit
        // rester affichable même si MySQL est injoignable (premier démarrage).
        $this->currentSchool = null;
        $currentPeriod = null;
        try {
            $this->currentSchool = $session && $session->has('school_id') ? $this->schoolRepo->find($session->get('school_id')) : null;
            $currentPeriod = $session && $session->has('period_id') ? $this->periodRepo->find($session->get('period_id')) : null;
        } catch (\Throwable $e) {
        }

        $isLicenseExpired = false;
        $license = null;
        try {
            $license = $this->appLicenseRepo->findInstallationLicense();
        } catch (\Throwable $e) {
            // Base indisponible (ex. wizard d'installation avant la mise en route
            // de MySQL) : ne pas faire échouer le rendu.
        }
        $licenseSummary = [
            'hasLicense'    => $license !== null,
            'configured'    => $this->licenseManager->isConfigured(),
            'valid'         => false,
            'unlimited'     => false,
            'expired'       => false,
            'unsigned'      => false,
            'compromised'   => false,
            'remainingDays' => null,
            'end'           => null,
        ];
        if ($license) {
            try {
                $licenseSummary = array_merge($licenseSummary, $this->licenseManager->getLicenseInfo($license));
                $this->licenseManager->checkLicense($license);
            } catch (\Exception $e) {
                $isLicenseExpired = true;
            }
        } else {
            $isLicenseExpired = true;
        }

        try {
            $schools = $this->schoolRepo->findAll();
            $periods = $this->periodRepo->findAll();
        } catch (\Throwable $e) {
            $schools = [];
            $periods = [];
        }

        return [
            'schools' => $schools,
            'periods' => $periods,
            'currentSchool' => $this->currentSchool,
            'currentPeriod' => $currentPeriod,
            'isLicenseExpired' => $isLicenseExpired,
            'licenseSummary' => $licenseSummary,
            'isGranted' => function ($role) {
                return $this->security->isGranted($role);
            },
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('get_bareme', [$this, 'getBareme']),
        ];
    }

    public function getBareme(float $note, ?array $baremes): ?object
    {
        if ($baremes === null || empty($baremes)) {
            return null;
        }

        // Trier par note maximale croissante
        usort(
            $baremes,
            fn($a, $b) =>
            $a->getEvaluationAppreciationMaxNote() <=> $b->getEvaluationAppreciationMaxNote()
        );

        foreach ($baremes as $bareme) {
            if ($note <= $bareme->getEvaluationAppreciationMaxNote()) {
                return $bareme;
            }
        }

        return null;
    }
}
