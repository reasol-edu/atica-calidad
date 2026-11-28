<?php

declare(strict_types=1);

namespace App\Tests\Integration\Component;

use App\Entity\CentreSettingValue;
use App\Entity\EducationalCentre;
use App\Entity\PersonName;
use App\Entity\SettingDefinition;
use App\Entity\SettingType;
use App\Entity\Teacher;
use App\Repository\CentreSettingValueRepository;
use App\Repository\EducationalCentreRepository;
use App\Repository\SettingDefinitionRepository;
use App\Repository\TeacherSettingValueRepository;
use App\Tests\Integration\ControllerTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

final class SettingsComponentTest extends ControllerTestCase
{
    use InteractsWithLiveComponents;

    private function centre(): EducationalCentre
    {
        return (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
    }

    private function teacher(string $username): Teacher
    {
        return (new Teacher(new PersonName('Nombre', $username)))->setUsername($username);
    }

    private function definition(string $key, string $default = 'default'): SettingDefinition
    {
        return (new SettingDefinition())->setKey($key)->setType(SettingType::String)->setDefaultValue($default)->setCentreScope(true)->setTeacherScope(true)->setGlobalScope(true);
    }

    /**
     * The 'centre' scope edits the centre of the page (/centro/{id}/ajustes), not the one selected in the session: with another one
     * selected, the component used to show and save that other centre's settings under this one's name.
     */
    public function testCentreScopeEditsThePagesCentreNotTheSelectedOne(): void
    {
        $centre  = $this->centre();
        $other   = (new EducationalCentre())->setCode('87654321')->setName('Otro')->setCity('Otra ciudad');
        $admin   = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $other->getAdmins()->add($admin);
        $this->persist($centre, $other, $admin, $this->definition('reports.title'));

        $this->loginAs($admin, $other);
        $component = $this->createLiveComponent('SettingsComponent', ['scope' => 'centre', 'centre' => $centre], $this->client);
        $component->call('save', ['key' => 'reports.title', 'value' => 'Del centro de la página']);

        self::assertSame('Del centro de la página', $this->storedCentreValue($centre, 'reports.title'));
        self::assertNull($this->storedCentreValue($other, 'reports.title'), 'the centre selected in the session is left alone');
    }

    /**
     * Who may use each scope is asked on every request, not only when the page is rendered: the signed props of a page can be sent
     * back by someone who is not (or no longer) an administrator of that centre — or of the platform, for the 'global' scope.
     */
    public function testEachScopeIsDeniedToWhoeverMayNotUseIt(): void
    {
        $centre  = $this->centre();
        $other   = (new EducationalCentre())->setCode('87654321')->setName('Otro')->setCity('Otra ciudad');
        $teacher = $this->teacher('docente');
        $other->getAdmins()->add($teacher); // an administrator of another centre only
        $this->persist($centre, $other, $teacher, $this->definition('reports.title'));
        $this->loginAs($teacher, $centre);

        foreach ([['scope' => 'centre', 'centre' => $centre], ['scope' => 'global']] as $props) {
            try {
                $this->createLiveComponent('SettingsComponent', $props, $this->client)->call('save', ['key' => 'reports.title', 'value' => 'x']);
                self::fail(\sprintf('the %s scope must be denied', $props['scope']));
            } catch (AccessDeniedException) {
            }
        }
        self::assertNull($this->storedCentreValue($centre, 'reports.title'));
    }

    /** Someone who stops being an administrator of the centre with the page still open can no longer save through it. */
    public function testAnActionIsDeniedOnceTheRightIsLost(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $admin, $this->definition('reports.title'));
        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('SettingsComponent', ['scope' => 'centre', 'centre' => $centre], $this->client);

        $centre->getAdmins()->removeElement($admin);
        $this->em->flush();

        $this->client->catchExceptions(false);
        $this->expectException(AccessDeniedException::class);
        $component->call('save', ['key' => 'reports.title', 'value' => 'ya no es suyo']);
    }

