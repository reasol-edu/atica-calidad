<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\AcademicYear;
use App\Entity\CentreSettingValue;
use App\Entity\Document;
use App\Entity\DocumentRevision;
use App\Entity\DocumentRevisionCheck;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\ListItem;
use App\Entity\PersonName;
use App\Entity\RejectionReason;
use App\Entity\SettingDefinition;
use App\Entity\SettingType;
use App\Entity\SpecificProfile;
use App\Entity\SpecificProfileAssignment;
use App\Entity\Teacher;
use App\Model\ProfileAssignmentRow;
use App\Repository\DocumentRepository;
use App\Repository\DocumentRevisionCheckRepository;
use App\Repository\EmailNotificationLogRepository;
use App\Repository\FolderRepository;
use App\Repository\TeacherRepository;
use App\Search\Extractor\PdfExtractor;
use App\Service\DeletionBlockers;
use App\Service\DocumentRevisionReviewer;
use App\Service\DocumentTreeAccessChecker;
use App\Service\Integrity\RevisionIntegrity;
use App\Service\ListItemUsage;
use App\Service\PendingReviewFinder;
use App\Service\Writing\RevisionCheckers;
use App\Service\Writing\RevisionCheckService;
use App\Service\Writing\WritingException;
use App\Tests\Integration\ControllerTestCase;
use App\Twig\Components\ReviewQueueComponent;
use App\Twig\Components\SectionBrowserComponent;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/** «Revisado por»: the people of the profile asked to look at a written document before it goes on, and that nobody gets round them. */
final class WrittenDocumentCheckTest extends ControllerTestCase
{
    use InteractsWithLiveComponents;

    private EducationalCentre $centre;
    private Folder $folder;
    private SpecificProfile $writers;
    private Teacher $author;
    private Teacher $checker;
    private Teacher $approver;
    private Teacher $other;
    private Teacher $quality;
    private SpecificProfile $checking;
    private SpecificProfile $others;
    private SpecificProfile $tutors;
    private ListItem $eso;
    private ListItem $first;
    private ListItem $second;
    private ListItem $bach;

    protected function setUp(): void
    {
        parent::setUp();
        $this->centre = (new EducationalCentre())->setCode('29000001')->setName('IES Uno')->setCity('Málaga');
        $year         = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($this->centre);
        $this->centre->setActiveAcademicYear($year);
        $section      = (new DocumentSection())->setEducationalCentre($this->centre)->setName('Procesos');
        $this->folder = (new Folder())->setDocumentSection($section)->setName('Definiciones');
        $writers      = $this->writers = (new SpecificProfile())->setEducationalCentre($this->centre)->setName('Redacción');
        $approvers    = (new SpecificProfile())->setEducationalCentre($this->centre)->setName('Aprobación');
        $this->folder->addUploadProfile($writers);
        $this->folder->addReviewProfile($approvers);
        foreach (['author' => 'autora', 'checker' => 'revisora', 'approver' => 'aprobadora', 'other' => 'otra', 'quality' => 'calidad'] as $property => $username) {
            $this->{$property} = (new Teacher(new PersonName('Nombre', ucfirst($username))))->setUsername($username)->setEmail($username . '@example.test');
            $this->{$property}->addAcademicYear($year);
        }
        $this->centre->addQualityManager($this->quality);
        $this->checking = (new SpecificProfile())->setEducationalCentre($this->centre)->setName('Revisión');
        $this->others   = (new SpecificProfile())->setEducationalCentre($this->centre)->setName('Otra revisión');
        // A profile of a list with two levels: Niveles › ESO › 1º, 2º; and Bachillerato.
        $item         = fn (string $name, ?ListItem $parent): ListItem => (new ListItem())->setEducationalCentre($this->centre)->setName($name)->setParent($parent);
        $levels       = $item('Niveles', null);
        $this->eso    = $item('ESO', $levels);
        $this->first  = $item('1º ESO', $this->eso);
        $this->second = $item('2º ESO', $this->eso);
        $this->bach   = $item('Bachillerato', $levels);
        $this->tutors = (new SpecificProfile())->setEducationalCentre($this->centre)->setName('Tutoría')->setListItem($levels);
        $footer = (new SettingDefinition())->setKey('forms.document_footer')->setType(SettingType::Layout)->setDefaultValue('')->setCentreScope(true)->setGlobalScope(true);
        $this->persist(
            $this->centre, $year, $section, $this->folder, $writers, $approvers, $this->author, $this->checker, $this->approver, $this->other, $this->quality,
            $levels, $this->eso, $this->first, $this->second, $this->bach, $this->checking, $this->others, $this->tutors,
            new SpecificProfileAssignment($this->checking, null, $this->checker),
            new SpecificProfileAssignment($this->others, null, $this->other),
            new SpecificProfileAssignment($writers, null, $this->author),
            new SpecificProfileAssignment($approvers, null, $this->approver),
            $footer, (new CentreSettingValue())->setDefinition($footer)->setCentre($this->centre)->setValue('<p>Revisa {revisado_por} ({fecha_revisado}); aprueba {aprobado_por}.</p>'),
        );
    }

