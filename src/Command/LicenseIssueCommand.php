<?php

namespace App\Command;

use App\Service\LicenseCrypto;
use App\Service\LicenseManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'license:issue',
    description: 'Génère une clé de licence signée pour une installation (machine tierce ou serveur local).',
)]
class LicenseIssueCommand extends Command
{
    use LicenseKeyInputTrait;

    public function __construct(
        private LicenseCrypto $crypto,
        private LicenseManager $licenseManager,
        private EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('install-id', InputArgument::OPTIONAL, 'Identifiant de l\'installation cible (requis sauf avec --apply)')
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Durée en jours (défaut : 365)', 365)
            ->addOption('unlimited', null, InputOption::VALUE_NONE, 'Licence illimitée')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Type : pro ou trial (défaut : pro)', 'pro')
            ->addOption('private-key', null, InputOption::VALUE_REQUIRED, 'Fichier de clé privée (.key, éventuellement chiffré)')
            ->addOption('private-key-env', null, InputOption::VALUE_REQUIRED, 'Nom de la variable d\'environnement contenant la clé privée')
            ->addOption('passphrase', null, InputOption::VALUE_NONE, 'Demander la passphrase de la clé privée (saisie masquée)')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'Fichier de sortie de la licence (.license)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Appliquer directement la licence sur CE serveur (au lieu d\'écrire un fichier)')
            ->addOption('valid-from', null, InputOption::VALUE_REQUIRED, 'Début de validité (Y-m-d, défaut : aujourd\'hui)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Générateur de clé de licence');

        $unlimited = (bool) $input->getOption('unlimited');
        $days      = max(1, (int) $input->getOption('days'));
        $type      = in_array($input->getOption('type'), ['trial', 'pro'], true) ? $input->getOption('type') : 'pro';
        $apply     = (bool) $input->getOption('apply');

        $installId = trim((string) $input->getArgument('install-id'));
        if ($apply) {
            $installId = $this->licenseManager->getInstallId();
            if ($installId === '') {
                $io->error('APP_INSTALL_ID n\'est pas défini sur ce serveur (php bin/console license:install-id --generate).');
                return Command::FAILURE;
            }
        }
        if ($installId === '') {
            $io->error('L\'identifiant de l\'installation cible est requis (visible sur la page Licence de l\'installation).');
            return Command::FAILURE;
        }

        $validFrom = new \DateTimeImmutable();
        $fromArg   = $input->getOption('valid-from');
        if ($fromArg) {
            $parsed = \DateTimeImmutable::createFromFormat('Y-m-d', $fromArg);
            if (!$parsed) {
                $io->error('Format de --valid-from invalide (attendu : Y-m-d).');
                return Command::FAILURE;
            }
            $validFrom = $parsed;
        }

        try {
            $secret = $this->loadSecretKey($input, $io);
            $pass   = $this->loadPassphrase($input, $io);
            $seed   = $this->crypto->extractSeed($secret, $pass);

            $payload   = $this->crypto->createPayload($installId, $validFrom, $unlimited ? 0 : $days, $unlimited, $type);
            $signature = $this->crypto->sign($payload, $seed);
        } catch (\Throwable $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        if ($apply) {
            try {
                $license = $this->licenseManager->applyDocument(['payload' => $payload, 'signature' => $signature], $this->em);
            } catch (\Throwable $e) {
                $io->error('Application refusée : ' . $e->getMessage());
                return Command::FAILURE;
            }
            $io->success(sprintf(
                'Licence %s appliquée pour l\'installation « %s » (%s).',
                $unlimited ? 'illimitée' : sprintf('de %d jour(s)', $days),
                $installId,
                strtoupper($license->getLicenseType())
            ));
            return Command::SUCCESS;
        }

        $out = $input->getOption('out')
            ?: sprintf('licence-%s-%s.license', strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '-', $installId)), date('Ymd'));
        file_put_contents($out, $this->crypto->encodeDocument($payload, $signature));

        $io->success(sprintf('Licence écrite dans %s', $out));
        $io->table(['Champ', 'Valeur'], [
            ['Installation', $installId],
            ['Début de validité', $validFrom->format('d/m/Y')],
            ['Durée', $unlimited ? 'Illimitée' : $days . ' jours'],
            ['Type', strtoupper($type)],
        ]);
        $io->note('À transmettre à l\'installation cible : import via la page Licence (ou php bin/console license:activate).');

        return Command::SUCCESS;
    }
}
