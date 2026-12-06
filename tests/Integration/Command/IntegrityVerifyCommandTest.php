<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Entity\EducationalCentre;
use App\Tests\Integration\RepositoryTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** The integrity chain check from the console: its Spanish texts and its exit codes. */
final class IntegrityVerifyCommandTest extends RepositoryTestCase
{
    private function tester(): CommandTester
    {
        return new CommandTester((new Application(self::$kernel ?? throw new \LogicException('no kernel')))->find('app:integrity:verify'));
    }

    public function testAnUnknownCentreIsRefused(): void
    {
        $tester = $this->tester();
        self::assertSame(1, $tester->execute(['--centre' => '99999999']));
        self::assertStringContainsString('No hay ningún centro con ese código.', preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');
    }

    public function testACentreWithTheChainOffSaysSoAndIsNotAFailure(): void
    {
        $this->persist((new EducationalCentre())->setCode('12345678')->setName('Centro de prueba')->setCity('Ciudad'));

        $tester = $this->tester();
        self::assertSame(0, $tester->execute(['--centre' => '12345678']));
        self::assertStringContainsString('Centro de prueba: cadena desactivada.', $tester->getDisplay());
    }

    public function testItsDescriptionAndOptionsComeFromTheTranslations(): void
    {
        $command = (new Application(self::$kernel ?? throw new \LogicException('no kernel')))->find('app:integrity:verify');
        self::assertSame('Comprueba la cadena de integridad de los documentos de un centro (o de todos)', $command->getDescription());
        self::assertSame('Código del centro (todos si se omite)', $command->getDefinition()->getOption('centre')->getDescription());
        self::assertSame('No vuelve a calcular el resumen de cada fichero', $command->getDefinition()->getOption('quick')->getDescription());
    }
}