    public function testItIsTheCheckersTurnFirstAndTheApproversAfterwards(): void
    {
        $id = $this->send($this->checking);

        self::assertSame([$id], $this->queueOf($this->checker));
        self::assertSame([], $this->queueOf($this->approver), 'not their turn yet');
        self::assertStringContainsString('Revisa ();', $this->pdfOf($id));

        // Nobody decides meanwhile: not the approver, not quality, by the folder's routes or by the service all of them use.
        foreach ([$this->approver, $this->quality] as $person) {
            foreach (['aprobar', 'rechazar'] as $decision) {
                $this->decide($id, $person, $decision);
                $revision = $this->revision($id);
                self::assertTrue($revision->isPendingReview(), $person->getUsername() . ' ' . $decision);
            }
        }
        try {
            $this->service(DocumentRevisionReviewer::class)->approve($this->revision($id), $this->now($this->approver), null, $this->centreNow());
            self::fail('The reviewers cannot get round the check.');
        } catch (WritingException $e) {
            self::assertSame('awaiting_check', $e->reason);
        }

        $this->queueAction($this->checker, 'confirmCheck', $id);
        $revision = $this->revision($id);
        self::assertTrue($revision->isPendingReview(), 'the folder still asks for approval');
        self::assertNull($revision->getDocument()->getActiveRevision());
        self::assertSame([], $this->queueOf($this->checker));
        self::assertSame([$id], $this->queueOf($this->approver));
        self::assertMatchesRegularExpression('#Revisa Nombre Revisora \(\d\d/\d\d/\d{4}\); aprueba \.#', $this->pdfOf($id));

        $this->decide($id, $this->approver, 'aprobar');
        self::assertTrue($this->revision($id)->isApproved());
        self::assertMatchesRegularExpression('#Revisa Nombre Revisora \(\d\d/\d\d/\d{4}\); aprueba Nombre Aprobadora\.#', $this->pdfOf($id));
    }

    public function testInAFolderWithoutApprovalItIsInForceWhenTheCheckerConfirms(): void
    {
        $this->withoutApproval();
        $id = $this->send($this->checking);
        self::assertTrue($this->revision($id)->isPendingReview());
        self::assertNull($this->revision($id)->getDocument()->getActiveRevision());

        $this->queueAction($this->checker, 'confirmCheck', $id);
        $revision = $this->revision($id);
        self::assertSame($revision, $revision->getDocument()->getActiveRevision());
        self::assertNull($revision->getReviewedBy(), 'nobody approved it: the folder asks for none');
        self::assertStringContainsString('aprueba .', $this->pdfOf($id));
    }

    public function testSentBackItIsRejectedWithAReasonAndCannotBeApprovedLater(): void
    {
        $id = $this->send($this->checking);
        $this->loginAs($this->now($this->checker), $this->centreNow());
        $component = $this->createLiveComponent('ReviewQueueComponent', ['centre' => $this->centreNow()], $this->client);
        $component->call('startReject', ['id' => $this->revision($id)->getId()->toRfc4122()]);
        $component->call('confirmReject');
        self::assertStringContainsString('Indica el motivo', (string) $component->render());
        self::assertTrue($this->revision($id)->isPendingReview());
        $component->set('rejectReason', 'Falta el apartado 4')->call('confirmReject');

        $revision = $this->revision($id);
        self::assertTrue($revision->isRejected());
        self::assertSame('Falta el apartado 4', $revision->getReviewResult());
        self::assertSame('revisora', $revision->getReviewedBy()?->getUsername());

        $this->decide($id, $this->approver, 'aprobar');
        self::assertTrue($this->revision($id)->isRejected());

        // Its author starts again from what was sent back.
        $this->loginAs($this->now($this->author), $this->centreNow());
        $this->client->request('POST', "/arbol-documental/redactar/{$id}/editar", ['_token' => $this->csrfToken('write_edit_' . $id)]);
        self::assertResponseRedirects("/arbol-documental/redactar/{$id}");
    }

