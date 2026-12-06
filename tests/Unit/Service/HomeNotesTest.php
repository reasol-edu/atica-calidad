<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Service\HomeNotes;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('sodium')]
final class HomeNotesTest extends TestCase
{
    private const string SECRET = 'test-secret-de-la-instalacion';

    private static function teacher(string $username): Teacher
    {
        return (new Teacher(new PersonName('Nombre', 'Apellido')))->setUsername($username);
    }

    private static function encode(string $username, string $message, string $secret = self::SECRET): string
    {
        return (new HomeNotes($secret, null))->encode($username, $message);
    }

    public function testAnEntryOpensForItsUserOnlyAndCarriesNothingOfThem(): void
    {
        $entry = self::encode('ana.ruiz', 'Gracias por todo, %name%');
        $notes = new HomeNotes(self::SECRET, $entry);

        self::assertSame('Gracias por todo, %name%', $notes->for(self::teacher('ana.ruiz')));
        self::assertSame('Gracias por todo, %name%', $notes->for(self::teacher('  Ana.Ruiz ')), 'case and spaces do not matter');
        foreach (['ana.ruiz2', 'ana', 'admin', 'direccion', 'p.sánchez', 'ruiz.ana', 'ANA.RUIZ.', 'x', 'calidad', 'e.cabrera'] as $other) {
            self::assertNull($notes->for(self::teacher($other)), $other);
        }
        // (The whole name, not a piece: the entry is random and "ana" alone shows up by chance in one of every few hundred.)
        self::assertStringNotContainsString('anaruiz', strtolower($entry));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $entry, 'base64url: no comma can be part of it');
    }

    public function testSeveralEntriesSeparatedByCommasEachForItsUser(): void
    {
        $notes = new HomeNotes(self::SECRET, "\n  " . self::encode('ana', 'Para Ana') . " ,\n" . self::encode('Álvaro', 'Para Álvaro') . ',, ');

        self::assertSame('Para Ana', $notes->for(self::teacher('ana')));
        self::assertSame('Para Álvaro', $notes->for(self::teacher('álvaro')), 'Unicode, case-insensitive');
        self::assertNull($notes->for(self::teacher('bea')));
    }

    public function testAnotherSecretOpensNothing(): void
    {
        $notes = new HomeNotes('otro-secreto', self::encode('ana', 'Hola'));

        self::assertNull($notes->for(self::teacher('ana')));
    }

    public function testBrokenOrEmptyEntriesAreIgnoredWithoutErrors(): void
    {
        $good = self::encode('ana', 'Hola');
        foreach ([null, '', '   ', 'esto-no-es-una-entrada', '!!!,%%%', substr($good, 0, 40), $good . 'AAAA'] as $value) {
            self::assertNull((new HomeNotes(self::SECRET, $value))->for(self::teacher('ana')), (string) $value);
        }
        self::assertSame('Hola', (new HomeNotes(self::SECRET, 'basura,' . $good))->for(self::teacher('ana')), 'a broken entry does not hide the good one');
    }

    public function testTheSameMessageNeverGivesTheSameEntryAndAllEntriesAreTheSameLength(): void
    {
        $a = self::encode('ana', 'Hola');
        $b = self::encode('ana', 'Hola');
        $c = self::encode('bea', str_repeat('Un mensaje bastante más largo. ', 9));

        self::assertNotSame($a, $b);
        self::assertSame(\strlen($a), \strlen($c), 'the length says nothing about the message');
    }

    public function testTheMessageMustNotBeEmptyNorTooLong(): void
    {
        $notes = new HomeNotes(self::SECRET, null);
        foreach (['', '   ', str_repeat('a', HomeNotes::MAX_LENGTH + 1)] as $message) {
            try {
                $notes->encode('ana', $message);
                self::fail('refused: ' . \strlen($message));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        // The longest message, in two- and four-byte characters: it fits, and the entry is as long as any other.
        $short = $notes->encode('ana', 'a');
        foreach (['ñ', '🎉'] as $character) {
            $entry = $notes->encode('ana', str_repeat($character, HomeNotes::MAX_LENGTH));
            self::assertSame(\strlen($short), \strlen($entry));
            self::assertSame(str_repeat($character, HomeNotes::MAX_LENGTH), (new HomeNotes(self::SECRET, $entry))->for(self::teacher('ana')));
        }
    }
}
