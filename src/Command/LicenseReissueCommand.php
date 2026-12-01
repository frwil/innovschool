<?php

namespace App\Command;

use App\Repository\AppLicenseRepository;
use App\Service\LicenseManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'license:reissue',
    description: 'Ré-émet la licence d\'installation (migration depuis l\'ancien modèle par école).',
)]
class LicenseReissueCommand extends Command
{
    use LicenseKeyInputTrait;

    public function __construct(
        private LicenseManager $licenseManager,
        private AppLicenseRepository $licenseRepo,
        private EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Durée en jours (défaut : 365)', 365)
            ->addOption('unlimited', null, InputOption::VALUE_NONE, 'Licence illimitée')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Type : pro ou trial (défaut : pro)', 'pro')
            ->addOption('private-key', null, InputOption::VALUE_REQUIRED, 'Fichier de clé privée (.key, éventuellement chiffré)')
            ->addOption('private-key-env', null, InputOption::VALUE_REQUIRED, 'Nom de la variable d\'environnement contenant la clé privée')
            ->addOption('passphrase', null, InputOption::VALUE_NONE, 'Demander la passphrase de la clé privée (saisie masquée)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Afficher la licence sans l\'appliquer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Ré-émission de la licence d\'installation');

        if (!$this->licenseManager->isConfigured()) {
            $io->error('Configurer APP_LICENSE_PUBLIC_KEY et APP_INSTALL_ID avant toute ré-émission.');
            return Command::FAILURE;
        }

        $unlimited = (bool) $input->getOption('unlimited');
        $days      = max(1, (int) $input->getOption('days'));
        $type      = in_array($input->getOption('type'), ['trial', 'pro'], true) ? $input->getOption('type') : 'pro';

        try {
            $secret = $this->loadSecretKey($input, $io);
            $pass   = $this->loadPassphrase($input, $io);
            $document = $this->licenseManager->issueDocument($secret, $pass, $unlimited ? 0 : $days, $unlimited, $type);
        } catch (\Throwable $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        if ($input->getOption('dry-run')) {
            $io->section('Document de licence (dry-run, rien n\'est appliqué)');
            $io->writeln($document['payload']);
            return Command::SUCCESS;
        }

        try {
            $license = $this->licenseManager->applyDocument($document, $this->em);

            // Désactive les anciennes lignes de licence par école (modèle hérité).
            $legacy = $this->licenseRepo->findBy(['enabled' => true]);
            $disabled = 0;
            foreach ($legacy as $row) {
                if ($row !== $license && $row->getSchool() !== null) {
                    $row->setEnabled(false);
                    $this->em->persist($row);
                    $disabled++;
                }
            }
            $this->em->flush();
        } catch (\Throwable $e) {
            $io->error('Ré-émission refusée : ' . $e->getMessage());
            return Command::FAILURE;
        }

        $io->success(sprintf(
            'Licence %s %s appliquée à l\'installation « %s » (%d ancienne(s) ligne(s) par école désactivée(s)).',
            $unlimited ? 'illimitée' : sprintf('de %d jour(s)', $days),
            strtoupper($license->getLicenseType()),
            $this->licenseManager->getInstallId(),
            $disabled
        ));

        return Command::SUCCESS;
    }
}
