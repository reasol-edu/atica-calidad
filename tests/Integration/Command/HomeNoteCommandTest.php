<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Service\HomeNotes;
use App\Tests\Integration\RepositoryTestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

#[RequiresPhpExtension('sodium')]
final class HomeNoteCommandTest extends RepositoryTestCase
{
    private function tester(): CommandTester
    {
        $application = new Application(self::$kernel ?? throw new \LogicException('no kernel'));

        return new CommandTester($application->find('app:home-note'));
    }

    public function testItWritesAnEntryThatOpensForItsUserAndIsNotListed(): void
    {
        $this->persist((new Teacher(new PersonName('Ana', 'Ruiz')))->setUsername('ana.ruiz'));
        $tester = $this->tester();
        $tester->setInputs(['ana.ruiz', 'Hola, %name%']);
        self::assertSame(0, $tester->execute([]));
        preg_match('/^[A-Za-z0-9_-]{100,}$/m', $tester->getDisplay(), $match);
        self::assertNotEmpty($match, 'the entry, on a line of its own');

        $secret = self::getContainer()->getParameter('kernel.secret');
        self::assertIsString($secret);
        $teacher = $this->em->getRepository(Teacher::class)->findOneBy(['username' => 'ana.ruiz']);
        self::assertNotNull($teacher);
        self::assertSame('Hola, %name%', (new HomeNotes($secret, $match[0]))->for($teacher));

        $list = new CommandTester((new Application(self::$kernel ?? throw new \LogicException('no kernel')))->find('list'));
        $list->execute([]);
        self::assertStringNotContainsString('home-note', $list->getDisplay(), 'hidden');
    }

    public function testAnEmptyOrTooLongMessageIsRefused(): void
    {
        foreach (['', str_repeat('a', HomeNotes::MAX_LENGTH + 1)] as $message) {
            $tester = $this->tester();
            $tester->setInputs(['ana.ruiz', $message]);
            self::assertSame(2, $tester->execute([]), (string) \strlen($message));
        }
    }

    public function testCheckSaysWhetherAUserHasANote(): void
    {
        $this->persist((new Teacher(new PersonName('Bea', 'Gil')))->setUsername('bea.gil'));
        $tester = $this->tester();
        $tester->setInputs(['bea.gil']);
        self::assertSame(0, $tester->execute(['--check' => true]));
        self::assertStringContainsString('Ninguna entrada es de ese usuario', $tester->getDisplay());
    }
}
