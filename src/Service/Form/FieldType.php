<?php

declare(strict_types=1);

namespace App\Service\Form;

/**
 * The type of a field or column of a form model (`fieldType` in the definition, see FormDefinition). The definition stays JSON with
 * the plain value; this is how the code reads and compares it.
 *
 * `calculated` (from a formula) and `relation` (picks rows of another table; table columns only) are not typed in as such. `scale` is
 * a rating from 1 to `points` (a whole number), with optional words for both ends (`lowLabel`, `highLabel`): a survey answer.
 * `attachment` holds files (up to `maxFiles`; `printPages` puts the pages of attached PDFs at the end of the delivered PDF): blocks
 * only, never a table cell. Its value is a list of `{id, name, size, mime}` of FormAttachment rows of the same submission.
 */
enum FieldType: string
{
    case Short       = 'short';
    case Long        = 'long';
    case Number      = 'number';
    case Date        = 'date';
    case Time        = 'time';
    case Bool        = 'bool';
    case Choice      = 'choice';
    case MultiChoice = 'multichoice';
    case Calculated  = 'calculated';
    case Relation    = 'relation';
    case Scale       = 'scale';
    case Attachment  = 'attachment';

    /**
     * The type of a field or column of the definition; null when it has none, or one this version does not know.
     *
     * @param array<array-key, mixed> $spec
     */
    public static function of(array $spec): ?self
    {
        $type = $spec['fieldType'] ?? null;

        return is_string($type) ? self::tryFrom($type) : null;
    }

    /** Whether its value is a number (formulas, totals at the foot, the summary of a row, indicators that average). */
    public function isNumeric(): bool
    {
        return in_array($this, [self::Number, self::Calculated, self::Scale], true);
    }

    /** Whether a column that reads a delivery can show it as such (any other type arrives as text, see FormDeliveredRows::value()). */
    public function isDelivered(): bool
    {
        return in_array($this, [self::Number, self::Short, self::Long, self::Date, self::Time, self::Bool], true);
    }
}
