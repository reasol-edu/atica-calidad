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

/**
 * Checks the integrity chain of one centre or of all of them (RevisionIntegrity::verify()): exit code 1 if anything sealed was
 * altered, so it can run from cron and warn. --seal first seals what is in force without a seal; --quick does not read the files.
 */
#[AsCommand(name: 'app:integrity:verify', description: 'Comprueba la cadena de integridad de los documentos de un centro (o de todos)')]
final class IntegrityVerifyCommand extends Command
{
    public function __construct(
        private readonly EducationalCentreRepository $centres,
        private readonly RevisionIntegrity $integrity,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('centre', null, InputOption::VALUE_REQUIRED, 'Código del centro (todos si se omite)')
            ->addOption('seal', null, InputOption::VALUE_NONE, 'Sella antes lo que está en vigor y aún no tiene sello')
            ->addOption('quick', null, InputOption::VALUE_NONE, 'No vuelve a calcular el resumen de cada fichero');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io   = new SymfonyStyle($input, $output);
        $code = $input->getOption('centre');
        $list = is_string($code) ? array_filter([$this->centres->findByCode($code)]) : $this->centres->findAll();
        if ($list === []) {
            $io->error('No hay ningún centro con ese código.');

            return Command::FAILURE;
        }

        $intact = true;
        foreach ($list as $centre) {
            if (!$this->integrity->isEnabled($centre)) {
                $io->text(\sprintf('%s: cadena desactivada.', $centre->getName()));

                continue;
            }
            if ($input->getOption('seal') === true) {
                $io->text(\sprintf('%s: %d revisiones selladas ahora.', $centre->getName(), $this->integrity->sealMissing($centre)));
            }
            $report = $this->integrity->verify($centre, $input->getOption('quick') !== true);
            $intact = $this->show($io, $centre, $report) && $intact;
        }

        return $intact ? Command::SUCCESS : Command::FAILURE;
    }

    private function show(SymfonyStyle $io, EducationalCentre $centre, IntegrityReport $report): bool
    {
        $io->section($centre->getName());
        $io->text(\sprintf('%d eslabones, %d ficheros comprobados. Último: nº %d, %s', $report->links, $report->filesChecked, $report->headedAt, $report->head ?? '—'));
        foreach ([
            'missing' => 'Eslabones que faltan',
            'broken'  => 'Eslabones que no siguen al anterior',
            'edited'  => 'Eslabones modificados',
            'changed' => 'Revisiones cuya versión o fichero ya no es el sellado',
            'files'   => 'Ficheros cuyo contenido ya no es el sellado',
            'deleted' => 'Revisiones eliminadas después de sellarse',
        ] as $property => $label) {
            if ($report->{$property} !== []) {
                $io->text(\sprintf('%s: %s', $label, implode(', ', $report->{$property})));
            }
        }
        if ($report->isIntact()) {
            $io->success('La cadena está íntegra.');

            return true;
        }
        $io->error('La cadena no está íntegra.');

        return false;
    }
}
