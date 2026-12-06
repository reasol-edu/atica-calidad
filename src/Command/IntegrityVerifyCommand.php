<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\EducationalCentre;
use App\Repository\EducationalCentreRepository;
use App\Service\Integrity\IntegrityReport;
use App\Service\Integrity\RevisionIntegrity;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Checks the integrity chain of one centre or of all of them (RevisionIntegrity::verify()): exit code 1 if anything sealed was
 * altered, so it can run from cron and warn. --seal first seals what is in force without a seal; --quick does not read the files.
 */
#[AsCommand(name: 'app:integrity:verify')]
final class IntegrityVerifyCommand extends Command
{
    public function __construct(
        private readonly EducationalCentreRepository $centres,
        private readonly RevisionIntegrity $integrity,
        private readonly TranslatorInterface $translator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $t = fn (string $key): string => $this->translator->trans($key, domain: 'command');
        $this
            ->setDescription($t('integrity_verify.description'))
            ->addOption('centre', null, InputOption::VALUE_REQUIRED, $t('integrity_verify.option.centre'))
            ->addOption('seal', null, InputOption::VALUE_NONE, $t('integrity_verify.option.seal'))
            ->addOption('quick', null, InputOption::VALUE_NONE, $t('integrity_verify.option.quick'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io   = new SymfonyStyle($input, $output);
        $t    = fn (string $key, array $params = []): string => $this->translator->trans($key, $params, 'command');
        $code = $input->getOption('centre');
        $list = is_string($code) ? array_filter([$this->centres->findByCode($code)]) : $this->centres->findAll();
        if ($list === []) {
            $io->error($t('integrity_verify.no_centre'));

            return Command::FAILURE;
        }

        $intact = true;
        foreach ($list as $centre) {
            if (!$this->integrity->isEnabled($centre)) {
                $io->text($t('integrity_verify.disabled', ['%centre%' => $centre->getName()]));

                continue;
            }
            if ($input->getOption('seal') === true) {
                $io->text($t('integrity_verify.sealed', ['%centre%' => $centre->getName(), '%count%' => $this->integrity->sealMissing($centre)]));
            }
            $report = $this->integrity->verify($centre, $input->getOption('quick') !== true);
            $intact = $this->show($io, $t, $centre, $report) && $intact;
        }

        return $intact ? Command::SUCCESS : Command::FAILURE;
    }

    /** @param \Closure(string, array<string, mixed>=): string $t */
    private function show(SymfonyStyle $io, \Closure $t, EducationalCentre $centre, IntegrityReport $report): bool
    {
        $io->section($centre->getName());
        $io->text($t('integrity_verify.summary', ['%links%' => $report->links, '%files%' => $report->filesChecked, '%number%' => $report->headedAt, '%head%' => $report->head ?? '—']));
        foreach (['missing', 'broken', 'edited', 'changed', 'files', 'deleted'] as $property) {
            if ($report->{$property} !== []) {
                $io->text($t('integrity_verify.problem', ['%label%' => $t('integrity_verify.problem.' . $property), '%items%' => implode(', ', $report->{$property})]));
            }
        }
        if ($report->isIntact()) {
            $io->success($t('integrity_verify.intact'));

            return true;
        }
        $io->error($t('integrity_verify.not_intact'));

        return false;
    }
}