    public function testTheReadyMadeReasonsSpeakOfATextNotOfAFileUnlessTheCentreHasItsOwn(): void
    {
        $id = $this->send($this->checking);
        self::assertSame('Falta un apartado', $this->reasonsFor($this->checker, $id)[0]);

        $this->queueAction($this->checker, 'confirmCheck', $id);
        $reasons = $this->reasonsFor($this->approver, $id);
        self::assertCount(6, $reasons);
        self::assertSame('Falta un apartado', $reasons[0], 'whoever approves it gets them too');

        $this->persist(new RejectionReason($this->centreNow(), 'Falta el sello del centro', 0));
        self::assertSame(['Falta el sello del centro'], $this->reasonsFor($this->approver, $id));
    }

    /** @return list<string> the reasons offered to $person when they open the rejection of the document's last revision */
    private function reasonsFor(Teacher $person, string $id): array
    {
        $this->loginAs($this->now($person), $this->centreNow());
        $component = $this->createLiveComponent('ReviewQueueComponent', ['centre' => $this->centreNow()], $this->client);
        $component->call('startReject', ['id' => $this->revision($id)->getId()->toRfc4122()]);
        $instance = $component->component();
        self::assertInstanceOf(ReviewQueueComponent::class, $instance);
        self::assertStringContainsString($instance->getReasons()[0], (string) $component->render());

        return $instance->getReasons();
    }

    public function testOnlyThePersonAskedMayConfirm(): void
    {
        $id = $this->send($this->checking);
        foreach ([$this->author, $this->other, $this->approver, $this->quality] as $person) {
            foreach (['confirmCheck', 'approve', 'startReject'] as $action) {
                try {
                    $this->queueAction($person, $action, $id);
                    self::fail($person->getUsername() . ' should not be able to ' . $action);
                } catch (NotFoundHttpException) {
                    self::assertTrue($this->revision($id)->isPendingReview());
                }
            }
        }
    }

    public function testThePersonIsChangedOrTakenAwayByWhoeverManagesTheDocument(): void
    {
        $id  = $this->send($this->checking);
        $url = "/arbol-documental/redactar/{$id}/revisor";
        foreach ([$this->other, $this->approver, $this->checker] as $person) {
            $this->loginAs($this->now($person), $this->centreNow());
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $person->getUsername());
        }

        $this->loginAs($this->now($this->author), $this->centreNow());
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Redacción', $this->client->getCrawler()->filter('#checker')->html(), 'only whoever sent it holds that one');
        $this->client->request('POST', $url, ['_token' => $this->csrfToken('write_checker_' . $id), 'checker' => $this->writers->getId()->toRfc4122()]);
        self::assertSame('Revisión', $this->check($id)?->getProfileName());
        $this->client->request('POST', $url, ['_token' => $this->csrfToken('write_checker_' . $id), 'checker' => $this->others->getId()->toRfc4122()]);
        self::assertSame('Otra revisión', $this->check($id)?->getProfileName());
        self::assertSame([], $this->queueOf($this->checker));
        self::assertSame([$id], $this->queueOf($this->other));

