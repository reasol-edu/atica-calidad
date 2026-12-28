<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\CentreSettingValue;
use App\Entity\DocumentOutline;
use App\Entity\DocumentRevision;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\SettingDefinition;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use App\Model\ProfileAssignmentRow;
use App\Repository\DocumentOutlineRepository;
use App\Repository\DocumentRevisionCheckRepository;
use App\Repository\DocumentSectionRepository;
use App\Repository\EducationalCentreRepository;
use App\Repository\SettingDefinitionRepository;
use App\Repository\SpecificProfileRepository;
use App\Repository\TeacherRepository;
use App\Service\DocumentRevisionReviewer;
use App\Service\Form\FormLayoutResolver;
use App\Service\Writing\OutlineLibrary;
use App\Service\Writing\RevisionCheckers;
use App\Service\Writing\RevisionCheckService;
use App\Service\Writing\WrittenDocumentService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Optional addition to `app:load-demo-data`, used only to take the manual's screenshots of the documents written in the application: the
 * folder «Definiciones de proceso» with one document in each situation the chapter explains — in force with a later version sent back,
 * waiting for somebody to check it, and a draft —, two guiones and a footer that says who prepared, checked and approved. Kept apart from
 * the main demo data on purpose, like the other optional commands: the other chapters' images show the folders there are.
 */
#[AsCommand(name: 'app:load-demo-writing', description: 'Crea documentos redactados en la aplicación y guiones en el centro de demostración (para las capturas del manual)')]
final class LoadDemoWritingCommand extends Command
{
    private const string CENTRE_CODE = '29700456';
    private const string SECTION     = '4.4 Sistema de gestión de la calidad y sus procesos';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EducationalCentreRepository $centres,
        private readonly TeacherRepository $teachers,
        private readonly SettingDefinitionRepository $settings,
        private readonly DocumentSectionRepository $sections,
        private readonly SpecificProfileRepository $profiles,
        private readonly DocumentOutlineRepository $outlines,
        private readonly DocumentRevisionCheckRepository $checks,
        private readonly OutlineLibrary $library,
        private readonly WrittenDocumentService $writing,
        private readonly RevisionCheckService $checking,
        private readonly RevisionCheckers $checkers,
        private readonly DocumentRevisionReviewer $reviewer,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io       = new SymfonyStyle($input, $output);
        $centre   = $this->centres->findByCode(self::CENTRE_CODE);
        $author   = $this->teachers->findByUsername('e.torres');
        $checker  = $this->teachers->findByUsername('a.ruiz');
        $approver = $this->teachers->findByUsername('g.ortiz');
        $footer   = $this->settings->findOneBy(['key' => FormLayoutResolver::FOOTER_SETTING]);
        if ($centre === null || $author === null || $checker === null || $approver === null || !$footer instanceof SettingDefinition) {
            $io->error('Primero hay que cargar los datos de demostración (app:load-demo-data).');

            return Command::FAILURE;
        }

        $this->em->persist((new CentreSettingValue())->setDefinition($footer)->setCentre($centre)->setValue(
            '<table><tbody><tr><td>Preparado por: {preparado_por}</td><td>Revisado por: {revisado_por}<br>{fecha_revisado}</td><td>Aprobado por: {aprobado_por}<br>{fecha_aprobacion}</td></tr></tbody></table>',
        ));
        $folder  = $this->folder($centre);
        $this->library->loadExamples($centre);
        $this->library->save(new DocumentOutline($centre, 'Instrucción de trabajo'), 'Instrucción de trabajo', 'Para explicar paso a paso una tarea concreta.', '<h2>Finalidad</h2><p><em>Qué se consigue con esta tarea.</em></p><h2>Antes de empezar</h2><p><em>Lo que hace falta tener a mano.</em></p><h2>Pasos</h2><ol><li><p></p></li></ol>');
        $process = $this->outlines->findByCentre($centre)[0];

        // The tutors, any of them: a.ruiz answers.
        $tutors = array_find($this->checkers->offered($folder, $author), static fn (ProfileAssignmentRow $r): bool => $r->profile->getName() === 'Tutor/a' && $r->listItem === null);

        // In force, checked by somebody and approved; and its second version, sent back.
        $draft    = $this->writing->create($folder, 'Acogida del alumnado de nuevo ingreso', 'PR0101', $process, null, null, $author);
        $this->writing->save($draft, self::welcome('Tutoría'), 'PR0101', null, 1, $author);
        $revision = $this->writing->publish($draft, 2, 'Edición inicial', $author, checker: $tutors);
        $this->checking->confirm($this->checks->findByRevision($revision) ?? throw new \LogicException('No check.'), $checker);
        $this->reviewer->approve($revision, $approver, null, $centre);
        $this->sendAgain($revision, $author, $checker, $tutors);

