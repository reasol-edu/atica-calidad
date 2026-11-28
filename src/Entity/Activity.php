<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ActivityRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * A task teachers must complete, grouped under an ActivityCategory. When linked to a Folder (a
 * one-to-one, optional link), submissions are literally the Documents/DocumentRevisions of that
 * folder — the activity's own permissions are exactly the folder's (FolderVoter/
 * DocumentTreeAccessChecker), not a separate permission model. Without a folder, an activity is
 * just a reminder with a deadline and manual completion (see setAutoComplete()) — by default it
 * applies to every teacher of the centre, but can instead be restricted to one or more
 * profiles/subprofiles ($general = false, see $profileRestrictions).
 */
#[ORM\Entity(repositoryClass: ActivityRepository::class)]
class Activity implements Trashable
{
    use TrashableTrait {
        moveToTrash as private markTrashed;
        restoreFromTrash as private unmarkTrashed;
    }

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'activities')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ActivityCategory $category;

    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    /**
     * Overrides the activity's own title as the prefix a submission's downloaded filename leads
     * with — see FolderController::downloadNameParts(). Null (the default) means "use the title".
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $submissionPrefix = null;

    /**
     * Only with a catalogue element selected: how a submission (the document) is named after the leaf it is for. True (what it always
     * did): the whole path under the selected element, «Ciencias › Física». False: just the leaf's own name, «Física» — which needs
     * the leaves of the element to have different names (see ActivitySubmissionSlotBuilder::submissionName()).
     */
    #[ORM\Column(options: ['default' => true])]
    private bool $submissionNameFullPath = true;

    /**
     * Only with a catalogue element selected and a shared (not individual) delivery: the teachers associated with each element
     * (ListItem::getEffectiveTeachers()) also fill in and deliver it, and it is theirs to do (see SlotResponsibility). False: the
     * teachers associated with the elements change nothing in this activity.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $teachersDeliver = false;

    /** Deadline is a day/month pair, not a date — it repeats every academic year, with no year of its own. */
    #[ORM\Column]
    private int $startDay;

    #[ORM\Column]
    private int $startMonth;

    #[ORM\Column]
    private int $endDay;

    #[ORM\Column]
    private int $endMonth;

    /** One-to-one: a folder can back at most one activity. Submissions are that folder's documents. */
    #[ORM\OneToOne(inversedBy: 'activity')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL', unique: true)]
    private ?Folder $folder = null;

    /** Optional root whose leaf descendants (each owed by the submission rows its profile
     *  associations point at, see ListItem::getEffectiveAssociations()) name each submission. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ListItem $listItem = null;

    /**
     * Per-leaf deadline overrides of $listItem's leaf descendants — a leaf with no row here uses
     * the activity's own $startDay/$startMonth/$endDay/$endMonth instead. See
     * ActivityDeadlineChecker.
     *
     * @var Collection<int, ActivityListItemDeadline>
     */
    #[ORM\OneToMany(targetEntity: ActivityListItemDeadline::class, mappedBy: 'activity', cascade: ['persist'], orphanRemoval: true)]
    private Collection $listItemDeadlines;

    /**
     * Arbitrary tree documents the teacher should read alongside this activity — unrelated to
     * $folder's submissions.
     *
     * @var Collection<int, Document>
     */
    #[ORM\ManyToMany(targetEntity: Document::class)]
    #[ORM\JoinTable(name: 'activity_related_document')]
    private Collection $relatedDocuments;

    #[ORM\Column]
    private bool $required = true;

    #[ORM\Column]
    private bool $autoComplete = false;

    /**
     * Meaningful only for a manual (folder-less) activity: when false, it only applies to —
     * and only counts as pending for — teachers holding one of $profileRestrictions. Always true
     * for a folder-backed activity, whose ownership already comes from the folder's own upload
     * profiles (see ActivityCompletionChecker::isApplicableToTeacher()).
     */
    #[ORM\Column(options: ['default' => true])]
    private bool $general = true;

    /**
     * A hidden activity is invisible to everyone but whoever can edit activities (RESPONSIBILITIES),
     * and counts for nothing: not in anyone's pending list or the dashboard, nor in the calendar,
     * the reminders or the reports. Its folder, if any, is left as it is.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $hidden = false;

    /** @var Collection<int, ActivityProfile> */
    #[ORM\OneToMany(targetEntity: ActivityProfile::class, mappedBy: 'activity', cascade: ['persist'], orphanRemoval: true)]
    private Collection $profileRestrictions;

    /**
     * Meaningful only for a manual (folder-less) activity: a teacher holding one of these profiles
     * can see its completion stats and mark/unmark another teacher's completion, same as a
     * responsable de calidad/admin — see ActivityCompletionChecker::isResponsibleFor(). Always
     * empty for a folder-backed activity, whose management already comes from the folder's own
     * FolderResponsibleProfile rows.
     *
     * @var Collection<int, ActivityResponsibleProfile>
     */
    #[ORM\OneToMany(targetEntity: ActivityResponsibleProfile::class, mappedBy: 'activity', cascade: ['persist'], orphanRemoval: true)]
    private Collection $responsibleProfiles;

    /** When true, submissions and manual completion are refused before the yearly start date. */
    #[ORM\Column]
    private bool $startDateEnforced = false;

    /** When true, submissions and manual completion are refused after the yearly end date (plus any grace days). */
    #[ORM\Column]
    private bool $endDateEnforced = false;

    /**
     * Days after the end date during which submissions/completion are still allowed once
     * $endDateEnforced is on — recorded and shown as "late". 0 means no grace period.
     */
    #[ORM\Column]
    private int $endDateGraceDays = 0;

    #[ORM\Column(enumType: ActivitySubmissionScope::class)]
    private ActivitySubmissionScope $submissionScope = ActivitySubmissionScope::ByProfile;

    #[ORM\Column(length: 10, enumType: ActivitySubmissionMode::class, options: ['default' => 'file'])]
    private ActivitySubmissionMode $submissionMode = ActivitySubmissionMode::File;

    /** The model that is filled in when the mode is Form (null otherwise). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?FormModel $formModel = null;

    /** For an activity filled in online: create everybody's draft, pre-filled, when its period opens. */
    #[ORM\Column(options: ['default' => false])]
    private bool $formDraftsForAll = false;

    /** Another form activity whose delivered document pre-fills this one (by the internal name of the fields they share). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Activity $formPrefillSource = null;

    /**
     * For each table of deliveries of the model (by the table's key), the activity whose deliveries are its rows.
     *
     * @var Collection<int, ActivityDeliverySource>
     */
    #[ORM\OneToMany(targetEntity: ActivityDeliverySource::class, mappedBy: 'activity', cascade: ['persist'], orphanRemoval: true)]
    private Collection $deliverySources;

    /**
     * The lists the submissions are multiplied by («una entrega por materia y evaluación»), in the order their values go in the
     * submission's name. See ActivityDimension.
     *
     * @var Collection<int, ActivityDimension>
     */
    #[ORM\OneToMany(targetEntity: ActivityDimension::class, mappedBy: 'activity', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => \SortDirection::Ascending])]
    private Collection $dimensions;

    /**
     * With a list element: one submission per element (true, what there always was) or one per owner gathering all the elements it
     * owes (false: «Informática · 1ª» with every subject of Informática in the 1ª), always times the dimensions' combinations.
     */
    #[ORM\Column(options: ['default' => true])]
    private bool $splitByElement = true;

    /**
     * With dimensions and a model: a new draft starts with what was delivered in the previous value of the same submission (the 2ª
     * from the 1ª; of an element's own values, in the list's order: Final 1 from the 2ª), before anything else (FormPrefiller).
     */
    #[ORM\Column(options: ['default' => true])]
    private bool $formPrefillPrevious = true;

    #[ORM\Column]
    private int $position = 0;

    /**
     * While in the trash, the folder it was linked to: the link itself is dropped (a folder backs
     * one activity at most, and another one may take it meanwhile), and put back on restore if
     * the folder is still there and free — see TrashService::restoreActivity().
     */
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $trashedFolderId = null;

    public function __construct()
    {
        $this->relatedDocuments    = new ArrayCollection();
        $this->profileRestrictions = new ArrayCollection();
        $this->responsibleProfiles = new ArrayCollection();
        $this->listItemDeadlines   = new ArrayCollection();
        $this->deliverySources     = new ArrayCollection();
        $this->dimensions          = new ArrayCollection();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCategory(): ActivityCategory
    {
        return $this->category;
    }

    public function setCategory(ActivityCategory $category): static
    {
        $this->category = $category;

        return $this;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getSubmissionPrefix(): ?string
    {
        return $this->submissionPrefix;
    }

    public function setSubmissionPrefix(?string $submissionPrefix): static
    {
        $this->submissionPrefix = $submissionPrefix;

        return $this;
    }

    public function isSubmissionNameFullPath(): bool
    {
        return $this->submissionNameFullPath;
    }

    public function setSubmissionNameFullPath(bool $fullPath): static
    {
        $this->submissionNameFullPath = $fullPath;

        return $this;
    }

    public function isTeachersDeliver(): bool
    {
        return $this->teachersDeliver;
    }

    public function setTeachersDeliver(bool $teachersDeliver): static
    {
        $this->teachersDeliver = $teachersDeliver;

        return $this;
    }

    public function getStartDay(): int
    {
        return $this->startDay;
    }

    public function getStartMonth(): int
    {
        return $this->startMonth;
    }

    public function setStart(int $day, int $month): static
    {
        $this->startDay   = $day;
        $this->startMonth = $month;

        return $this;
    }

    public function getEndDay(): int
    {
        return $this->endDay;
    }

    public function getEndMonth(): int
    {
        return $this->endMonth;
    }

    public function setEnd(int $day, int $month): static
    {
        $this->endDay   = $day;
        $this->endMonth = $month;

        return $this;
    }

    public function getFolder(): ?Folder
    {
        return $this->folder;
    }

    /** Clearing the folder also turns off auto-complete — it's meaningless without documents to publish. */
    public function moveToTrash(\DateTimeImmutable $at, Teacher $by): void
    {
        $this->markTrashed($at, $by);
        if ($this->folder !== null) {
            // Unlinked by hand, not through setFolder(null), which would also switch
            // $autoComplete off for good.
            $this->trashedFolderId = $this->folder->getId();
            if ($this->folder->getActivity() === $this) {
                $this->folder->setActivity(null);
            }
            $this->folder = null;
        }
    }

    /** Back from the trash, relinked to $folder: its former folder when still free, or none. */
    public function restoreFromTrash(?Folder $folder = null): void
    {
        $this->unmarkTrashed();
        $this->trashedFolderId = null;
        if ($folder !== null) {
            $folder->setActivity($this);
            $this->folder = $folder;
        } else {
            $this->autoComplete = false;
        }
    }

    public function getTrashedFolderId(): ?Uuid
    {
        return $this->trashedFolderId;
    }

    public function setFolder(?Folder $folder): static
    {
        if ($folder !== null && $folder->getEducationalCentre() !== $this->category->getEducationalCentre()) {
            throw new \LogicException('An activity cannot be linked to a folder from another centre.');
        }

        // Keep the inverse side (Folder::$activity) in sync in memory too, so code running in the
        // same request — e.g. stamping a new submission's cycle in DocumentCreationService — sees
        // the link without a reload.
        if ($this->folder !== null && $this->folder !== $folder && $this->folder->getActivity() === $this) {
            $this->folder->setActivity(null);
        }
        $folder?->setActivity($this);

        $this->folder = $folder;
        if ($folder === null) {
            $this->autoComplete = false;
        }

        return $this;
    }

    public function requiresSubmissions(): bool
    {
        return $this->folder !== null;
    }

    public function isHidden(): bool
    {
        return $this->hidden;
    }

    public function setHidden(bool $hidden): static
    {
        $this->hidden = $hidden;

        return $this;
    }

    public function isGeneral(): bool
    {
        return $this->general;
    }

    public function setGeneral(bool $general): static
    {
        $this->general = $general;

        return $this;
    }

    /** @return Collection<int, ActivityProfile> */
    public function getProfileRestrictions(): Collection
    {
        return $this->profileRestrictions;
    }

    public function hasProfileRestriction(SpecificProfile $profile, ?ListItem $listItem): bool
    {
        return $this->profileRestrictions->exists(
            static fn (int $i, ActivityProfile $r): bool =>
                $r->getSpecificProfile() === $profile && $r->getListItem() === $listItem
        );
    }

    public function addProfileRestriction(SpecificProfile $profile, ?ListItem $listItem = null): static
    {
        if (!$this->hasProfileRestriction($profile, $listItem)) {
            $this->profileRestrictions->add(new ActivityProfile($this, $profile, $listItem));
        }

        return $this;
    }

    public function removeProfileRestriction(ActivityProfile $restriction): static
    {
        $this->profileRestrictions->removeElement($restriction);

        return $this;
    }

    /** Drops every restriction row — used when the activity becomes general or gains a folder. */
    public function clearProfileRestrictions(): static
    {
        foreach (iterator_to_array($this->profileRestrictions) as $restriction) {
            $this->removeProfileRestriction($restriction);
        }

        return $this;
    }

    /** @return Collection<int, ActivityResponsibleProfile> */
    public function getResponsibleProfiles(): Collection
    {
        return $this->responsibleProfiles;
    }

    public function hasResponsibleProfile(SpecificProfile $profile, ?ListItem $listItem): bool
    {
        return $this->responsibleProfiles->exists(
            static fn (int $i, ActivityResponsibleProfile $r): bool =>
                $r->getSpecificProfile() === $profile && $r->getListItem() === $listItem
        );
    }

    public function addResponsibleProfile(SpecificProfile $profile, ?ListItem $listItem = null): static
    {
        if (!$this->hasResponsibleProfile($profile, $listItem)) {
            $this->responsibleProfiles->add(new ActivityResponsibleProfile($this, $profile, $listItem));
        }

        return $this;
    }

    public function removeResponsibleProfile(ActivityResponsibleProfile $responsible): static
    {
        $this->responsibleProfiles->removeElement($responsible);

        return $this;
    }

    /** Drops every responsible-profile row — used when the activity gains a folder. */
    public function clearResponsibleProfiles(): static
    {
        foreach (iterator_to_array($this->responsibleProfiles) as $responsible) {
            $this->removeResponsibleProfile($responsible);
        }

        return $this;
    }

    public function getListItem(): ?ListItem
    {
        return $this->listItem;
    }

    public function setListItem(?ListItem $listItem): static
    {
        $this->listItem = $listItem;

        return $this;
    }

    /** @return Collection<int, ActivityListItemDeadline> */
    public function getListItemDeadlines(): Collection
    {
        return $this->listItemDeadlines;
    }

    public function getDeadlineOverride(ListItem $leaf): ?ActivityListItemDeadline
    {
        foreach ($this->listItemDeadlines as $override) {
            if ($override->getListItem() === $leaf) {
                return $override;
            }
        }

        return null;
    }

    /** Creates or updates $leaf's override. */
    public function setDeadlineOverride(ListItem $leaf, int $startDay, int $startMonth, int $endDay, int $endMonth): static
    {
        $existing = $this->getDeadlineOverride($leaf);
        if ($existing !== null) {
            $existing->setRange($startDay, $startMonth, $endDay, $endMonth);
        } else {
            $this->listItemDeadlines->add(new ActivityListItemDeadline($this, $leaf, $startDay, $startMonth, $endDay, $endMonth));
        }

        return $this;
    }

    public function removeDeadlineOverrideFor(ListItem $leaf): static
    {
        $existing = $this->getDeadlineOverride($leaf);
        if ($existing !== null) {
            $this->listItemDeadlines->removeElement($existing);
        }

        return $this;
    }

    /** Drops every override row — used when the activity loses its list item. */
    public function clearListItemDeadlines(): static
    {
        foreach (iterator_to_array($this->listItemDeadlines) as $override) {
            $this->listItemDeadlines->removeElement($override);
        }

        return $this;
    }

    /** @return Collection<int, Document> */
    public function getRelatedDocuments(): Collection
    {
        return $this->relatedDocuments;
    }

    public function addRelatedDocument(Document $document): static
    {
        if (!$this->relatedDocuments->contains($document)) {
            $this->relatedDocuments->add($document);
        }

        return $this;
    }

    public function removeRelatedDocument(Document $document): static
    {
        $this->relatedDocuments->removeElement($document);

        return $this;
    }

    public function isRequired(): bool
    {
        return $this->required;
    }

    public function setRequired(bool $required): static
    {
        $this->required = $required;

        return $this;
    }

    public function isAutoComplete(): bool
    {
        return $this->autoComplete;
    }

    /** Automatic completion needs documents to detect as published — never valid without a folder. */
    public function setAutoComplete(bool $autoComplete): static
    {
        if ($autoComplete && $this->folder === null) {
            throw new \LogicException('An activity without a folder can never be auto-completed.');
        }

        $this->autoComplete = $autoComplete;

        return $this;
    }

    public function isStartDateEnforced(): bool
    {
        return $this->startDateEnforced;
    }

    public function setStartDateEnforced(bool $startDateEnforced): static
    {
        $this->startDateEnforced = $startDateEnforced;

        return $this;
    }

    public function isEndDateEnforced(): bool
    {
        return $this->endDateEnforced;
    }

    public function setEndDateEnforced(bool $endDateEnforced): static
    {
        $this->endDateEnforced = $endDateEnforced;
        if (!$endDateEnforced) {
            $this->endDateGraceDays = 0;
        }

        return $this;
    }

    public function getEndDateGraceDays(): int
    {
        return $this->endDateGraceDays;
    }

    /** Grace days only mean something with the end date enforced; ignored (kept at 0) otherwise. */
    public function setEndDateGraceDays(int $endDateGraceDays): static
    {
        $this->endDateGraceDays = $this->endDateEnforced ? max(0, $endDateGraceDays) : 0;

        return $this;
    }

    public function getSubmissionScope(): ActivitySubmissionScope
    {
        return $this->submissionScope;
    }

    public function setSubmissionScope(ActivitySubmissionScope $submissionScope): static
    {
        $this->submissionScope = $submissionScope;

        return $this;
    }

    public function getSubmissionMode(): ActivitySubmissionMode
    {
        return $this->submissionMode;
    }

    public function isForm(): bool
    {
        return $this->submissionMode === ActivitySubmissionMode::Form && $this->formModel !== null;
    }

    public function isFormDraftsForAll(): bool
    {
        return $this->formDraftsForAll;
    }

    public function setFormDraftsForAll(bool $formDraftsForAll): static
    {
        $this->formDraftsForAll = $formDraftsForAll;

        return $this;
    }

    public function getFormPrefillSource(): ?Activity
    {
        return $this->formPrefillSource;
    }

    public function setFormPrefillSource(?Activity $source): static
    {
        $this->formPrefillSource = $source === null || $source === $this ? null : $source;

        return $this;
    }

    /**
     * The activity whose deliveries are the rows of the table $blockKey of the model, or null when none is chosen (or the one chosen
     * is in the trash: it counts as not chosen).
     */
    public function getDeliverySource(string $blockKey): ?Activity
    {
        return $this->getDeliverySources()[$blockKey] ?? null;
    }

    /** @return array<string, Activity> the activity chosen for each table, by the table's key (those in the trash left out) */
    public function getDeliverySources(): array
    {
        $out = [];
        foreach ($this->deliverySources as $row) {
            $source = $row->getSourceActivity();
            try {
                if (!$source->isTrashed()) {
                    $out[$row->getBlockKey()] = $source;
                }
            } catch (\Doctrine\ORM\EntityNotFoundException) {
                // The trash filter hides an activity in the trash from every query, the one loading this reference too.
            }
        }

        return $out;
    }

    /** Chooses (or, with null, forgets) the activity of a table of deliveries; the activity itself is never its own. */
    public function setDeliverySource(string $blockKey, ?Activity $source): static
    {
        if ($source === $this) {
            $source = null;
        }
        foreach ($this->deliverySources as $row) {
            if ($row->getBlockKey() === $blockKey) {
                if ($source === null) {
                    $this->deliverySources->removeElement($row);
                } else {
                    $row->setSourceActivity($source);
                }

                return $this;
            }
        }
        if ($source !== null) {
            $this->deliverySources->add(new ActivityDeliverySource($this, $blockKey, $source));
        }

        return $this;
    }

    /** @return list<ActivityDimension> the lists the submissions are multiplied by, in order */
    public function getDimensions(): array
    {
        $dimensions = array_values($this->dimensions->toArray());
        usort($dimensions, static fn (ActivityDimension $a, ActivityDimension $b): int => $a->getPosition() <=> $b->getPosition());

        return $dimensions;
    }

    public function hasDimensions(): bool
    {
        return !$this->dimensions->isEmpty();
    }

    /** The dimension whose values each have their own dates, if any. */
    public function getDatedDimension(): ?ActivityDimension
    {
        foreach ($this->dimensions as $dimension) {
            if ($dimension->isDated()) {
                return $dimension;
            }
        }

        return null;
    }

    /**
     * Replaces the dimensions with these lists, in this order; $datedIndex is the one with dates (null: none). A list already there
     * keeps its row (and nothing else changes for it).
     *
     * @param list<ListItem> $lists
     */
    public function setDimensions(array $lists, ?int $datedIndex = null): static
    {
        $byId = [];
        foreach ($this->dimensions as $dimension) {
            $byId[$dimension->getList()->identityKey()] = $dimension;
        }
        $kept = [];
        foreach ($lists as $position => $list) {
            $dimension = $byId[$list->identityKey()] ?? null;
            if ($dimension === null) {
                $dimension = new ActivityDimension($this, $list, $position);
                $this->dimensions->add($dimension);
            }
            $dimension->setPosition($position)->setDated($position === $datedIndex);
            $kept[spl_object_id($dimension)] = true;
        }
        foreach ($this->dimensions->toArray() as $dimension) {
            if (!isset($kept[spl_object_id($dimension)])) {
                $this->dimensions->removeElement($dimension);
            }
        }

        return $this;
    }

    public function isFormPrefillPrevious(): bool
    {
        return $this->formPrefillPrevious;
    }

    public function setFormPrefillPrevious(bool $formPrefillPrevious): static
    {
        $this->formPrefillPrevious = $formPrefillPrevious;

        return $this;
    }

    public function isSplitByElement(): bool
    {
        return $this->splitByElement;
    }

    public function setSplitByElement(bool $splitByElement): static
    {
        $this->splitByElement = $splitByElement;

        return $this;
    }

    public function getFormModel(): ?FormModel
    {
        return $this->formModel;
    }

    public function setFormModel(?FormModel $model): static
    {
        $this->formModel      = $model;
        $this->submissionMode = $model === null ? ActivitySubmissionMode::File : ActivitySubmissionMode::Form;

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): static
    {
        $this->position = $position;

        return $this;
    }
}