        $this->loginAs($this->now($this->quality), $this->centreNow());
        $this->client->request('GET', $url);
        $this->client->request('POST', $url, ['_token' => $this->csrfToken('write_checker_' . $id), 'checker' => 'none']);
        self::assertNull($this->check($id));
        self::assertTrue($this->revision($id)->isPendingReview());
        self::assertSame([$id], $this->queueOf($this->approver));
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(404, 'nothing left to change');
    }

    public function testTheOneAskedDoesNotTakeThemselvesAwayForSharingTheProfile(): void
    {
        $this->persist(new SpecificProfileAssignment($this->writers, null, $this->checker));
        $id = $this->send($this->checking);
        $this->document($id)->setUploadProfile($this->em->getReference(SpecificProfile::class, $this->writers->getId()), null);
        $this->em->flush();
        self::assertTrue($this->service(DocumentTreeAccessChecker::class)->canManageDocumentAsUploader($this->now($this->checker), $this->document($id)));

        $this->loginAs($this->now($this->checker), $this->centreNow());
        $this->client->request('GET', "/arbol-documental/redactar/{$id}/revisor");
        self::assertResponseStatusCodeSame(404);
    }

    public function testNoFileIsUploadedOverAVersionStillToBeChecked(): void
    {
        $id       = $this->send($this->checking);
        $folderId = $this->folder->getId()->toRfc4122();
        $path     = (string) tempnam(sys_get_temp_dir(), 'written_test_');
        file_put_contents($path, 'otra');
        $this->loginAs($this->now($this->quality), $this->centreNow());
        $this->client->request('GET', '/revisiones');
        $this->client->request('POST', "/arbol-documental/carpetas/{$folderId}/documentos/{$id}/revisiones", ['_token' => $this->csrfToken('folder_document_revision_' . $id)], ['file' => new UploadedFile($path, 'otra.txt', null, null, true)]);
        self::assertResponseRedirects();
        self::assertCount(1, $this->document($id)->getRevisions());
        $this->client->followRedirect();
        self::assertStringContainsString('esperando a que alguien la revise', (string) $this->client->getResponse()->getContent());
    }

    public function testOnlySomebodyWhoCanSeeTheFolderCanBeAsked(): void
    {
        $restricted = (new SpecificProfile())->setEducationalCentre($this->centre)->setName('Con acceso');
        $this->folder->addVisibilityProfile($restricted);
        $inactive = (new Teacher(new PersonName('Nombre', 'Inactiva')))->setUsername('inactiva')->setActive(false);
        $year     = $this->centre->getActiveAcademicYear();
        self::assertNotNull($year);
        $inactive->addAcademicYear($year);
        $this->persist($restricted, $inactive, new SpecificProfileAssignment($restricted, null, $this->author), new SpecificProfileAssignment($restricted, null, $this->checker), new SpecificProfileAssignment($restricted, null, $inactive));
        $this->em->clear();

        self::assertSame(['Con acceso', 'Revisión'], $this->offered(), 'not the one whose only person cannot see the folder');

        // Somebody else's id typed by hand is refused, and nothing is sent.
        $id = $this->write();
        $this->publish($id, $this->others->getId()->toRfc4122());
        self::assertTrue($this->document($id)->getRevisions()->isEmpty());
    }

    public function testEachPersonIsToldWhenItIsTheirTurn(): void
    {
        $this->persist(
            (new SettingDefinition())->setKey('notifications.pending_review_notification_mode')->setType(SettingType::Choice)->setDefaultValue('individual')->setChoices('disabled,individual,daily_digest')->setTeacherScope(true),
            (new SettingDefinition())->setKey('notifications.document_rejected_notification_mode')->setType(SettingType::Choice)->setDefaultValue('individual')->setChoices('disabled,individual,daily_digest')->setTeacherScope(true),
            (new SettingDefinition())->setKey('notifications.email_notifications_enabled')->setType(SettingType::Boolean)->setDefaultValue('true')->setTeacherScope(true),
            (new SettingDefinition())->setKey('notifications.email_log_enabled')->setType(SettingType::Boolean)->setDefaultValue('true')->setCentreScope(true),
        );

        $id = $this->send($this->checking);
        self::assertSame(['Nombre Revisora'], $this->toldToReview());
        $this->queueAction($this->checker, 'confirmCheck', $id);
        self::assertSame(['Nombre Revisora', 'Nombre Aprobadora'], $this->toldToReview());
    }

    /** The PDF is made again on the way: the chain has to seal the one that stays, or it would report a change nobody made. */
    public function testTheIntegrityChainSealsTheFinalPdf(): void
    {
        $this->persist((new SettingDefinition())->setKey(RevisionIntegrity::SETTING)->setType(SettingType::Boolean)->setDefaultValue('true')->setGlobalScope(true)->setCentreScope(true));
        $approved = $this->send($this->checking);
        $this->queueAction($this->checker, 'confirmCheck', $approved);
        $this->decide($approved, $this->approver, 'aprobar');
        $this->withoutApproval();
        $confirmed = $this->send($this->checking);
        $this->queueAction($this->checker, 'confirmCheck', $confirmed);

        self::assertTrue($this->revision($confirmed)->isApproved());
        $report = $this->service(RevisionIntegrity::class)->verify($this->centreNow());
        self::assertSame(2, $report->links);
        self::assertTrue($report->isIntact());
    }

    public function testTheTreeSaysWhoItIsWaitingFor(): void
    {
        $id = $this->send($this->checking);
        $this->loginAs($this->now($this->quality), $this->centreNow());
        $this->client->request('GET', '/arbol-documental', ['section' => $this->folder->getDocumentSection()->getId()->toRfc4122(), 'folder' => $this->folder->getId()->toRfc4122(), 'document' => $id]);
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Antes tiene que revisarlo alguien con el perfil «Revisión».', $html);
        self::assertStringContainsString("/arbol-documental/redactar/{$id}/revisor", $html);
        self::assertStringNotContainsString('/aprobar"', $html);
    }

    /** @return list<string> what the picker offers to the author for the folder */
    private function offered(): array
    {
        $this->em->clear();

        return array_map(static fn (ProfileAssignmentRow $r): string => $r->displayName, $this->service(RevisionCheckers::class)->offered($this->folderNow(), $this->now($this->author)));
    }

    /** The whole profile, an intermediate element of its list, and a leaf: each reaches who holds a leaf under it. */
    public function testTheProfileIsChosenAsInTheFoldersPermissions(): void
    {
        $this->persist(
            new SpecificProfileAssignment($this->tutors, $this->first, $this->checker),
            new SpecificProfileAssignment($this->tutors, $this->second, $this->other),
            new SpecificProfileAssignment($this->tutors, $this->bach, $this->approver),
        );
        self::assertSame(['Aprobación', 'Otra revisión', 'Revisión', 'Tutoría (todos)', 'Tutoría ESO (todos)', 'Tutoría 1º ESO', 'Tutoría 2º ESO', 'Tutoría Bachillerato'], $this->offered());

        foreach ([[null, ['revisora', 'otra', 'aprobadora']], [$this->eso, ['revisora', 'otra']], [$this->first, ['revisora']]] as [$item, $expected]) {
            $id = $this->send($this->tutors, $item);
            foreach ([$this->checker, $this->other, $this->approver] as $person) {
                self::assertSame(\in_array($person->getUsername(), $expected, true), \in_array($id, $this->queueOf($person), true), $person->getUsername() . ' ' . $item?->getName());
            }
            $people = array_map(static fn (Teacher $t): string => $t->getUsername(), $this->service(RevisionCheckers::class)->people($this->check($id) ?? self::fail('No check.')));
            self::assertEqualsCanonicalizing($expected, $people);
        }
    }

    public function testTheFirstOfTheProfileToAnswerSettlesItAndTheRestAreToldSo(): void
    {
        $this->persist(new SpecificProfileAssignment($this->checking, null, $this->other));
        $id         = $this->send($this->checking);
        $revisionId = $this->revision($id)->getId()->toRfc4122();
        self::assertSame([$id], $this->queueOf($this->checker));
        self::assertSame([$id], $this->queueOf($this->other));

        $this->loginAs($this->now($this->other), $this->centreNow());
        $late = $this->createLiveComponent('ReviewQueueComponent', ['centre' => $this->centreNow()], $this->client);
        $late->call('startReject', ['id' => $revisionId])->set('rejectReason', 'No me convence');
        $this->service(RevisionCheckService::class)->confirm($this->check($id) ?? self::fail('No check.'), $this->now($this->checker));

        self::assertSame([], $this->queueOf($this->other));
        $late->call('confirmReject');
        $late->call('confirmCheck', ['id' => $revisionId]);
        $check = $this->check($id);
        self::assertSame('revisora', $check?->getCheckedBy()?->getUsername());
        self::assertNotNull($check->getConfirmedAt());
        self::assertTrue($this->revision($id)->isPendingReview(), 'the late answer changes nothing');
        self::assertStringContainsString('Revisa Nombre Revisora (', $this->pdfOf($id), 'the person, not the profile');
    }

    /** Both read it as open: only the database can tell who came first. */
    public function testTwoAnswersAtOnceDoNotStepOnEachOther(): void
    {
        $this->persist(new SpecificProfileAssignment($this->checking, null, $this->other));
        $id      = $this->send($this->checking);
        $check   = $this->check($id) ?? self::fail('No check.');
        $service = $this->service(RevisionCheckService::class);
        $row     = array_find($this->service(RevisionCheckers::class)->offered($check->getRevision()->getDocument()->getFolder(), $check->getRevision()->getUploadedBy()), static fn (ProfileAssignmentRow $r): bool => $r->displayName === 'Otra revisión');
        self::assertNotNull($row);
        // Somebody else's answer, in another request: this one still has it as open.
        self::assertTrue($this->service(DocumentRevisionCheckRepository::class)->claim($check, $this->now($this->checker)));
        $late = $this->now($this->other);
        $asked = $this->em->getConnection()->executeStatement('UPDATE document_revision_check SET checked_by_id = NULL, profile_id = (SELECT id FROM specific_profile WHERE name = ?)', ['Otra revisión']);
        self::assertSame(1, $asked);
        self::assertFalse($this->service(DocumentRevisionCheckRepository::class)->claim($check, $late), 'another profile is asked now');
        $this->em->getConnection()->executeStatement('UPDATE document_revision_check SET checked_by_id = (SELECT id FROM teacher WHERE username = ?), profile_id = (SELECT id FROM specific_profile WHERE name = ?)', ['revisora', 'Revisión']);
        foreach ([
            static fn () => $service->confirm($check, $late),
            static fn () => $service->sendBack($check, $late, 'No'),
            static fn () => $service->change($check, $row),
            static fn () => $service->change($check, null),
        ] as $answer) {
            try {
                $answer();
                self::fail('The second one must not count.');
            } catch (WritingException $e) {
                self::assertSame('check_settled', $e->reason);
            }
        }
        self::assertSame('revisora', $this->check($id)?->getCheckedBy()?->getUsername());
        self::assertSame('Revisión', $this->check($id)?->getProfileName());
        self::assertTrue($this->revision($id)->isPendingReview());
    }

    public function testWhoeverSentItDoesNotCheckItEvenHoldingTheProfile(): void
    {
        $this->persist(new SpecificProfileAssignment($this->checking, null, $this->author));
        $id = $this->send($this->checking);
        self::assertSame([], $this->queueOf($this->author));
        $this->expectException(NotFoundHttpException::class);
        $this->queueAction($this->author, 'confirmCheck', $id);
    }

    public function testWhoHoldsTheProfileIsReadEachTimeAndSaidWhenNobodyDoes(): void
    {
        $id = $this->send($this->checking);
        foreach ($this->em->getRepository(SpecificProfileAssignment::class)->findBy(['specificProfile' => $this->checking->getId()]) as $assignment) {
            $this->em->remove($assignment);
        }
        $this->em->flush();
        self::assertSame([], $this->queueOf($this->checker));
        self::assertSame(RevisionCheckers::NOBODY, $this->service(RevisionCheckers::class)->stateOf($this->check($id) ?? self::fail('No check.')));
        self::assertStringContainsString('Ahora nadie puede revisarlo: ninguna otra persona del curso con el perfil «Revisión» ve esta carpeta.', $this->treeOf($id));
        self::assertNotContains('Revisión', $this->offered());

        // Saving without choosing is not «Nadie»: it would go on without anybody having looked at it.
        $url = "/arbol-documental/redactar/{$id}/revisor";
        $this->loginAs($this->now($this->author), $this->centreNow());
        $this->client->request('GET', $url);
        self::assertSame('', $this->client->getCrawler()->filter('#checker option[selected]')->attr('value'));
        foreach ([[], ['checker' => '']] as $nothing) {
            $this->client->request('POST', $url, ['_token' => $this->csrfToken('write_checker_' . $id)] + $nothing);
            self::assertTrue($this->check($id)?->isOpen());
        }

        $this->em->persist(new SpecificProfileAssignment($this->em->getReference(SpecificProfile::class, $this->checking->getId()), null, $this->now($this->other)));
        $this->em->flush();
        self::assertSame([$id], $this->queueOf($this->other), 'whoever holds it now');
    }

    public function testAProfileOrElementThatHasSomethingToCheckIsNotDeleted(): void
    {
        $this->persist(new SpecificProfileAssignment($this->tutors, $this->first, $this->checker));
        $id       = $this->send($this->tutors, $this->eso);
        $blockers = $this->service(DeletionBlockers::class);
        $profile  = $this->check($id)?->getProfile() ?? self::fail('No profile.');
        self::assertContains(['checks', 'Evaluación'], array_map(static fn (array $b): array => [$b['group'], $b['label']], $blockers->ofProfile($profile)));
        self::assertContains(['checks', 'Evaluación'], array_map(static fn (array $b): array => [$b['group'], $b['label']], $blockers->ofListItems($this->centreNow(), [$this->eso->getId()->toRfc4122()])));
        self::assertArrayHasKey($this->eso->getId()->toRfc4122(), $this->service(ListItemUsage::class)->blocking($this->centreNow()));

        $this->queueAction($this->checker, 'confirmCheck', $id);
        self::assertNotContains('checks', array_column($blockers->ofProfile($this->check($id)?->getProfile() ?? self::fail('No profile.')), 'group'), 'answered, it holds nothing');
    }

    /** It can only happen with the document in the trash: once back, it must not become the whole profile's, nor be anybody's to approve. */
    public function testWithoutItsProfileOrElementItWaitsForAnotherToBeChosen(): void
    {
        $this->persist(new SpecificProfileAssignment($this->tutors, $this->second, $this->other));
        $id = $this->send($this->tutors, $this->second);
        $this->em->getConnection()->executeStatement('UPDATE document_revision_check SET list_item_id = NULL');
        self::assertTrue($this->check($id)?->isLost());
        self::assertSame([], $this->queueOf($this->other));
        self::assertStringContainsString('el perfil elegido ya no existe', $this->treeOf($id));
        $this->decide($id, $this->approver, 'aprobar');
        self::assertTrue($this->revision($id)->isPendingReview());

        $url = "/arbol-documental/redactar/{$id}/revisor";
        $this->loginAs($this->now($this->author), $this->centreNow());
        $this->client->request('GET', $url);
        $this->client->request('POST', $url, ['_token' => $this->csrfToken('write_checker_' . $id), 'checker' => $this->checking->getId()->toRfc4122()]);
        self::assertSame([$id], $this->queueOf($this->checker));
    }

    public function testTheNextVersionProposesTheSameProfile(): void
    {
        $id = $this->send($this->checking);
        $this->queueAction($this->checker, 'confirmCheck', $id);
        $this->decide($id, $this->approver, 'aprobar');
        $this->loginAs($this->now($this->author), $this->centreNow());
        $this->client->request('GET', '/arbol-documental');
        $this->client->request('POST', "/arbol-documental/redactar/{$id}/editar", ['_token' => $this->csrfToken('write_edit_' . $id)]);
        $this->client->request('GET', "/arbol-documental/redactar/{$id}");
        self::assertSame($this->checking->getId()->toRfc4122(), $this->client->getCrawler()->filter('#publish-checker option[selected]')->attr('value'));

        // With nobody left to do it, it says so instead of going on as «Nadie».
        $this->em->getConnection()->executeStatement('DELETE FROM specific_profile_assignment WHERE specific_profile_id = (SELECT id FROM specific_profile WHERE name = ?)', ['Revisión']);
        $this->client->request('GET', "/arbol-documental/redactar/{$id}");
        self::assertSame('', $this->client->getCrawler()->filter('#publish-checker option[selected]')->attr('value'));
        self::assertStringContainsString('no tiene ahora a nadie que pueda hacerlo', (string) $this->client->getResponse()->getContent());
    }

    public function testWhoSentItDoesNotChangeWhileItWaits(): void
    {
        $id = $this->send($this->checking);
        $this->loginAs($this->now($this->quality), $this->centreNow());
        $folderId  = $this->folder->getId()->toRfc4122();
        $component = $this->createLiveComponent('SectionBrowserComponent', ['centre' => $this->centreNow(), 'initialSectionId' => $this->folder->getDocumentSection()->getId()->toRfc4122()], $this->client);
        $component->call('startEditRevision', ['folderId' => $folderId, 'id' => $id, 'revisionId' => $this->revision($id)->getId()->toRfc4122()]);
        $component->set('editUploadedById', $this->now($this->other)->getId()->toRfc4122())->call('saveEditRevision', ['folderId' => $folderId, 'id' => $id]);
        $instance = $component->component();
        self::assertInstanceOf(SectionBrowserComponent::class, $instance);
        self::assertSame(['editRevision' => 'No se puede cambiar quién la subió mientras espera a que alguien la revise.'], $instance->errors);
        self::assertSame('autora', $this->revision($id)->getUploadedBy()->getUsername());
    }

    /** The queue left open while the document goes to the trash: «not found», as anything else that is gone. */
    public function testADocumentInTheTrashIsNotAnsweredFromAnOldQueue(): void
    {
        $id         = $this->send($this->checking);
        $revisionId = $this->revision($id)->getId()->toRfc4122();
        $this->loginAs($this->now($this->checker), $this->centreNow());
        $component = $this->createLiveComponent('ReviewQueueComponent', ['centre' => $this->centreNow()], $this->client);
        $component->render();
        $this->service(\App\Service\TrashService::class)->trashDocument($this->document($id), $this->now($this->quality));
        $this->em->clear();
        $this->expectException(NotFoundHttpException::class);
        $component->call('confirmCheck', ['id' => $revisionId]);
    }

    private function treeOf(string $id): string
    {
        $this->loginAs($this->now($this->quality), $this->centreNow());
        $this->client->request('GET', '/arbol-documental', ['section' => $this->folder->getDocumentSection()->getId()->toRfc4122(), 'folder' => $this->folder->getId()->toRfc4122(), 'document' => $id]);

        return (string) $this->client->getResponse()->getContent();
    }

    /** @return list<string> who was e-mailed that something waits for them, in order */
    private function toldToReview(): array
    {
        $entries = array_filter($this->service(EmailNotificationLogRepository::class)->findAll(), static fn ($e): bool => $e->getEventKey() === 'pending_review_reminder');

        return array_values(array_map(static fn ($e): string => $e->getRecipientName(), $entries));
    }

    private function withoutApproval(): void
    {
        $folder = $this->folderNow();
        foreach ($folder->getReviewProfiles()->toArray() as $restriction) {
            $folder->getReviewProfiles()->removeElement($restriction);
            $this->em->remove($restriction);
        }
        $this->em->flush();
    }

    /** A document written by the author, not sent yet. */
    private function write(): string
    {
        $this->loginAs($this->now($this->author), $this->centreNow());
        $folderId = $this->folder->getId()->toRfc4122();
        $this->client->request('POST', "/arbol-documental/carpetas/{$folderId}/redactar", ['_token' => $this->csrfToken('write_new_' . $folderId), 'name' => 'Evaluación']);
        $id = basename((string) $this->client->getResponse()->headers->get('Location'));
        $this->client->request('POST', "/arbol-documental/redactar/{$id}/borrador", [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken('write_' . $id)], (string) json_encode(['version' => 1, 'content' => '<h2>Objeto</h2><p>Texto</p>']));
        self::assertResponseIsSuccessful();

        return $id;
    }

    private function publish(string $id, string $checker): void
    {
        $this->client->request('POST', "/arbol-documental/redactar/{$id}/publicar", ['_token' => $this->csrfToken('write_publish_' . $id), 'draftVersion' => 2, 'checker' => $checker]);
        self::assertResponseRedirects();
    }

    private function send(SpecificProfile $profile, ?ListItem $item = null): string
    {
        $id = $this->write();
        $this->publish($id, ProfileAssignmentRow::keyFor($profile, $item));
        self::assertNotNull($this->check($id));

        return $id;
    }

    private function decide(string $id, Teacher $person, string $decision): void
    {
        $folderId   = $this->folder->getId()->toRfc4122();
        $revisionId = $this->revision($id)->getId()->toRfc4122();
        $this->loginAs($this->now($person), $this->centreNow());
        $this->client->request('GET', '/revisiones');
        $this->client->request('POST', "/arbol-documental/carpetas/{$folderId}/documentos/{$id}/revisiones/{$revisionId}/{$decision}", ['_token' => $this->csrfToken('folder_document_revision_review_' . $revisionId)]);
        self::assertResponseRedirects();
    }

    private function queueAction(Teacher $person, string $action, string $id): void
    {
        $revisionId = $this->revision($id)->getId()->toRfc4122();
        $this->loginAs($this->now($person), $this->centreNow());
        $this->createLiveComponent('ReviewQueueComponent', ['centre' => $this->centreNow()], $this->client)->call($action, ['id' => $revisionId]);
    }

    /** @return list<string> ids of the documents waiting for $teacher */
    private function queueOf(Teacher $teacher): array
    {
        $this->em->clear();

        return array_map(
            static fn (DocumentRevision $r): string => $r->getDocument()->getId()->toRfc4122(),
            $this->service(PendingReviewFinder::class)->forTeacher($this->now($teacher), $this->centreNow()),
        );
    }

    private function pdfOf(string $id): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'written_pdf_');
        file_put_contents($path, $this->revision($id)->getFile()->getContent());

        return (string) preg_replace('/\s+/', ' ', (new PdfExtractor())->extract($path, 100000));
    }

    private function check(string $id): ?DocumentRevisionCheck
    {
        return $this->service(DocumentRevisionCheckRepository::class)->findByRevision($this->revision($id));
    }

    /** The only revision of the document, as it is now in the database. */
    private function revision(string $id): DocumentRevision
    {
        $revision = $this->document($id)->getRevisions()->first();
        self::assertInstanceOf(DocumentRevision::class, $revision);

        return $revision;
    }

    private function document(string $id): Document
    {
        $this->em->clear();

        return $this->service(DocumentRepository::class)->findById($id) ?? self::fail('The document is gone.');
    }

    private function now(Teacher $teacher): Teacher
    {
        return $this->service(TeacherRepository::class)->findOneBy(['username' => $teacher->getUsername()]) ?? self::fail('No such teacher.');
    }

    private function centreNow(): EducationalCentre
    {
        return $this->folderNow()->getEducationalCentre();
    }

    private function folderNow(): Folder
    {
        return $this->service(FolderRepository::class)->findById($this->folder->getId()->toRfc4122()) ?? self::fail('The folder is gone.');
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
            $token = self::getContainer()->get('security.csrf.token_manager')->getToken($id)->getValue();
            $request->getSession()->save();

            return $token;
        } finally {
            $requestStack->pop();
        }
    }
}
