<?php

declare(strict_types=1);

namespace App\Entity;

/** Which of the document-review events a queued DocumentReviewNotificationEvent represents. */
enum DocumentReviewNotificationKind: string
{
    case PendingReview = 'pending_review';
    /** As PendingReview: what the versions before 2.28.0 queued for the step of an approval chain. */
    case ApprovalStep  = 'approval_step';
    case Approved      = 'approved';
    case Rejected      = 'rejected';
}
