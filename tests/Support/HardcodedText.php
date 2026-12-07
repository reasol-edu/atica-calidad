<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Finds text written in Spanish inside the code (PHP, Twig, JavaScript) where it should be a translation. Used by
 * HardcodedTextTest, which compares what it finds with the list of exceptions. It is a heuristic, not a parser of Spanish:
 *
 *  - a string is Spanish when it has a letter only Spanish uses (áéíóúüñ¿¡) or at least two of the common function words
 *    (de, la, los, para, con...), or it is one of the single words a button or a menu says (Guardar, Cancelar...);
 *  - routes (start with «/»), keys (no spaces) and code are not looked at; comments are skipped.
 */
final class HardcodedText
{
    /** Words that alone are text for the user. */
    private const array UI_WORDS = [
        'aceptar', 'cancelar', 'guardar', 'cerrar', 'eliminar', 'borrar', 'editar', 'añadir', 'agregar', 'buscar', 'enviar', 'volver', 'siguiente',
        'anterior', 'negrita', 'cursiva', 'subrayado', 'nuevo', 'nueva', 'sí', 'inicio', 'continuar', 'confirmar', 'descargar', 'subir', 'ayuda',
        'imprimir', 'copiar', 'pegar', 'aplicar', 'restaurar', 'cargando', 'ninguno', 'ninguna', 'todos', 'todas',
    ];

    private const array FUNCTION_WORDS = [
        'de', 'del', 'la', 'las', 'los', 'el', 'un', 'una', 'unos', 'unas', 'para', 'con', 'por', 'que', 'se', 'no', 'es', 'en', 'al', 'su', 'sus',
        'hay', 'este', 'esta', 'estos', 'estas', 'como', 'más', 'y', 'o', 'ha', 'han', 'ya', 'sin', 'sobre', 'entre', 'desde', 'hasta', 'cuando',
    ];

    /** Names that carry the accents of a proper noun and are not translatable text. */
    private const array PROPER_NOUNS = ['ÁTICA Calidad', 'iSéneca', 'Séneca', 'IdEA', 'Ramón', 'López'];

    /**
     * @return list<array{file: string, line: int, text: string}>
     */
    public static function scan(string $root): array
    {
        $found = [];
        foreach (self::files($root . '/src', 'php') as $file) {
            foreach (self::phpStrings((string) file_get_contents($file)) as [$line, $text]) {
                self::add($found, $root, $file, $line, $text);
            }
        }
        foreach (self::files($root . '/templates', 'twig') as $file) {
            foreach (self::twigTexts((string) file_get_contents($file)) as [$line, $text]) {
                self::add($found, $root, $file, $line, $text);
            }
        }
        foreach (self::files($root . '/assets', 'js') as $file) {
            if (str_contains($file, '/assets/vendor/')) {
                continue;
            }
            foreach (self::jsStrings((string) file_get_contents($file)) as [$line, $text]) {
                self::add($found, $root, $file, $line, $text);
            }
        }

        return $found;
    }

    public static function normalise(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    public static function looksSpanish(string $text): bool
    {
        $text = self::normalise(str_replace(self::PROPER_NOUNS, '', $text));
        if ($text === '' || str_starts_with($text, '/') || preg_match('/\p{L}/u', $text) !== 1) {
            return false;
        }
        if (preg_match('/[áéíóúüñ¿¡Á-ÚÑ]/u', $text) === 1) {
            return true;
        }
        // A button or a menu entry starts with a capital: the lowercase ones are values and keys of the code (`error`, `todos`).
        if (\in_array(mb_strtolower($text), self::UI_WORDS, true) && mb_substr($text, 0, 1) !== mb_strtolower(mb_substr($text, 0, 1))) {
            return true;
        }
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower($text), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        // A short phrase a button or a menu says starts with one of those words («Cerrar ventana», «Guardar cambios»): two to four
        // words, the first capitalised, is text for a user (a lowercase one is a value or a key of the code).
        if (\count($words) >= 2 && \count($words) <= 4 && \in_array($words[0], self::UI_WORDS, true) && mb_substr($text, 0, 1) !== mb_strtolower(mb_substr($text, 0, 1))) {
            return true;
        }
        if (\count($words) < 3 || !str_contains($text, ' ')) {
            return false;
        }
        $hits = \count(array_filter($words, static fn (string $w): bool => \in_array($w, self::FUNCTION_WORDS, true)));

        return $hits >= 2;
    }

    /** @param list<array{file: string, line: int, text: string}> $found */
    private static function add(array &$found, string $root, string $file, int $line, string $text): void
    {
        $text = self::normalise(html_entity_decode($text));
        if (self::looksSpanish($text)) {
            $found[] = ['file' => ltrim(substr($file, \strlen($root)), '/'), 'line' => $line, 'text' => $text];
        }
    }

    /** @return iterable<string> */
    private static function files(string $dir, string $extension): iterable
    {
        if (!is_dir($dir)) {
            return;
        }
        $all = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === $extension) {
                $all[] = $file->getPathname();
            }
        }
        sort($all);

