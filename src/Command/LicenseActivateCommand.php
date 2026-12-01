<?php

namespace App\Command;

use App\Service\LicenseCrypto;
use App\Service\LicenseManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'license:activate',
    description: 'Active une licence sur CE serveur à partir d\'un fichier .license.',
)]
class LicenseActivateCommand extends Command
{
    public function __construct(
        private LicenseCrypto $crypto,
        private LicenseManager $licenseManager,
        private EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::REQUIRED, 'Fichier de licence (.license)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Activation d\'une licence');

        $file = $input->getArgument('file');
        if (!is_file($file)) {
            $io->error(sprintf('Fichier introuvable : %s', $file));
            return Command::FAILURE;
        }

        try {
            $document = $this->crypto->parseDocument((string) file_get_contents($file));
            $license  = $this->licenseManager->applyDocument($document, $this->em);
        } catch (\Throwable $e) {
            $io->error('Activation refusée : ' . $e->getMessage());
            return Command::FAILURE;
        }

        $info = $this->licenseManager->getLicenseInfo($license);
        $io->success('Licence activée.');
        $io->table(['Champ', 'Valeur'], [
            ['Type', strtoupper($info['type'])],
            ['Début de validité', $info['start'] ? $info['start']->format('d/m/Y') : '—'],
            ['Expiration', $info['unlimited'] ? 'Illimitée' : ($info['end'] ? $info['end']->format('d/m/Y') : '—')],
            ['Jours restants', $info['unlimited'] ? '∞' : ($info['remainingDays'] ?? '—')],
        ]);

        return Command::SUCCESS;
    }
}
