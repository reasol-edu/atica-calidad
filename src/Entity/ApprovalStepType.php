<?php

declare(strict_types=1);

namespace App\Entity;

/** What a step of an approval circuit says: the content is right, or it may come into force. The last step of a circuit always approves. */
enum ApprovalStepType: string
{
    case Review  = 'review';
    case Approve = 'approve';
}
