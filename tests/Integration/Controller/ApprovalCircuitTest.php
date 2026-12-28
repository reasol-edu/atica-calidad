<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\AcademicYear;
use App\Entity\ApprovalStep;
use App\Entity\ApprovalStepType;
use App\Entity\Document;
use App\Entity\DocumentRevision;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\ListItem;
use App\Entity\PersonName;
use App\Entity\SpecificProfile;
use App\Entity\SpecificProfileAssignment;
use App\Entity\Teacher;
use App\Tests\Integration\ControllerTestCase;
use App\Service\Approval\ApprovalCircuit;
use App\Service\DeletionBlockers;
use App\Service\DocumentRevisionReviewer;
use App\Service\Form\FormModelService;
use App\Service\PendingReviewFinder;
use App\Twig\Components\SectionBrowserComponent;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/** The circuit of a folder — who reviews and who approves what comes into it — for uploaded files and models, and who may decide each step. */
final class ApprovalCircuitTest extends ControllerTestCase
{
    use InteractsWithLiveComponents;

    private EducationalCentre $centre;
    private AcademicYear $year;
    private DocumentSection $section;
    private Folder $folder;
    private SpecificProfile $uploading;
    private SpecificProfile $reviewing;
    private SpecificProfile $approving;
    private SpecificProfile $heads;
    private ListItem $maths;
    private ListItem $science;
    private Teacher $uploader;
    private Teacher $reviewer;
    private Teacher $approver;
    private Teacher $quality;

    protected function setUp(): void
    {
        parent::setUp();
        $this->centre = (new EducationalCentre())->setCode('29000001')->setName('IES Uno')->setCity('Málaga');
        $this->year   = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($this->centre);
        $this->centre->setActiveAcademicYear($this->year);
        $this->section = (new DocumentSection())->setEducationalCentre($this->centre)->setName('Procesos');
        $this->folder  = (new Folder())->setDocumentSection($this->section)->setName('Procedimientos');
        $profile       = fn (string $name): SpecificProfile => (new SpecificProfile())->setEducationalCentre($this->centre)->setName($name);
        [$this->uploading, $this->reviewing, $this->approving] = [$profile('Autoría'), $profile('Revisión'), $profile('Dirección')];
        $departments   = (new ListItem())->setEducationalCentre($this->centre)->setName('Departamento');
        $this->maths   = (new ListItem())->setEducationalCentre($this->centre)->setName('Matemáticas')->setParent($departments);
        $this->science = (new ListItem())->setEducationalCentre($this->centre)->setName('Ciencias')->setParent($departments);
        $this->heads   = $profile('Jefatura')->setListItem($departments);
        [$this->uploader, $this->reviewer, $this->approver, $this->quality] = array_map($this->person(...), ['autora', 'revisor', 'directora', 'calidad']);
        $this->centre->addQualityManager($this->quality);
        $this->folder->addUploadProfile($this->uploading);
        $this->persist(
            $this->centre, $this->year, $this->section, $this->folder, $this->uploading, $this->reviewing, $this->approving, $departments, $this->maths, $this->science, $this->heads,
            $this->uploader, $this->reviewer, $this->approver, $this->quality,
            new SpecificProfileAssignment($this->uploading, null, $this->uploader),
            new SpecificProfileAssignment($this->reviewing, null, $this->reviewer),
            new SpecificProfileAssignment($this->approving, null, $this->approver),
        );
    }

