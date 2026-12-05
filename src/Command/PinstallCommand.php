<?php

namespace App\Command;

use App\Contract\GenderEnum;
use App\Entity\User;
use App\Service\ReferenceDataSeeder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(
    name: 'app:pinstall',
    description: 'Install default data structure and data for the application',
)]
class PinstallCommand extends Command
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $passwordHasher,
        private ReferenceDataSeeder $referenceData,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('arg1', InputArgument::OPTIONAL, 'Argument description')
            ->addOption('option1', null, InputOption::VALUE_NONE, 'Option description')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $message = '';
        $admin = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'admin@admin.com']);

        if (null === $admin) {
            $admin = (new User())
                ->setEmail('admin@admin.com')
                ->setUsername('admin@admin.com')
                ->setRoles(['ROLE_SUPER_ADMIN', 'ROLE_BASE', 'ROLE_ADMIN'])
                ->setAddress('Admin address')
                ->setFullName('Admin Admin')
                ->setPhone('694199566')
                ->setGender(GenderEnum::MALE);

            $admin->setPassword(
                $this->passwordHasher->hashPassword(
                    $admin,
                    'password'
                )
            );
            $this->entityManager->persist($admin);
            $this->entityManager->flush();
            $message .= 'Admin user ';
        }

        $added = $this->referenceData->seed();
        if ($added !== []) {
            $message .= implode(' ', $added) . ' ';
        }

        $io->success($message . 'Added');

        return Command::SUCCESS;
    }
}
