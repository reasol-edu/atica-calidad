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
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The way back in when the one who lost the phone and the recovery codes is the platform's only administrator (no one can reset
 * it from the screen): turns their two-step verification off, recorded in the activity log.
 */
#[AsCommand(name: 'app:two-factor:reset')]
final class TwoFactorResetCommand extends Command
{
    public function __construct(
        private readonly TeacherRepository $teachers,
        private readonly EntityManagerInterface $em,
        private readonly ActivityLogger $activityLogger,
        private readonly TranslatorInterface $translator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription($this->translator->trans('two_factor_reset.description', domain: 'command'))
            ->addArgument('username', InputArgument::REQUIRED, $this->translator->trans('two_factor_reset.argument.username', domain: 'command'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io       = new SymfonyStyle($input, $output);
        $t        = fn (string $key, array $params = []): string => $this->translator->trans($key, $params, 'command');
        $username = $input->getArgument('username');
        $teacher  = is_string($username) ? $this->teachers->findOneBy(['username' => $username]) : null;
        if ($teacher === null) {
            $io->error($t('two_factor_reset.no_user'));

            return Command::FAILURE;
        }
        if (!$teacher->isTotpAuthenticationEnabled()) {
            $io->note($t('two_factor_reset.not_enabled'));

            return Command::SUCCESS;
        }

        $teacher->disableTotp();
        $this->em->flush();
        $this->activityLogger->record('two_factor.reset', ['teacher' => $teacher->getUsername(), 'from' => 'console']);
        $io->success($t('two_factor_reset.done', ['%username%' => $teacher->getUsername()]));

        return Command::SUCCESS;
    }
}
