<?php

namespace App\Command;

use App\Service\ReferenceDataSeeder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Seed idempotent des données de référence (idem wizard : finish).
 * Utile pour réparer une installation antérieure à l'intégration au wizard.
 */
#[AsCommand(name: 'app:seed-reference-data', description: 'Seed des données de référence (modules, niveaux, cadres/séquences d\'évaluation) — idempotent')]
class SeedReferenceDataCommand extends Command
{
    public function __construct(private ReferenceDataSeeder $seeder)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $added = $this->seeder->seed();
        if ($added === []) {
            $io->success('Données de référence déjà présentes : rien à faire.');
        } else {
            $io->success('Données de référence ajoutées : ' . implode(', ', $added) . '.');
        }

        return Command::SUCCESS;
    }
}
