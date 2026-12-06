<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Tests\Integration\RepositoryTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** The way back in for whoever lost their phone and codes: turns the second step off, saying so in Spanish. */
final class TwoFactorResetCommandTest extends RepositoryTestCase
{
    private function tester(): CommandTester
    {
        return new CommandTester((new Application(self::$kernel ?? throw new \LogicException('no kernel')))->find('app:two-factor:reset'));
    }

    public function testItTurnsTheSecondStepOffAndSaysSo(): void
    {
        $ana = (new Teacher(new PersonName('Ana', 'Ruiz')))->setUsername('ana.ruiz');
        $ana->enableTotp('SECRET', [], new \DateTimeImmutable('2026-12-01'));
        $this->persist($ana);

        $tester = $this->tester();
        self::assertSame(0, $tester->execute(['username' => 'ana.ruiz']));
        self::assertStringContainsString('Verificación en dos pasos de «ana.ruiz» desactivada: entrará solo con su contraseña.', preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');

        $this->em->clear();
        $reloaded = $this->em->getRepository(Teacher::class)->findOneBy(['username' => 'ana.ruiz']);
        self::assertFalse($reloaded?->isTotpAuthenticationEnabled());
    }

    public function testAnUnknownUserOrOneWithoutItIsSaidClearly(): void
    {
        $this->persist((new Teacher(new PersonName('Bea', 'Gil')))->setUsername('bea.gil'));

        $tester = $this->tester();
        self::assertSame(1, $tester->execute(['username' => 'nadie']));
        self::assertStringContainsString('No hay ningún usuario con ese nombre.', preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');

        self::assertSame(0, $tester->execute(['username' => 'bea.gil']));
        self::assertStringContainsString('Ese usuario no tiene activada la verificación en dos pasos.', preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');
    }

    public function testItsDescriptionAndArgumentComeFromTheTranslations(): void
    {
        $definition = (new Application(self::$kernel ?? throw new \LogicException('no kernel')))->find('app:two-factor:reset');
        self::assertStringContainsString('verificación en dos pasos', $definition->getDescription());
        self::assertSame('Nombre de usuario', $definition->getDefinition()->getArgument('username')->getDescription());
    }
}