    public function testAnUploadedFileGoesThroughTheReviewAndThenTheApproval(): void
    {
        $this->circuit();
        $revision = $this->upload();
        self::assertSame(['pending', 'waiting'], $this->states($revision));
        self::assertSame([true, false, false], [$this->isWaitingFor($this->reviewer), $this->isWaitingFor($this->approver), $this->isWaitingFor($this->quality)]);

        // Not her turn: neither from the folder nor through what every screen uses.
        self::assertSame(403, $this->decide($this->approver, $revision, 'aprobar'));
        $this->assertRefused($this->approver, $revision);
        self::assertSame(['pending', 'waiting'], $this->states($revision));

        self::assertSame(302, $this->decide($this->reviewer, $revision, 'aprobar'));
        self::assertSame(['approved', 'pending'], $this->states($revision));
        self::assertNull($this->revision($revision)->getDocument()->getActiveRevision(), 'reviewed is not in force');
        self::assertSame(403, $this->decide($this->reviewer, $revision, 'aprobar'), 'his step is done');

        self::assertSame(302, $this->decide($this->approver, $revision, 'aprobar'));
        $done = $this->revision($revision);
        self::assertSame($done, $done->getDocument()->getActiveRevision());
        self::assertSame('directora', $done->getReviewedBy()?->getUsername());
        self::assertSame(['revisor', 'directora'], $done->getSteps()->map(static fn (ApprovalStep $s): ?string => $s->getDecidedBy()?->getUsername())->toArray());
    }

    public function testSentBackAtAnyStepItStartsAgainFromTheFirstWithTheNextVersion(): void
    {
        $this->circuit();
        $first = $this->upload();
        $this->decide($this->reviewer, $first, 'aprobar');
        $this->decide($this->approver, $first, 'rechazar', 'Falta la firma');
        self::assertSame(['approved', 'rejected'], $this->states($first));
        self::assertSame('Falta la firma', $this->revision($first)->getReviewResult());

        $second = $this->uploadRevision($this->revision($first)->getDocument());
        self::assertSame(['pending', 'waiting'], $this->states($second));
        $this->decide($this->reviewer, $second, 'rechazar', 'No');
        self::assertSame(['rejected', 'cancelled'], $this->states($second));
        self::assertFalse($this->isWaitingFor($this->approver));
    }

    public function testChangingTheFolderDoesNotChangeWhatIsUnderWay(): void
    {
        $this->circuit();
        $revision = $this->upload();
        $folder   = $this->folderNow();
        foreach ($folder->getApprovalSteps()->toArray() as $step) {
            $folder->removeApprovalStep($step);
        }
        $this->em->flush();

        self::assertSame(['pending', 'waiting'], $this->states($revision));
        self::assertTrue($this->isWaitingFor($this->reviewer));
        self::assertTrue($this->revision($this->upload('Otro'))->isApproved(), 'a folder without a circuit publishes at once');
    }

    public function testWhoPreparesItDoesNotReviewItButMayApproveIt(): void
    {
        $this->circuit();
        $this->hold($this->reviewing, $this->uploader);
        $this->hold($this->approving, $this->uploader);
        $revision = $this->upload();
        self::assertFalse($this->isWaitingFor($this->uploader));
        self::assertSame(403, $this->decide($this->uploader, $revision, 'aprobar'));

        $this->decide($this->reviewer, $revision, 'aprobar');
        self::assertTrue($this->revision($revision)->isPendingReview(), 'approving what one uploads is still something one does');
        self::assertTrue($this->isWaitingFor($this->uploader));
        self::assertSame(302, $this->decide($this->uploader, $revision, 'aprobar'));
        self::assertTrue($this->revision($revision)->isApproved());
    }

    public function testWhoManagesTheFolderUnblocksAStepButNotWhatTheyPrepared(): void
    {
        $this->circuit();
        $revision = $this->upload();
        self::assertSame(302, $this->decide($this->quality, $revision, 'aprobar'));
        self::assertSame(['approved', 'pending'], $this->states($revision));

        $own = $this->upload('Propio', $this->quality);
        self::assertSame(403, $this->decide($this->quality, $own, 'aprobar'), 'the review is somebody else\'s');
        $this->decide($this->reviewer, $own, 'aprobar');
        self::assertSame(302, $this->decide($this->quality, $own, 'aprobar'));
    }