        // Waiting for whoever has to check it.
        $rules = $this->writing->create($folder, 'Normas de codificación de documentos', 'PR0001', null, null, null, $author);
        $this->writing->save($rules, '<h2>Objeto</h2><p>Dar a cada documento del centro un código único y fácil de reconocer.</p><h2>Composición del código</h2><table><tbody><tr><th><p>Parte</p></th><th><p>Significado</p></th><th><p>Ejemplo</p></th></tr><tr><td><p>Dos letras</p></td><td><p>Tipo de documento</p></td><td><p>PR, procedimiento</p></td></tr><tr><td><p>Cuatro cifras</p></td><td><p>Apartado y número de orden</p></td><td><p>0101</p></td></tr></tbody></table>', 'PR0001', null, 1, $author);
        $this->writing->publish($rules, 2, 'Edición inicial', $author, checker: $tutors);

        // Only a draft.
        $this->writing->create($folder, 'Evaluación del alumnado', 'PR0102', $process, null, null, $author);

        $io->success('Carpeta «Definiciones de proceso» con tres documentos redactados, dos guiones y un pie con quien prepara, revisa y aprueba.');

        return Command::SUCCESS;
    }

    private function folder(EducationalCentre $centre): Folder
    {
        $section = array_find($this->sections->findAllByCentre($centre), static fn (DocumentSection $s): bool => $s->getName() === self::SECTION);
        $all     = $this->profiles->findByCentre($centre);
        $profile = static fn (string $name): SpecificProfile => array_find($all, static fn (SpecificProfile $p): bool => $p->getName() === $name) ?? throw new \LogicException($name);
        $folder  = (new Folder())->setDocumentSection($section ?? throw new \LogicException(self::SECTION))->setName('Definiciones de proceso');
        $folder->addResponsibleProfile($profile('Responsable de calidad'));
        $folder->addUploadProfile($profile('Jefe/a de Departamento'));
        $folder->addReviewProfile($profile('Jefe/a de Estudios'));
        $this->em->persist($folder);
        $this->em->flush();

        return $folder;
    }

    private function sendAgain(DocumentRevision $revision, Teacher $author, Teacher $checker, ?ProfileAssignmentRow $tutors): void
    {
        $draft = $this->writing->startEdit($revision->getDocument(), $author);
        $this->writing->save($draft, self::welcome('Equipo docente'), 'PR0101', null, $draft->getVersion(), $author);
        $second = $this->writing->publish($draft, $draft->getVersion(), 'La acogida pasa a ser de todo el equipo docente', $author, checker: $tutors);
        $this->checking->sendBack($this->checks->findByRevision($second) ?? throw new \LogicException('No check.'), $checker, 'Falta decir en el apartado 4 en qué fecha se avisa a las familias.');
    }

    private static function welcome(string $who): string
    {
        $steps = [['Reunir los datos del alumnado que llega', 'Secretaría', 'Listado de matrícula', 'Julio'], ['Preparar la visita al centro', $who, 'Plan de acogida', 'Septiembre'], ['Reunión con las familias', $who, 'Acta de la reunión', 'Septiembre']];
        $rows  = '';
        foreach ($steps as $i => $step) {
            $rows .= '<tr>' . implode('', array_map(static fn (string $cell): string => '<td><p>' . $cell . '</p></td>', [(string) ($i + 1), ...$step])) . '</tr>';
        }

        return '<h2>Objeto</h2><p>Que el alumnado que llega por primera vez conozca el centro, sus normas y a las personas que le van a acompañar.</p>'
            . '<h2>Ámbito de aplicación</h2><p>Alumnado de nuevo ingreso de todas las enseñanzas y sus familias.</p>'
            . '<h2>Autoridad en el proceso</h2><p>Jefatura de Estudios.</p>'
            . '<h2>Desarrollo</h2><table><tbody><tr><th colwidth="45"><p>N.</p></th><th colwidth="235"><p>Actividad</p></th><th colwidth="130"><p>Responsable</p></th><th colwidth="150"><p>Documento</p></th><th colwidth="120"><p>Calendario</p></th></tr>' . $rows . '</tbody></table>'
            . '<h2>Información documentada</h2><ul><li><p>Plan de acogida</p></li><li><p>Acta de la reunión con las familias</p></li></ul>';
    }
}