    public function testTeacherScopeSavesAValueForTheCurrentTeacher(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $def     = $this->definition('ui.greeting');
        $this->persist($centre, $teacher, $def);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('SettingsComponent', ['scope' => 'teacher'], $this->client);
        $component->call('save', ['key' => 'ui.greeting', 'value' => 'Hola']);

        $this->em->clear();
        /** @var TeacherSettingValueRepository $teacherValues */
        $teacherValues = self::getContainer()->get(TeacherSettingValueRepository::class);
        /** @var SettingDefinitionRepository $definitions */
        $definitions = self::getContainer()->get(SettingDefinitionRepository::class);
        $reloadedDef = $definitions->findOneBy(['key' => 'ui.greeting']);
        self::assertNotNull($reloadedDef);
        /** @var \App\Repository\TeacherRepository $teachers */
        $teachers = self::getContainer()->get(\App\Repository\TeacherRepository::class);
        $reloadedTeacher = $teachers->findById($teacher->getId()->toRfc4122());
        self::assertNotNull($reloadedTeacher);
        $stored = $teacherValues->findByDefinitionAndTeacher($reloadedDef, $reloadedTeacher);
        self::assertNotNull($stored);
        self::assertSame('Hola', $stored->getValue());
    }

    public function testCentreScopeSavesAValueForTheSelectedCentre(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $def = $this->definition('reports.title');
        $this->persist($centre, $admin, $def);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('SettingsComponent', ['scope' => 'centre', 'centre' => $centre], $this->client);
        $component->call('save', ['key' => 'reports.title', 'value' => 'Título del centro']);

        $this->em->clear();
        /** @var CentreSettingValueRepository $centreValues */
        $centreValues = self::getContainer()->get(CentreSettingValueRepository::class);
        /** @var SettingDefinitionRepository $definitions */
        $definitions = self::getContainer()->get(SettingDefinitionRepository::class);
        $reloadedDef = $definitions->findOneBy(['key' => 'reports.title']);
        self::assertNotNull($reloadedDef);
        /** @var EducationalCentreRepository $centres */
        $centres = self::getContainer()->get(EducationalCentreRepository::class);
        $reloadedCentre = $centres->findById($centre->getId()->toRfc4122());
        self::assertNotNull($reloadedCentre);
        $stored = $centreValues->findByDefinitionAndCentre($reloadedDef, $reloadedCentre);
        self::assertNotNull($stored);
        self::assertSame('Título del centro', $stored->getValue());
    }

    /** The whole path a choice goes through when picked in the browser: "0" must arrive as a value, not be mistaken for "nothing". */
    public function testPickingTheChoiceZeroSavesItAndTheScreenKeepsItSelected(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $def = (new SettingDefinition())->setKey('documents.min_revision')->setType(SettingType::Choice)->setChoices('0,1')
            ->setDefaultValue('1')->setGlobalScope(true)->setCentreScope(true);
        $this->persist($centre, $admin, $def);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('SettingsComponent', ['scope' => 'centre', 'centre' => $centre], $this->client);
        $component->call('save', ['key' => 'documents.min_revision', 'value' => '0']);

        $this->em->clear();
        /** @var CentreSettingValueRepository $centreValues */
        $centreValues = self::getContainer()->get(CentreSettingValueRepository::class);
        /** @var SettingDefinitionRepository $definitions */
        $definitions = self::getContainer()->get(SettingDefinitionRepository::class);
        $reloadedDef = $definitions->findOneBy(['key' => 'documents.min_revision']);
        self::assertNotNull($reloadedDef);
        /** @var EducationalCentreRepository $centres */
        $centres        = self::getContainer()->get(EducationalCentreRepository::class);
        $reloadedCentre = $centres->findById($centre->getId()->toRfc4122());
        self::assertNotNull($reloadedCentre);
        $stored = $centreValues->findByDefinitionAndCentre($reloadedDef, $reloadedCentre);
        self::assertNotNull($stored);
        self::assertSame('0', $stored->getValue());

        $html = $component->render()->toString();
        self::assertMatchesRegularExpression('/<option value="0"\s+selected\b/', $html);
    }