    /** What was pending when the version arrived in a folder that asks nobody any more: a step without people, neither in force nor stuck. */
    public function testAPendingVersionWithNobodyToAskIsDecidedByWhoManagesTheFolder(): void
    {
        $document = new Document($this->folderNow(), 'Antiguo');
        $file     = new \App\Entity\DocumentFile(hash('sha256', 'antiguo'), 'antiguo', 'text/plain', 'antiguo.txt', 7);
        $pending  = new DocumentRevision($document, 1, $file, true, $this->now($this->uploader));
        $this->persist($file, $document, $pending);
        $id = $pending->getId()->toRfc4122();
        self::assertSame(['pending'], $this->states($id));
        self::assertNull($this->revision($id)->getDocument()->getActiveRevision());

        foreach ([$this->uploader, $this->reviewer, $this->approver] as $person) {
            self::assertSame(403, $this->decide($person, $id, 'aprobar'));
        }
        self::assertStringContainsString('/aprobar"', $this->treeOf($id), 'offered to who can');
        self::assertSame(302, $this->decide($this->quality, $id, 'aprobar'));
        self::assertTrue($this->revision($id)->isApproved());
    }

    public function testADeletedProfileOrElementLeavesTheStepToWhoManagesTheFolder(): void
    {
        $this->hold($this->heads, $this->reviewer, $this->maths);
        $folder = $this->folderNow();
        $review = $folder->addApprovalStep(ApprovalStepType::Review, preparerDecides: false);
        $folder->addApprover($this->em->getReference(SpecificProfile::class, $this->heads->getId()), $this->em->getReference(ListItem::class, $this->maths->getId()), $review);
        $folder->addApprover($this->em->getReference(SpecificProfile::class, $this->approving->getId()), null, $folder->addApprovalStep(ApprovalStepType::Approve));
        $this->em->flush();
        $revision = $this->upload();
        self::assertTrue($this->isWaitingFor($this->reviewer));

        // While it waits neither is deleted from the screens; only the database (the document in the trash) lets it happen.
        $blockers = $this->service(DeletionBlockers::class);
        self::assertContains('checks', array_column($blockers->ofProfile($this->em->find(SpecificProfile::class, $this->heads->getId())), 'group'));
        self::assertContains('checks', array_column($blockers->ofListItems($this->centreNow(), [$this->maths->getId()->toRfc4122()]), 'group'));
        self::assertContains('checks', array_column($blockers->ofProfile($this->em->find(SpecificProfile::class, $this->approving->getId())), 'group'), 'its turn has not come, but it will');

        $this->em->getConnection()->executeStatement('UPDATE approval_step_profile SET list_item_id = NULL WHERE limited = ?', [true], [\Doctrine\DBAL\ParameterType::BOOLEAN]);
        self::assertSame(ApprovalCircuit::LOST, $this->service(ApprovalCircuit::class)->stateOf($this->revision($revision)->getCurrentStep() ?? self::fail('No step.')));
        self::assertFalse($this->isWaitingFor($this->reviewer), 'it does not become the whole profile\'s');
        self::assertStringContainsString('ya no existe: puede decidirlo quien gestiona la carpeta', $this->treeOf($revision));
        self::assertSame(302, $this->decide($this->quality, $revision, 'aprobar'));

        // The profile itself, with the step of the approval waiting for it.
        $this->em->getConnection()->executeStatement('DELETE FROM specific_profile WHERE name = ?', ['Dirección']);
        self::assertSame(['approved', 'pending'], $this->states($revision));
        self::assertSame(302, $this->decide($this->quality, $revision, 'aprobar'));
        self::assertTrue($this->revision($revision)->isApproved());
    }

    /** Were the review left without people when its profile goes, what comes later still has to be approved. */
    public function testAFolderThatLosesTheProfileOfAStepKeepsTheOther(): void
    {
        $this->circuit();
        $this->em->getConnection()->executeStatement('DELETE FROM specific_profile WHERE name = ?', ['Revisión']);
        $this->em->clear();
        self::assertSame(['pending'], $this->states($this->upload()));
        self::assertTrue($this->isWaitingFor($this->approver));

        $this->em->getConnection()->executeStatement('DELETE FROM specific_profile WHERE name = ?', ['Dirección']);
        $this->em->clear();
        self::assertTrue($this->revision($this->upload('Otro'))->isApproved(), 'nobody is asked any more');
    }

