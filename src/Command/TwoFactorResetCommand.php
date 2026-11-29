<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\TeacherRepository;
use App\Service\ActivityLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The way back in when the one who lost the phone and the recovery codes is the platform's only administrator (no one can reset
 * it from the screen): turns their two-step verification off, recorded in the activity log.
 */
#[AsCommand(name: 'app:two-factor:reset', description: 'Desactiva la verificación en dos pasos de un usuario (móvil y códigos de recuperación perdidos)')]
final class TwoFactorResetCommand extends Command
{
    public function __construct(
        private readonly TeacherRepository $teachers,
        private readonly EntityManagerInterface $em,
        private readonly ActivityLogger $activityLogger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('username', InputArgument::REQUIRED, 'Nombre de usuario');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io       = new SymfonyStyle($input, $output);
        $username = $input->getArgument('username');
        $teacher  = is_string($username) ? $this->teachers->findOneBy(['username' => $username]) : null;
        if ($teacher === null) {
            $io->error('No hay ningún usuario con ese nombre.');

            return Command::FAILURE;
        }
        if (!$teacher->isTotpAuthenticationEnabled()) {
            $io->note('Ese usuario no tiene activada la verificación en dos pasos.');

            return Command::SUCCESS;
        }

        $teacher->disableTotp();
        $this->em->flush();
        $this->activityLogger->record('two_factor.reset', ['teacher' => $teacher->getUsername(), 'from' => 'console']);
        $io->success(\sprintf('Verificación en dos pasos de «%s» desactivada: entrará solo con su contraseña.', $teacher->getUsername()));

        return Command::SUCCESS;
    }
}
