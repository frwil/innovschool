<?php

namespace App\Controller;

use App\Entity\Module;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use App\Entity\School;
use App\Entity\SchoolPeriod;
use App\Controller\Traits\CsrfProtectionTrait;

#[Route('/admin/modules', name: 'app_module_')]
class ModuleController extends AbstractController
{
    use CsrfProtectionTrait;
    private SessionInterface $session;
    private EntityManagerInterface $entityManager;
    private School $currentSchool;
    private SchoolPeriod $currentPeriod;

    public function __construct(EntityManagerInterface $entityManager)
    {
        $this->entityManager = $entityManager;
    }
    #[Route('/', name: 'index')]
    public function index(EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessGranted('perm', 'modules.manage');
        $modules = $em->getRepository(Module::class)->findAll();
        return $this->render('module/index.html.twig', [
            'modules' => $modules,
        ]);
    }

    #[Route('/toggle/{name}', name: 'toggle', methods: ['POST'])]
    public function toggle(Request $request, string $name, EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessGranted('perm', 'modules.manage');

        if (!$this->csrfValid($request)) {
            return $this->csrfFailureRedirect($request);
        }
        $module = $em->getRepository(Module::class)->find($name);
        if (!$module) {
            throw $this->createNotFoundException('Module non trouvé');
        }
        $module->setEnabled(!$module->isEnabled());
        $em->flush();

        return $this->redirectToRoute('app_module_index');
    }
}