    public function testAStepLimitedToTheElementIsForThoseOfTheSubprofileItWasUploadedAs(): void
    {
        $this->hold($this->heads, $this->reviewer, $this->maths);
        $this->hold($this->heads, $this->approver, $this->science);
        $folder = $this->folderNow()->setGroupByProfile(true)->addUploadProfile($this->em->getReference(SpecificProfile::class, $this->heads->getId()));
        $folder->addApprover($this->em->getReference(SpecificProfile::class, $this->heads->getId()), null, $folder->addApprovalStep(ApprovalStepType::Approve, elementScoped: true));
        $this->em->flush();

        $id = $this->upload('De matemáticas', $this->quality, $this->heads->getId()->toRfc4122() . ':' . $this->maths->getId()->toRfc4122());
        self::assertTrue($this->isWaitingFor($this->reviewer));
        self::assertFalse($this->isWaitingFor($this->approver), 'the head of another department');
        self::assertSame(403, $this->decide($this->approver, $id, 'aprobar'));
    }

    public function testNobodyFromAnotherCentreDecidesAnythingAndNobodyOutOfTheCourseReviewsWhatTheyAreAskedTo(): void
    {
        $other    = (new EducationalCentre())->setCode('29000002')->setName('IES Dos')->setCity('Málaga');
        $year     = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($other);
        $other->setActiveAcademicYear($year);
        $outsider = (new Teacher(new PersonName('Nombre', 'Ajena')))->setUsername('ajena')->addAcademicYear($year);
        $other->addQualityManager($outsider);
        $same     = (new SpecificProfile())->setEducationalCentre($other)->setName('Revisión');
        $gone     = (new Teacher(new PersonName('Nombre', 'Antigua')))->setUsername('antigua');
        $this->persist($other, $year, $outsider, $same, new SpecificProfileAssignment($same, null, $outsider), $gone);
        $this->hold($this->reviewing, $gone);
        $this->circuit();
        $revision = $this->upload(checker: $this->reviewing);
        self::assertSame(['pending', 'pending'], [$this->states($revision)[0], $this->revision($revision)->getAddedStep()?->getState()->value]);

        $this->assertRefused($outsider, $revision);
        $this->assertRefused($gone, $revision);
        self::assertSame(['revisor'], array_map(static fn (Teacher $t): string => $t->getUsername(), $this->service(ApprovalCircuit::class)->teachersOf($this->revision($revision)->getCurrentStep() ?? self::fail('No step.'))));
        $this->loginAs($this->now($outsider), $this->em->find(EducationalCentre::class, $other->getId()) ?? self::fail('No centre.'));
        $this->client->request('GET', '/revisiones');
        self::assertStringNotContainsString('Procedimiento', (string) $this->client->getResponse()->getContent());
    }

    public function testAnUploadedFileMayAskForAReviewBeforeTheCircuitOfTheFolder(): void
    {
        $folder = $this->folderNow();
        $folder->addApprover($this->em->getReference(SpecificProfile::class, $this->approving->getId()));
        $this->em->flush();
        $revision = $this->upload(checker: $this->reviewing);
        self::assertSame(['pending', 'waiting'], $this->states($revision));
        self::assertSame(403, $this->decide($this->quality, $revision, 'aprobar'), 'who was asked by name of their profile, and nobody instead');

        // Its next version may ask nobody.
        $this->decide($this->reviewer, $revision, 'aprobar');
        $this->decide($this->approver, $revision, 'aprobar');
        self::assertSame(['pending'], $this->states($this->uploadRevision($this->revision($revision)->getDocument())));
    }

