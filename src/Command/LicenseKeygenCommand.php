<?php

namespace App\Command;

use App\Service\LicenseCrypto;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'license:keygen',
    description: 'Génère la paire de clés Ed25519 du système de licences.',
)]
class LicenseKeygenCommand extends Command
{
    public function __construct(private LicenseCrypto $crypto)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'Fichier où écrire la clé privée (.key)')
            ->addOption('passphrase', null, InputOption::VALUE_NONE, 'Chiffrer la clé privée avec une passphrase (saisie masquée)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Génération de la paire de clés de licence');

        $keypair    = $this->crypto->generateKeypair();
        $passphrase = $input->getOption('passphrase')
            ? ($io->askHidden('Passphrase de chiffrement (vide = non chiffrée) : ') ?: null)
            : null;

        $out = $input->getOption('out');
        if ($out) {
            file_put_contents($out, $this->crypto->encodeSecretKeyFile($keypair['seed'], $passphrase));
            $io->success(sprintf('Clé privée écrite dans %s', $out));
        }

        $io->section('Clé publique (à mettre dans APP_LICENSE_PUBLIC_KEY sur CHAQUE serveur)');
        $io->writeln(sprintf('<info>%s</info>', $keypair['public']));

        if ($out) {
            $io->note([
                'Conservez la clé privée hors des serveurs : elle est la seule capable de signer des licences.',
                'Quiconque la détient peut générer des licences valides (y compris illimitées).',
            ]);
        } else {
            $io->section('Clé privée (seed) — conservez-la précieusement');
            $io->writeln($keypair['seed']);
            $io->warning('Relancez avec --out pour l\'écrire dans un fichier (option --passphrase pour la chiffrer).');
        }

        return Command::SUCCESS;
    }
}
