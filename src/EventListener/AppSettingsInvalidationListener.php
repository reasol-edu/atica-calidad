<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\CentreSettingValue;
use App\Entity\GlobalSettingValue;
use App\Entity\SettingDefinition;
use App\Entity\TeacherSettingValue;
use App\Service\AppSettings;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * AppSettings keeps what it read for the rest of the request: a flush that adds, changes or removes a setting (a definition or a
 * value at any level) makes it read again, so whatever asks next — in the same request, or the same test — sees the setting as
 * saved. Before, it only mattered if something had read the settings before the change; now that every revision put in force asks
 * for one (the optional integrity chain), it always does.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class AppSettingsInvalidationListener
{
    private const array SETTING_CLASSES = [SettingDefinition::class, GlobalSettingValue::class, CentreSettingValue::class, TeacherSettingValue::class];

    private bool $changed = false;

    public function __construct(
        private readonly AppSettings $settings,
    ) {}

    public function onFlush(OnFlushEventArgs $args): void
    {
        $unit = $args->getObjectManager()->getUnitOfWork();
        foreach ([$unit->getScheduledEntityInsertions(), $unit->getScheduledEntityUpdates(), $unit->getScheduledEntityDeletions()] as $entities) {
            foreach ($entities as $entity) {
                if (in_array($entity::class, self::SETTING_CLASSES, true)) {
                    $this->changed = true;

                    return;
                }
            }
        }
    }

    public function postFlush(): void
    {
        if ($this->changed) {
            $this->changed = false;
            $this->settings->invalidate();
        }
    }
}