    public function testAModelIsReviewedAndApprovedLikeAnyDocument(): void
    {
        $this->circuit();
        $service = $this->service(FormModelService::class);
        $model   = $service->create($this->folderNow(), 'Acta de reunión', 'MD01');
        $service->saveDraft($model, ['sections' => [['title' => 'Datos', 'blocks' => [['type' => 'field', 'fieldType' => 'text', 'label' => 'Asunto']]]]], $model->getDraftVersion(), $this->now($this->quality));
        $id = $model->getId()->toRfc4122();

        // With a review before the approval nobody approves it at once by sending it.
        $this->loginAs($this->now($this->quality), $this->centreNow());
        $this->client->request('GET', "/modelos/{$id}");
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="send-approve"]');
        $this->client->request('POST', "/modelos/{$id}/enviar", ['_token' => $this->csrfToken('form_model_send_' . $id), 'approve' => '1']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', "/modelos/{$id}/enviar", ['_token' => $this->csrfToken('form_model_send_' . $id), 'checker' => $this->uploading->getId()->toRfc4122()]);
        self::assertResponseRedirects();

        $revision = $this->latest('Acta de reunión');
        self::assertSame(['pending', 'waiting', 'waiting'], $this->states($revision));
        foreach ([$this->uploader, $this->reviewer, $this->approver] as $person) {
            self::assertTrue($this->isWaitingFor($person), $person->getUsername());
            self::assertSame(302, $this->decide($person, $revision, 'aprobar'));
        }
        self::assertTrue($this->revision($revision)->isApproved());
    }

    public function testTheSettingsOfTheFolderStaySimpleAndAddAReviewWhenAsked(): void
    {
        $component = $this->settings();
        self::assertStringContainsString('Quién aprueba', (string) $component->render());
        self::assertCount(0, $component->render()->crawler()->filter('[data-testid="prior-review"]'));

        $component->call('addPriorReview');
        self::assertCount(1, $component->render()->crawler()->filter('[data-testid="prior-review"]'));
        $circuit            = $this->circuitIn($component);
        self::assertSame(['review', 'approve'], array_column($circuit, 'type'));
        self::assertSame([false, true], array_column($circuit, 'preparer'), 'who prepares it does not review it');
        $circuit[0]['keys'] = [$this->reviewing->getId()->toRfc4122(), $this->heads->getId()->toRfc4122() . ':' . $this->maths->getId()->toRfc4122(), 'no-existe'];
        $circuit[1]['keys'] = [$this->approving->getId()->toRfc4122()];
        $component->set('circuit', $circuit)->call('saveFolderProfiles', ['id' => $this->folder->getId()->toRfc4122()]);
        self::assertSame([['review', ['Revisión', 'Jefatura Matemáticas'], false], ['approve', ['Dirección'], true]], $this->savedCircuit());

        // A second review before the first: written over, never two steps in the same position.
        $circuit = $this->circuitIn($component);
        array_unshift($circuit, ['type' => 'review', 'name' => 'Secretaría', 'keys' => [$this->uploading->getId()->toRfc4122()], 'scoped' => false, 'preparer' => false]);
        $component->set('circuit', $circuit)->call('saveFolderProfiles', ['id' => $this->folder->getId()->toRfc4122()]);
        self::assertSame(['Autoría', 'Revisión', 'Jefatura Matemáticas', 'Dirección'], array_merge(...array_column($this->savedCircuit(), 1)));

        $component->call('removePriorReview', ['index' => 0])->call('removePriorReview', ['index' => 0])->call('removePriorReview', ['index' => 0]);
        $component->call('saveFolderProfiles', ['id' => $this->folder->getId()->toRfc4122()]);
        self::assertSame([['approve', ['Dirección'], true]], $this->savedCircuit(), 'the approval is not a review to take away');

        $circuit            = $this->circuitIn($component);
        $circuit[0]['keys'] = [];
        $component->set('circuit', $circuit)->call('saveFolderProfiles', ['id' => $this->folder->getId()->toRfc4122()]);
        self::assertSame([], $this->savedCircuit());
        self::assertFalse($this->folderNow()->requiresApproval());
    }

