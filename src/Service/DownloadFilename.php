<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * THE Content-Disposition of every download. Its name is often free text — a document's or an attachment's, a folder's, a report's
 * translated title — and HeaderUtils::makeDisposition() refuses two things outright, with an exception instead of a header: a name
 * with «/» or «\» (they become «_»), and a non-ASCII name without an ASCII fallback (one is always given here: the name with its
 * accents transliterated and anything else unsafe dropped, or $default when nothing is left).
 */
final class DownloadFilename
{
    /** @param HeaderUtils::DISPOSITION_* $type */
    public static function disposition(string $type, string $filename, string $default = 'descarga'): string
    {
        $safe = self::safe($filename);

        return HeaderUtils::makeDisposition($type, $safe === '' ? $default : $safe, self::asciiFallback($safe, $default));
    }

    /** The name without the path separators makeDisposition() rejects. */
    public static function safe(string $filename): string
    {
        return str_replace(['/', '\\'], '_', $filename);
    }

    /** The name in ASCII («Acta de evaluación.pdf» → «Acta de evaluacion.pdf»): what an old client shows; $default if nothing is left. */
    public static function asciiFallback(string $filename, string $default = 'descarga'): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $filename);
        $ascii = preg_replace('/[^A-Za-z0-9 ._-]/', '', $ascii === false ? $filename : $ascii);

        return $ascii === null || trim($ascii) === '' ? $default : $ascii;
    }
}
