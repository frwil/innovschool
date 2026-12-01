<?php

namespace App\Command;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Chargement d'une clé privée de licence depuis une option --private-key,
 * --private-key-env ou une saisie masquée interactive.
 */
trait LicenseKeyInputTrait
{
    private function loadSecretKey(InputInterface $input, SymfonyStyle $io): string
    {
        $file = $input->getOption('private-key');
        if ($file) {
            if (!is_file($file)) {
                throw new \RuntimeException(sprintf('Fichier de clé privée introuvable : %s', $file));
            }
            return (string) file_get_contents($file);
        }

        $env = $input->getOption('private-key-env');
        if ($env) {
            $value = getenv($env);
            if ($value === false || trim((string) $value) === '') {
                throw new \RuntimeException(sprintf('Variable d\'environnement vide : %s', $env));
            }
            return (string) $value;
        }

        $secret = $io->askHidden('Clé privée (seed base64 ou contenu du fichier .key) : ');
        if ($secret === null || trim($secret) === '') {
            throw new \RuntimeException('Clé privée requise.');
        }
        return $secret;
    }

    private function loadPassphrase(InputInterface $input, SymfonyStyle $io): ?string
    {
        if (!$input->getOption('passphrase')) {
            return null;
        }
        $pass = $io->askHidden('Passphrase de la clé privée (vide si non chiffrée) : ');
        return $pass === null || $pass === '' ? null : $pass;
    }
}