    // ── What the tests use ───────────────────────────────────────────────────

    /** «Revisión» reviews what comes into the folder and «Dirección» approves it. */
    private function circuit(): void
    {
        $folder = $this->folderNow();
        $folder->addApprover($this->em->getReference(SpecificProfile::class, $this->reviewing->getId()), null, $folder->addApprovalStep(ApprovalStepType::Review, preparerDecides: false));
        $folder->addApprover($this->em->getReference(SpecificProfile::class, $this->approving->getId()), null, $folder->addApprovalStep(ApprovalStepType::Approve));
        $this->em->flush();
    }

    private function person(string $username): Teacher
    {
        return (new Teacher(new PersonName('Nombre', ucfirst($username))))->setUsername($username)->addAcademicYear($this->year);
    }

    private function hold(SpecificProfile $profile, Teacher $teacher, ?ListItem $item = null): void
    {
        $this->persist(new SpecificProfileAssignment($this->em->getReference(SpecificProfile::class, $profile->getId()), $item === null ? null : $this->em->getReference(ListItem::class, $item->getId()), $this->now($teacher)));
    }

    /** Uploads a file to the folder from its page; the id of the revision. */
    private function upload(string $name = 'Procedimiento', ?Teacher $by = null, string $profileKey = '', ?SpecificProfile $checker = null): string
    {
        $folderId = $this->folder->getId()->toRfc4122();
        $this->loginAs($this->now($by ?? $this->uploader), $this->centreNow());
        $this->client->request('GET', '/revisiones');
        $this->client->request('POST', "/arbol-documental/carpetas/{$folderId}/subir", ['_token' => $this->csrfToken('folder_upload_' . $folderId), 'items' => [['version' => '1', 'profileKey' => $profileKey]]] + ($checker === null ? [] : ['checker' => $checker->getId()->toRfc4122()]), ['files' => [$this->file($name)]]);
        self::assertResponseRedirects();

        return $this->latest($name);
    }

    private function uploadRevision(Document $document): string
    {
        $folderId = $this->folder->getId()->toRfc4122();
        $id       = $document->getId()->toRfc4122();
        $name     = $document->getName();
        $this->loginAs($this->now($this->quality), $this->centreNow());
        $this->client->request('GET', '/revisiones');
        $this->client->request('POST', "/arbol-documental/carpetas/{$folderId}/documentos/{$id}/revisiones", ['_token' => $this->csrfToken('folder_document_revision_' . $id)], ['file' => $this->file($name)]);
        self::assertResponseRedirects();

        return $this->latest($name);
    }

