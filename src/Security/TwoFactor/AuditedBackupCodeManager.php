<?php

declare(strict_types=1);

namespace App\Security\TwoFactor;

use App\Entity\Teacher;
use App\Service\ActivityLogger;
use Scheb\TwoFactorBundle\Security\TwoFactor\Backup\BackupCodeManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * The recovery codes as the bundle handles them, plus a line in the activity log each time one is spent: someone who had to use one
 * may have lost the phone — or someone else may have the codes —, and the log should say when.
 */
#[AsDecorator('scheb_two_factor.default_backup_code_manager')]
final class AuditedBackupCodeManager implements BackupCodeManagerInterface
{
    public function __construct(
        #[AutowireDecorated]
        private readonly BackupCodeManagerInterface $inner,
        private readonly ActivityLogger $activityLogger,
    ) {}

    public function isBackupCode(object $user, string $code): bool
    {
        return $this->inner->isBackupCode($user, $code);
    }

    public function invalidateBackupCode(object $user, string $code): void
    {
        $this->inner->invalidateBackupCode($user, $code);
        if ($user instanceof Teacher) {
            $this->activityLogger->record('two_factor.backup_code_used', ['left' => $user->countBackupCodes()]);
        }
    }
}
