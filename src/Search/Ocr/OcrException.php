<?php

declare(strict_types=1);

namespace App\Search\Ocr;

use App\Exception\TranslatableException;

/**
 * One page or file could not be recognised (damaged, a tool timed out): the caller records it and goes on. The reason is a
 * translation (keys «system.ocr.reason.*», domain `admin`): see TranslatableException.
 */
class OcrException extends TranslatableException {}