    private function file(string $name): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'circuit_test_');
        file_put_contents($path, $name . random_bytes(4));

        return new UploadedFile($path, $name . '.txt', null, null, true);
    }

    /** The id of the last revision of the document with $name. */
    private function latest(string $name): string
    {
        $this->em->clear();
        $document  = $this->em->getRepository(Document::class)->findOneBy(['name' => $name]) ?? self::fail('Not uploaded: ' . $name);
        $revisions = $document->getRevisions()->toArray();
        usort($revisions, static fn (DocumentRevision $a, DocumentRevision $b): int => $b->getVersion() <=> $a->getVersion());

        return $revisions[0]->getId()->toRfc4122();
    }

    /** Decides from the folder; the status it answers with. */
    private function decide(Teacher $person, string $revisionId, string $decision, string $why = ''): int
    {
        $documentId = $this->revision($revisionId)->getDocument()->getId()->toRfc4122();
        $folderId   = $this->folder->getId()->toRfc4122();
        $this->loginAs($this->now($person), $this->centreNow());
        $this->client->request('GET', '/revisiones');
        $this->client->request('POST', "/arbol-documental/carpetas/{$folderId}/documentos/{$documentId}/revisiones/{$revisionId}/{$decision}", ['_token' => $this->csrfToken('folder_document_revision_review_' . $revisionId), 'reviewResult' => $why]);

        return $this->client->getResponse()->getStatusCode();
    }

    /** Through the service every screen ends up in. */
    private function assertRefused(Teacher $person, string $revisionId): void
    {
        try {
            $this->service(DocumentRevisionReviewer::class)->approve($this->revision($revisionId), $this->now($person), null, $this->centreNow());
            self::fail($person->getUsername() . ' should not decide it.');
        } catch (AccessDeniedException) {
            self::assertTrue($this->revision($revisionId)->isPendingReview());
        }
    }

    /** @return list<string> */
    private function states(string $revisionId): array
    {
        return array_values($this->revision($revisionId)->getSteps()->map(static fn (ApprovalStep $s): string => $s->getState()->value)->toArray());
    }

    private function isWaitingFor(Teacher $teacher): bool
    {
        $this->em->clear();

        return $this->service(PendingReviewFinder::class)->forTeacher($this->now($teacher), $this->centreNow()) !== [];
    }

    private function treeOf(string $revisionId): string
    {
        $document = $this->revision($revisionId)->getDocument()->getId()->toRfc4122();
        $this->loginAs($this->now($this->uploader), $this->centreNow());
        $this->loginAs($this->now($this->quality), $this->centreNow());
        $component = $this->createLiveComponent('SectionBrowserComponent', ['centre' => $this->centreNow(), 'initialSectionId' => $this->section->getId()->toRfc4122()], $this->client);
        $component->call('toggleFolder', ['id' => $this->folder->getId()->toRfc4122()])->call('toggleRevisionPanel', ['folderId' => $this->folder->getId()->toRfc4122(), 'id' => $document]);

        return (string) $component->render();
    }

    private function settings(): TestLiveComponent
    {
        $this->loginAs($this->now($this->quality), $this->centreNow());
        $component = $this->createLiveComponent('SectionBrowserComponent', ['centre' => $this->centreNow(), 'initialSectionId' => $this->section->getId()->toRfc4122()], $this->client);
        $component->call('toggleFolderSettings', ['id' => $this->folder->getId()->toRfc4122()]);

        return $component;
    }

    /** @return list<array{type: string, name: string, keys: list<string>, scoped: bool, preparer: bool}> */
    private function circuitIn(TestLiveComponent $component): array
    {
        $instance = $component->component();
        self::assertInstanceOf(SectionBrowserComponent::class, $instance);

        return $instance->circuit;
    }

    /** @return list<array{string, list<string>, bool}> type, people and whether who prepares it decides, of each step saved */
    private function savedCircuit(): array
    {
        return array_values($this->folderNow()->getApprovalSteps()->map(static fn ($s): array => [
            $s->getType()->value,
            array_map(static fn ($a): string => trim($a->getSpecificProfile()->getName() . ' ' . $a->getListItem()?->getName()), $s->getApprovers()),
            $s->isPreparerDecides(),
        ])->toArray());
    }

    private function revision(string $id): DocumentRevision
    {
        $this->em->clear();

        return $this->em->find(DocumentRevision::class, $id) ?? self::fail('The revision is gone.');
    }

    private function now(Teacher $teacher): Teacher
    {
        return $this->em->find(Teacher::class, $teacher->getId()) ?? self::fail('No such teacher.');
    }

    private function centreNow(): EducationalCentre
    {
        return $this->em->find(EducationalCentre::class, $this->centre->getId()) ?? self::fail('No such centre.');
    }

    private function folderNow(): Folder
    {
        $this->em->clear();

        return $this->em->find(Folder::class, $this->folder->getId()) ?? self::fail('The folder is gone.');
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    private function csrfToken(string $id): string
    {
        $requestStack = $this->service(\Symfony\Component\HttpFoundation\RequestStack::class);
        $request      = $this->client->getRequest();
        $requestStack->push($request);
        try {
            $token = $this->service(\Symfony\Component\Security\Csrf\CsrfTokenManagerInterface::class)->getToken($id)->getValue();
            $request->getSession()->save();

            return $token;
        } finally {
            $requestStack->pop();
        }
    }
}
