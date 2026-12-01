<?php

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'license:install-id',
    description: 'Affiche ou génère l\'identifiant unique de cette installation.',
)]
class LicenseInstallIdCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('generate', null, InputOption::VALUE_NONE, 'Générer un nouvel identifiant');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Identifiant de l\'installation');

        $current = trim((string) getenv('APP_INSTALL_ID'));

        if ($input->getOption('generate') || $current === '') {
            $id = 'INST-' . strtoupper(bin2hex(random_bytes(6)));
            $io->success(sprintf('Nouvel identifiant généré : %s', $id));
            $io->note([
                'Ajoutez-le dans le fichier .env.local de CETTE installation :',
                sprintf('APP_INSTALL_ID=%s', $id),
                'Chaque installation (machine cliente) doit avoir un identifiant DIFFÉRENT :',
                'c\'est lui qui empêche de copier une clé de licence d\'une machine à l\'autre.',
            ]);
            return Command::SUCCESS;
        }

        $io->writeln(sprintf('Identifiant actuel : <info>%s</info>', $current));
        $io->note('À communiquer à l\'éditeur pour générer une clé à distance (license:issue).');

        return Command::SUCCESS;
    }
}