        yield from $all;
    }

    /** @return list<array{int, string}> line and value of each string literal */
    private static function phpStrings(string $code): array
    {
        $out    = [];
        $inside = false; // inside an interpolated string ("…{$x}…" or a heredoc): its pieces are one text
        $text   = '';
        $start  = 0;
        foreach (token_get_all($code) as $token) {
            if (!\is_array($token)) {
                if ($token === '"') {
                    if ($inside) {
                        $out[] = [$start, (string) preg_replace('/%+/', '%', $text)];
                    }
                    $inside = !$inside;
                    $text   = '';
                } elseif ($inside) {
                    $text .= '%';
                }
                continue;
            }
            [$id, $value, $line] = $token;
            if ($id === \T_START_HEREDOC) {
                $inside = true;
                $text   = '';
                $start  = $line;
            } elseif ($id === \T_END_HEREDOC) {
                $out[]  = [$start, (string) preg_replace('/%+/', '%', $text)];
                $inside = false;
            } elseif ($id === \T_CONSTANT_ENCAPSED_STRING) {
                $inner = substr($value, 1, -1);
                $out[] = [$line, $value[0] === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], $inner) : stripcslashes($inner)];
            } elseif ($inside) {
                $start = $start === 0 || $text === '' ? $line : $start;
                $text .= $id === \T_ENCAPSED_AND_WHITESPACE ? $value : '%';
            } elseif ($id === \T_ENCAPSED_AND_WHITESPACE) {
                $out[] = [$line, $value];
            }
        }

        return $out;
    }

    /** @return list<array{int, string}> line and text of what a Twig template shows: text nodes, attributes and the literals of its expressions */
    private static function twigTexts(string $source): array
    {
        $out = [];
        $keep = static function (string $s): string { return $s; };

        // Literals inside {{ }} and {% %}, found before the markup is blanked.
        if (preg_match_all('/\{\{.*?\}\}|\{%.*?%\}/s', $source, $blocks, \PREG_OFFSET_CAPTURE) > 0) {
            foreach ($blocks[0] as [$block, $offset]) {
                if (preg_match_all('/\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)"/s', $block, $lits, \PREG_SET_ORDER) > 0) {
                    foreach ($lits as $lit) {
                        $value = ($lit[1] ?? '') !== '' ? $lit[1] : ($lit[2] ?? '');
                        $out[] = [substr_count($source, "\n", 0, (int) $offset) + 1, $keep($value)];
                    }
                }
            }
        }

        // Comments, blocks, scripts and styles blanked (keeping the line count), then attributes and text nodes.
        $blank = static fn (array $m): string => str_repeat("\n", substr_count($m[0], "\n"));
        $html  = (string) preg_replace_callback('/\{#.*?#\}|\{\{.*?\}\}|\{%.*?%\}|<!--.*?-->|<script\b.*?<\/script>|<style\b.*?<\/style>/s', $blank, $source);

        if (preg_match_all('/\b(?:title|placeholder|aria-label|alt)="([^"]*)"/', $html, $attrs, \PREG_OFFSET_CAPTURE) > 0) {
            foreach ($attrs[1] as [$value, $offset]) {
                $out[] = [substr_count($html, "\n", 0, (int) $offset) + 1, $value];
            }
        }
        $text = (string) preg_replace_callback('/<[^>]*>/s', $blank, $html);
        foreach (explode("\n", $text) as $i => $row) {
            if (trim($row) !== '') {
                $out[] = [$i + 1, $row];
            }
        }

        return $out;
    }

    /** @return list<array{int, string}> line and value of each string literal of JavaScript, without comments and regular expressions */
    private static function jsStrings(string $code): array
    {
        $out    = [];
        $n      = \strlen($code);
        $line   = 1;
        $prev   = '';
        for ($i = 0; $i < $n; ++$i) {
            $c = $code[$i];
            if ($c === "\n") {
                ++$line;
                continue;
            }
            if ($c === '/' && ($code[$i + 1] ?? '') === '/') {
                $end = strpos($code, "\n", $i);
                $i   = $end === false ? $n : $end - 1;
                continue;
            }
            if ($c === '/' && ($code[$i + 1] ?? '') === '*') {
                $end   = strpos($code, '*/', $i + 2);
                $block = substr($code, $i, ($end === false ? $n : $end + 2) - $i);
                $line += substr_count($block, "\n");
                $i    += \strlen($block) - 1;
                continue;
            }
            if ($c === '/' && ($prev === '' || str_contains('(,=:[!&|?{};', $prev))) {
                // A regular expression literal.
                for ($j = $i + 1; $j < $n && $code[$j] !== "\n"; ++$j) {
                    if ($code[$j] === '\\') {
                        ++$j;
                    } elseif ($code[$j] === '[') {
                        while ($j < $n && $code[$j] !== ']' && $code[$j] !== "\n") {
                            $j += $code[$j] === '\\' ? 2 : 1;
                        }
                    } elseif ($code[$j] === '/') {
                        break;
                    }
                }
                $i    = $j;
                $prev = ')';
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $start = $line;
                $text  = '';
                for ($j = $i + 1; $j < $n; ++$j) {
                    $d = $code[$j];
                    if ($d === '\\') {
                        $text .= $code[$j + 1] ?? '';
                        ++$j;
                        continue;
                    }
                    if ($d === "\n") {
                        ++$line;
                        if ($c !== '`') {
                            break;
                        }
                    }
                    if ($c === '`' && $d === '$' && ($code[$j + 1] ?? '') === '{') {
                        $depth = 1;
                        for ($j += 2; $j < $n && $depth > 0; ++$j) {
                            $depth += $code[$j] === '{' ? 1 : ($code[$j] === '}' ? -1 : 0);
                            $line  += $code[$j] === "\n" ? 1 : 0;
                        }
                        --$j;
                        $text .= ' ';
                        continue;
                    }
                    if ($d === $c) {
                        break;
                    }
                    $text .= $d;
                }
                $out[] = [$start, (string) preg_replace('/%+/', '%', $text)];
                $i     = $j;
                $prev  = ')';
                continue;
            }
            if (!ctype_space($c)) {
                $prev = $c;
            }
        }

        return $out;
    }
}
