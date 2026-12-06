<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\TeacherRepository;
use App\Service\HomeNotes;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Hidden. Writes an entry of APP_HOME_NOTES (see HomeNotes) for a user and a message, asked without echo so neither stays in the
 * shell's history; `--check` says whether one of the current entries is a user's, and what it says. Run it on the server that will
 * show it: the entry depends on its APP_SECRET.
 */
#[AsCommand(name: 'app:home-note', hidden: true)]
final class HomeNoteCommand extends Command
{
    public function __construct(
        private readonly HomeNotes $notes,
        private readonly TeacherRepository $teachers,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('check', null, InputOption::VALUE_NONE, 'Comprueba si alguna entrada es de un usuario');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!HomeNotes::available()) {
            $io->error('Falta la extensión sodium de PHP.');

            return Command::FAILURE;
        }

        $username = trim(self::text($io->askQuestion((new Question('Usuario'))->setHidden(true))));
        if ($username === '') {
            $io->error('Falta el usuario.');

            return Command::INVALID;
        }
        $teacher = $this->teachers->findOneBy(['username' => $username]);

        if ($input->getOption('check')) {
            if ($teacher === null) {
                $io->warning('No hay ningún usuario con ese nombre en la plataforma.');

                return Command::SUCCESS;
            }
            $note = $this->notes->for($teacher);
            $note === null ? $io->note('Ninguna entrada es de ese usuario.') : $io->success('Su mensaje: ' . $note);

            return Command::SUCCESS;
        }

        if ($teacher === null) {
            $io->warning('No hay ningún usuario con ese nombre en la plataforma (la entrada servirá cuando exista).');
        }
        $message = trim(self::text($io->askQuestion((new Question(\sprintf('Mensaje (hasta %d caracteres; %%name%% es su nombre de pila)', HomeNotes::MAX_LENGTH)))->setHidden(true))));
        try {
            $entry = $this->notes->encode($username, $message);
        } catch (\InvalidArgumentException) {
            $io->error(\sprintf('El mensaje debe tener entre 1 y %d caracteres.', HomeNotes::MAX_LENGTH));

            return Command::INVALID;
        }

        $io->writeln('Añade esta entrada a APP_HOME_NOTES (varias, separadas por comas):');
        $io->newLine();
        $output->writeln($entry);
        $io->newLine();

        return Command::SUCCESS;
    }

    private static function text(mixed $answer): string
    {
        return \is_string($answer) ? $answer : '';
    }
}
