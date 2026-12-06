<?php

declare(strict_types=1);

namespace App\Search\Extractor;

use App\Exception\TranslatableException;

/**
 * A file could not be read for the text index. The reason is short, for the administrator, and a translation (keys
 * «system.search_index.reason.*», domain `admin`): see TranslatableException.
 */
final class ExtractionException extends TranslatableException {}
