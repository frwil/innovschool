<?php

namespace App\Command;

use App\Repository\AppLicenseRepository;
use App\Service\LicenseManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'license:status',
    description: 'Affiche l\'état de la licence de cette installation.',
)]
class LicenseStatusCommand extends Command
{
    public function __construct(
        private LicenseManager $licenseManager,
        private AppLicenseRepository $licenseRepo,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Licence de l\'installation');

        $installId = $this->licenseManager->getInstallId();
        $io->writeln(sprintf('Identifiant d\'installation : <info>%s</info>', $installId !== '' ? $installId : 'NON CONFIGURÉ'));
        $io->writeln(sprintf('Clé publique du serveur    : <info>%s</info>', $this->licenseManager->isConfigured() ? 'présente' : 'ABSENTE'));

        if (!$this->licenseManager->isConfigured()) {
            $io->warning('Configurer APP_LICENSE_PUBLIC_KEY et APP_INSTALL_ID (license:keygen / license:install-id).');
            return Command::FAILURE;
        }

        $license = $this->licenseRepo->findInstallationLicense();
        if (!$license) {
            $io->error('Aucune licence active : l\'application est bloquée jusqu\'à l\'activation d\'une clé.');
            return Command::FAILURE;
        }

        $info = $this->licenseManager->getLicenseInfo($license);

        $table = new Table($output);
        $table->setHeaders(['Champ', 'Valeur']);
        $table->addRows([
            ['Type', strtoupper($info['type'])],
            ['Début de validité', $info['start'] ? $info['start']->format('d/m/Y H:i') : '—'],
            ['Expiration', $info['unlimited'] ? 'Illimitée' : ($info['end'] ? $info['end']->format('d/m/Y H:i') : '—')],
            ['Jours restants', $info['unlimited'] ? '∞' : (string) ($info['remainingDays'] ?? '—')],
            ['Dernier contrôle', $license->getLastCheckedAt() ? $license->getLastCheckedAt()->format('d/m/Y H:i') : '—'],
        ]);
        $table->render();

        if ($info['unsigned']) {
            $io->warning('Licence NON SIGNÉE (ancien format) : ré-émettez avec license:reissue.');
        } elseif ($info['compromised']) {
            $io->error('Licence INCOHÉRENTE : signature invalide — ré-émettez une clé.');
        } elseif ($info['valid']) {
            $io->success('Licence valide.');
        } else {
            $io->error('Licence expirée : émettez une nouvelle clé (license:issue).');
        }

        return $info['valid'] ? Command::SUCCESS : Command::FAILURE;
    }
}
