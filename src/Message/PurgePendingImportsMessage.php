<?php

declare(strict_types=1);

namespace App\Message;

/** Deletes the unconfirmed import files that have expired ({@see \App\Service\PendingImportStore}). */
final class PurgePendingImportsMessage {}
