<?php

declare(strict_types=1);

namespace App\Entity;

/** Which of the document-review events a queued DocumentReviewNotificationEvent represents. */
enum DocumentReviewNotificationKind: string
{
    case PendingReview = 'pending_review';
    /** A step of an approval chain started waiting (FormStepNotifier): listed under «pending» for whoever holds the step's profile. */
    case ApprovalStep  = 'approval_step';
    case Approved      = 'approved';
    case Rejected      = 'rejected';
}