    public function testSaveWithAnInvalidValueSetsLastErrorWithoutPersisting(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $def = (new SettingDefinition())->setKey('reports.count')->setType(SettingType::Integer)->setDefaultValue('0')->setCentreScope(true)->setMinValue(1)->setMaxValue(5);
        $this->persist($centre, $admin, $def);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('SettingsComponent', ['scope' => 'centre', 'centre' => $centre], $this->client);
        $component->call('save', ['key' => 'reports.count', 'value' => '999']);

        $props = json_decode((string) $component->render()->crawler()->filter('[data-live-props-value]')->attr('data-live-props-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($props);
        self::assertSame('reports.count', $props['lastError']);

        $this->em->clear();
        /** @var CentreSettingValueRepository $centreValues */
        $centreValues = self::getContainer()->get(CentreSettingValueRepository::class);
        /** @var SettingDefinitionRepository $definitions */
        $definitions = self::getContainer()->get(SettingDefinitionRepository::class);
        $reloadedDef = $definitions->findOneBy(['key' => 'reports.count']);
        self::assertNotNull($reloadedDef);
        /** @var EducationalCentreRepository $centres */
        $centres = self::getContainer()->get(EducationalCentreRepository::class);
        $reloadedCentre = $centres->findById($centre->getId()->toRfc4122());
        self::assertNotNull($reloadedCentre);
        self::assertNull($centreValues->findByDefinitionAndCentre($reloadedDef, $reloadedCentre));
    }

    /**
     * The Stimulus controller that drives this action from the browser (setting_save_controller.js)
     * deliberately sends the boolean as the literal string "true"/"false" (String(element.value)) —
     * this proves the LiveAction's own value/type handling accepts exactly that, matching the
     * round trip the browser actually performs.
     */
    public function testTeacherScopeSavesABooleanValue(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $def     = (new SettingDefinition())->setKey('ui.compact')->setType(SettingType::Boolean)->setDefaultValue('false')->setTeacherScope(true);
        $this->persist($centre, $teacher, $def);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('SettingsComponent', ['scope' => 'teacher'], $this->client);
        $component->call('save', ['key' => 'ui.compact', 'value' => 'true']);

        $this->em->clear();
        /** @var TeacherSettingValueRepository $teacherValues */
        $teacherValues = self::getContainer()->get(TeacherSettingValueRepository::class);
        /** @var SettingDefinitionRepository $definitions */
        $definitions = self::getContainer()->get(SettingDefinitionRepository::class);
        $reloadedDef = $definitions->findOneBy(['key' => 'ui.compact']);
        self::assertNotNull($reloadedDef);
        /** @var \App\Repository\TeacherRepository $teachers */
        $teachers = self::getContainer()->get(\App\Repository\TeacherRepository::class);
        $reloadedTeacher = $teachers->findById($teacher->getId()->toRfc4122());
        self::assertNotNull($reloadedTeacher);
        $stored = $teacherValues->findByDefinitionAndTeacher($reloadedDef, $reloadedTeacher);
        self::assertNotNull($stored);
        self::assertSame('true', $stored->getValue());
    }

    public function testSaveWithAnInvalidBooleanValueSetsLastErrorWithoutPersisting(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $def = (new SettingDefinition())->setKey('ui.compact')->setType(SettingType::Boolean)->setDefaultValue('false')->setCentreScope(true);
        $this->persist($centre, $admin, $def);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('SettingsComponent', ['scope' => 'centre', 'centre' => $centre], $this->client);
        $component->call('save', ['key' => 'ui.compact', 'value' => 'yes']);

        $props = json_decode((string) $component->render()->crawler()->filter('[data-live-props-value]')->attr('data-live-props-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($props);
        self::assertSame('ui.compact', $props['lastError']);

        $this->em->clear();
        /** @var CentreSettingValueRepository $centreValues */
        $centreValues = self::getContainer()->get(CentreSettingValueRepository::class);
        /** @var SettingDefinitionRepository $definitions */
        $definitions = self::getContainer()->get(SettingDefinitionRepository::class);
        $reloadedDef = $definitions->findOneBy(['key' => 'ui.compact']);
        self::assertNotNull($reloadedDef);
        /** @var EducationalCentreRepository $centres */
        $centres = self::getContainer()->get(EducationalCentreRepository::class);
        $reloadedCentre = $centres->findById($centre->getId()->toRfc4122());
        self::assertNotNull($reloadedCentre);
        self::assertNull($centreValues->findByDefinitionAndCentre($reloadedDef, $reloadedCentre));
    }

    public function testToggleLockLocksTheCentreValue(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $def = $this->definition('reports.title', 'Predeterminado');
        $this->persist($centre, $admin, $def);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('SettingsComponent', ['scope' => 'centre', 'centre' => $centre], $this->client);
        $component->call('toggleLock', ['key' => 'reports.title']);

        $this->em->clear();
        /** @var CentreSettingValueRepository $centreValues */
        $centreValues = self::getContainer()->get(CentreSettingValueRepository::class);
        /** @var SettingDefinitionRepository $definitions */
        $definitions = self::getContainer()->get(SettingDefinitionRepository::class);
        $reloadedDef = $definitions->findOneBy(['key' => 'reports.title']);
        self::assertNotNull($reloadedDef);
        /** @var EducationalCentreRepository $centres */
        $centres = self::getContainer()->get(EducationalCentreRepository::class);
        $reloadedCentre = $centres->findById($centre->getId()->toRfc4122());
        self::assertNotNull($reloadedCentre);
        $stored = $centreValues->findByDefinitionAndCentre($reloadedDef, $reloadedCentre);
        self::assertNotNull($stored);
        self::assertTrue($stored->isLocked());
    }

    public function testGetRowsExposesTheDefinitionsForTheGivenScope(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $def = $this->definition('reports.title', 'Valor por defecto');
        $this->persist($centre, $admin, $def);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('SettingsComponent', ['scope' => 'centre', 'centre' => $centre], $this->client);
        $html = (string) $component->render()->crawler()->html();

        self::assertStringContainsString('reports.title', $html);
    }

    /** First real exercise of SettingType::Choice through the component — renders as a <select> and saves like any other type. */
    public function testTeacherScopeSavesAChoiceValue(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $def     = (new SettingDefinition())->setKey('notifications.pending_review_notification_mode')->setType(SettingType::Choice)
            ->setDefaultValue('daily_digest')->setChoices('disabled,individual,daily_digest')->setTeacherScope(true);
        $this->persist($centre, $teacher, $def);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('SettingsComponent', ['scope' => 'teacher'], $this->client);
        $html = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('<select', $html);

        $component->call('save', ['key' => 'notifications.pending_review_notification_mode', 'value' => 'individual']);

        $this->em->clear();
        /** @var TeacherSettingValueRepository $teacherValues */
        $teacherValues = self::getContainer()->get(TeacherSettingValueRepository::class);
        /** @var SettingDefinitionRepository $definitions */
        $definitions = self::getContainer()->get(SettingDefinitionRepository::class);
        $reloadedDef = $definitions->findOneBy(['key' => 'notifications.pending_review_notification_mode']);
        self::assertNotNull($reloadedDef);
        /** @var \App\Repository\TeacherRepository $teachers */
        $teachers = self::getContainer()->get(\App\Repository\TeacherRepository::class);
        $reloadedTeacher = $teachers->findById($teacher->getId()->toRfc4122());
        self::assertNotNull($reloadedTeacher);
        $stored = $teacherValues->findByDefinitionAndTeacher($reloadedDef, $reloadedTeacher);
        self::assertNotNull($stored);
        self::assertSame('individual', $stored->getValue());
    }

    public function testChoiceTypeRejectsAValueOutsideItsChoices(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $def     = (new SettingDefinition())->setKey('notifications.pending_review_notification_mode')->setType(SettingType::Choice)
            ->setDefaultValue('daily_digest')->setChoices('disabled,individual,daily_digest')->setTeacherScope(true);
        $this->persist($centre, $teacher, $def);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('SettingsComponent', ['scope' => 'teacher'], $this->client);
        $component->call('save', ['key' => 'notifications.pending_review_notification_mode', 'value' => 'weekly']);

        $props = json_decode((string) $component->render()->crawler()->filter('[data-live-props-value]')->attr('data-live-props-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($props);
        self::assertSame('notifications.pending_review_notification_mode', $props['lastError']);

        $this->em->clear();
        /** @var TeacherSettingValueRepository $teacherValues */
        $teacherValues = self::getContainer()->get(TeacherSettingValueRepository::class);
        /** @var SettingDefinitionRepository $definitions */
        $definitions = self::getContainer()->get(SettingDefinitionRepository::class);
        $reloadedDef = $definitions->findOneBy(['key' => 'notifications.pending_review_notification_mode']);
        self::assertNotNull($reloadedDef);
        /** @var \App\Repository\TeacherRepository $teachers */
        $teachers = self::getContainer()->get(\App\Repository\TeacherRepository::class);
        $reloadedTeacher = $teachers->findById($teacher->getId()->toRfc4122());
        self::assertNotNull($reloadedTeacher);
        self::assertNull($teacherValues->findByDefinitionAndTeacher($reloadedDef, $reloadedTeacher));
    }

    private function dayMonthDefinition(): SettingDefinition
    {
        return (new SettingDefinition())->setKey('academic_year.start_date')->setType(SettingType::DayMonth)
            ->setDefaultValue('09-15')->setCategory('settings.category.academic_year')->setGlobalScope(true)->setCentreScope(true);
    }

    private function storedCentreValue(EducationalCentre $centre, string $key): ?string
    {
        $this->em->clear();
        /** @var CentreSettingValueRepository $centreValues */
        $centreValues = self::getContainer()->get(CentreSettingValueRepository::class);
        /** @var SettingDefinitionRepository $definitions */
        $definitions = self::getContainer()->get(SettingDefinitionRepository::class);
        $reloadedDef = $definitions->findOneBy(['key' => $key]);
        self::assertNotNull($reloadedDef);
        /** @var EducationalCentreRepository $centres */
        $centres = self::getContainer()->get(EducationalCentreRepository::class);
        $reloadedCentre = $centres->findById($centre->getId()->toRfc4122());
        self::assertNotNull($reloadedCentre);

        return $centreValues->findByDefinitionAndCentre($reloadedDef, $reloadedCentre)?->getValue();
    }

    public function testThePdfUploadButtonIsHiddenUntilAFileIsPickedAndLivesInsideTheDropzone(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $pdf = (new SettingDefinition())->setKey('reports.pdf_template_portrait')->setType(SettingType::Pdf)->setDefaultValue('')->setCentreScope(true);
        $this->persist($centre, $admin, $pdf);

        $this->loginAs($admin, $centre);
        $crawler = $this->createLiveComponent('SettingsComponent', ['scope' => 'centre', 'centre' => $centre], $this->client)->render()->crawler();

        // The file-drop controller can only show a button that is inside its own element, and it starts hidden.
        $button = $crawler->filter('[data-controller="file-drop"] button[data-file-drop-target="submit"]');
        self::assertCount(1, $button);
        self::assertStringContainsString('hidden', (string) $button->attr('class'));
        self::assertSame('Subir', trim($button->text()));
        // No second, always-visible upload button next to the dropzone.
        self::assertCount(1, $crawler->filter('form[enctype="multipart/form-data"] button[type="submit"]'));
    }

    public function testDayMonthRendersDaySelectAndMonthSelectWithTheDefaultOption(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $admin, $this->dayMonthDefinition());

        $this->loginAs($admin, $centre);
        $crawler = $this->createLiveComponent('SettingsComponent', ['scope' => 'centre', 'centre' => $centre], $this->client)->render()->crawler();

        self::assertCount(31, $crawler->filter('[data-setting-save-target="day"] option'));
        self::assertSame('15', $crawler->filter('[data-setting-save-target="day"] option[selected]')->attr('value'));
        self::assertSame('__default__', $crawler->filter('[data-setting-save-target="month"] option[selected]')->attr('value'));
        self::assertStringContainsString('15 de septiembre', $crawler->filter('[data-setting-save-target="month"] option[selected]')->text());
    }

    public function testDayMonthSavesAValidDate(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $admin, $this->dayMonthDefinition());

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('SettingsComponent', ['scope' => 'centre', 'centre' => $centre], $this->client);
        $component->call('save', ['key' => 'academic_year.start_date', 'value' => '08-15']);

        $crawler = $component->render()->crawler();
        self::assertSame('15', $crawler->filter('[data-setting-save-target="day"] option[selected]')->attr('value'));
        self::assertSame('8', $crawler->filter('[data-setting-save-target="month"] option[selected]')->attr('value'));
        self::assertSame('08-15', $this->storedCentreValue($centre, 'academic_year.start_date'));
    }

    public function testDayMonthRejectsADateThatDoesNotExist(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $admin, $this->dayMonthDefinition());

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('SettingsComponent', ['scope' => 'centre', 'centre' => $centre], $this->client);
        $component->call('save', ['key' => 'academic_year.start_date', 'value' => '04-31']);

        $html = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('Esa fecha no existe', $html);
        self::assertNull($this->storedCentreValue($centre, 'academic_year.start_date'));
    }
}
