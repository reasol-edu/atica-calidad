<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\IndicatorFormSourceRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Where a computed indicator takes its value from: a field (or table column) of the documents delivered in an activity filled in
 * online. The value of a period is an aggregation of that field over the latest approved delivery of each slot, optionally divided
 * by the sum of another field (a ratio, shown as a percentage), and optionally broken down by group. The documents may come from
 * several activities that use the same model (one per department, say): the main one and the extra ones are counted together.
 */
#[ORM\Entity(repositoryClass: IndicatorFormSourceRepository::class)]
class IndicatorFormSource
{
    public const string SUM = 'sum';
    public const string AVG = 'avg';
    public const string MIN = 'min';
    public const string MAX = 'max';
    public const string COUNT = 'count';
    public const string COUNT_IF = 'count_if';
    public const string PERCENT_IF = 'percent_if';

    /** @var list<string> */
    public const array AGGREGATIONS = [self::SUM, self::AVG, self::MIN, self::MAX, self::COUNT, self::COUNT_IF, self::PERCENT_IF];

    /** @var list<string> */
    public const array OPERATORS = ['eq', 'ne', 'gt', 'ge', 'lt', 'le'];

    /** No breakdown, one group per delivery slot (profile, list item, teacher), or the options of a choice field («field:KEY»). */
    public const string GROUP_NONE = '';
    public const string GROUP_SLOT = 'slot';

    /**
     * Which deliveries a period counts: those of the activity's cycle the period ends in (the default), or those approved within the
     * period's dates whatever their cycle — a delivery of September approved in October counts in October.
     */
    public const string PERIOD_CYCLE    = 'cycle';
    public const string PERIOD_APPROVAL = 'approval';

    /** @var list<string> */
    public const array PERIOD_MODES = [self::PERIOD_CYCLE, self::PERIOD_APPROVAL];

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
    private Indicator $indicator;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Activity $activity;

    /**
     * Other activities whose documents are counted together with the main one's. Always of the same model (the field is chosen by the
     * identity it has in that model): the controller only offers, and accepts, those.
     *
     * @var Collection<int, Activity>
     */
    #[ORM\ManyToMany(targetEntity: Activity::class)]
    #[ORM\JoinTable(name: 'indicator_form_source_activity')]
    private Collection $extraActivities;

    #[ORM\Column(length: 36)]
    private string $fieldKey;

    #[ORM\Column(length: 12)]
    private string $aggregation = self::SUM;

    /** For count_if / percent_if: the comparison with $conditionValue. */
    #[ORM\Column(length: 2, nullable: true)]
    private ?string $conditionOp = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $conditionValue = null;

    /** The field whose sum divides this one's (a ratio × 100), or null. */
    #[ORM\Column(length: 36, nullable: true)]
    private ?string $denominatorKey = null;

    #[ORM\Column(length: 60, options: ['default' => ''])]
    private string $groupBy = self::GROUP_NONE;

    #[ORM\Column(length: 12, options: ['default' => self::PERIOD_CYCLE])]
    private string $periodMode = self::PERIOD_CYCLE;

    public function __construct(Indicator $indicator, Activity $activity, string $fieldKey)
    {
        $this->indicator = $indicator;
        $this->activity  = $activity;
        $this->fieldKey  = $fieldKey;
        $this->extraActivities = new ArrayCollection();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getIndicator(): Indicator
    {
        return $this->indicator;
    }

    public function getActivity(): Activity
    {
        return $this->activity;
    }

    /** @return list<Activity> the activities the documents come from: the main one first, then the extra ones */
    public function getActivities(): array
    {
        return [$this->activity, ...$this->extraActivities->toArray()];
    }

    /** @return list<Activity> */
    public function getExtraActivities(): array
    {
        return array_values($this->extraActivities->toArray());
    }

    public function getFieldKey(): string
    {
        return $this->fieldKey;
    }

    public function getAggregation(): string
    {
        return $this->aggregation;
    }

    public function getConditionOp(): ?string
    {
        return $this->conditionOp;
    }

    public function getConditionValue(): ?string
    {
        return $this->conditionValue;
    }

    public function getDenominatorKey(): ?string
    {
        return $this->denominatorKey;
    }

    public function getGroupBy(): string
    {
        return $this->groupBy;
    }

    public function getPeriodMode(): string
    {
        return $this->periodMode;
    }

    /**
     * @param list<Activity> $extraActivities
     */
    public function configure(Activity $activity, string $fieldKey, string $aggregation, ?string $conditionOp, ?string $conditionValue, ?string $denominatorKey, string $groupBy, string $periodMode = self::PERIOD_CYCLE, array $extraActivities = []): static
    {
        $this->activity       = $activity;
        $this->fieldKey       = $fieldKey;
        $this->aggregation    = in_array($aggregation, self::AGGREGATIONS, true) ? $aggregation : self::SUM;
        $needsCondition       = in_array($this->aggregation, [self::COUNT_IF, self::PERCENT_IF], true);
        $this->conditionOp    = $needsCondition && in_array($conditionOp, self::OPERATORS, true) ? $conditionOp : ($needsCondition ? 'eq' : null);
        $this->conditionValue = $needsCondition ? mb_substr((string) $conditionValue, 0, 100) : null;
        $this->denominatorKey = $denominatorKey === '' ? null : $denominatorKey;
        $this->groupBy        = $groupBy;
        $this->periodMode     = in_array($periodMode, self::PERIOD_MODES, true) ? $periodMode : self::PERIOD_CYCLE;
        $this->extraActivities->clear();
        foreach ($extraActivities as $extra) {
            if (!$extra->getId()->equals($activity->getId()) && !$this->extraActivities->contains($extra)) {
                $this->extraActivities->add($extra);
            }
        }

        return $this;
    }
}
