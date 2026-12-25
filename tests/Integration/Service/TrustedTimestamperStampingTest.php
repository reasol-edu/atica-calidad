<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\PersonName;
use App\Entity\RevisionSeal;
use App\Entity\RevisionSealTimestamp;
use App\Entity\SettingType;
use App\Entity\Teacher;
use App\Repository\EducationalCentreRepository;
use App\Service\AppSettingsInterface;
use App\Service\DocumentCreationService;
use App\Service\Integrity\RevisionIntegrity;
use App\Service\Integrity\TrustedTimestamper;
use App\Tests\Integration\RepositoryTestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** The daily stamping of the chain's head by a timestamping authority: when it asks, what it sends, and what it does when the authority fails. */
final class TrustedTimestamperStampingTest extends RepositoryTestCase
{
    private const GRANTED = "\x30\x05\x30\x03\x02\x01\x00";
    private const REFUSED = "\x30\x05\x30\x03\x02\x01\x02";

    private EducationalCentre $centre;
    private Teacher $teacher;
    private Folder $folder;
    /** @var list<array{url: string, body: string}> */
    private array $requests = [];
    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Through DBAL with «key» quoted (see RevisionIntegrityTest).
        $connection = $this->em->getConnection();
        $connection->insert('setting_definition', [
            'id' => \Symfony\Component\Uid\Uuid::v7(), $connection->getDatabasePlatform()->quoteSingleIdentifier('key') => RevisionIntegrity::SETTING,
            'type' => SettingType::Boolean->value, 'default_value' => 'true', 'global_scope' => true, 'centre_scope' => true,
            'teacher_scope' => false, 'category' => 'settings.category.documents', 'category_order' => 8, 'position' => 30,
        ], ['uuid', \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::BOOLEAN, \Doctrine\DBAL\ParameterType::BOOLEAN, \Doctrine\DBAL\ParameterType::BOOLEAN, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::INTEGER]);
        $this->centre  = (new EducationalCentre())->setCode('29000002')->setName('IES Prueba')->setCity('Málaga');
        $this->teacher = (new Teacher(new PersonName('Ana', 'Ruiz')))->setUsername('a.ruiz');
        $section       = (new DocumentSection())->setEducationalCentre($this->centre)->setName('Calidad');
        $this->folder  = (new Folder())->setDocumentSection($section)->setName('Actas');
        $this->persist($this->centre, $this->teacher, $section, $this->folder);
    }

    private function seal(string $content): void
    {
        /** @var DocumentCreationService $creation */
        $creation = self::getContainer()->get(DocumentCreationService::class);
        $creation->createFromStoredFile($this->folder, $content, null, null, $creation->storeFile($content, 'text/plain', $content . '.txt'), $this->teacher);
        $this->flush();
    }

    private function timestamper(string $url, string ...$answers): TrustedTimestamper
    {
        $settings = $this->createStub(AppSettingsInterface::class);
        $settings->method('getGlobal')->willReturn($url);
        $http   = new MockHttpClient(function (string $method, string $target, array $options) use (&$answers): MockResponse {
            $this->requests[] = ['url' => $target, 'body' => (string) ($options['body'] ?? '')];

            return new MockResponse((string) array_shift($answers));
        });
        $logger = new class($this->warnings) extends AbstractLogger {
            /** @param list<string> $warnings */
            public function __construct(private array &$warnings) {}

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->warnings[] = (string) $message . ' ' . json_encode($context);
            }
        };

        return new TrustedTimestamper(
            $this->em,
            self::getContainer()->get(EducationalCentreRepository::class),
            self::getContainer()->get(RevisionIntegrity::class),
            $settings,
            $http,
            new MockClock('2026-12-25 10:00:00'),
            $logger,
        );
    }

    private function head(): RevisionSeal
    {
        return $this->em->getRepository(RevisionSeal::class)->findBy([], ['sequence' => 'DESC'], 1)[0];
    }

    public function testWithoutAnAuthorityNothingIsStampedAndNothingIsAsked(): void
    {
        $this->seal('acta 1');
        $timestamper = $this->timestamper('  ');

        self::assertFalse($timestamper->isEnabled());
        self::assertSame(0, $timestamper->stampAll());
        self::assertSame([], $this->requests);
    }

    public function testTheHeadIsStampedOnceAndAgainOnlyWhenTheChainMoves(): void
    {
        $this->seal('acta 1');
        $timestamper = $this->timestamper('https://tsa.example/tsr', self::GRANTED, self::GRANTED);

        self::assertSame(1, $timestamper->stampAll());
        self::assertCount(1, $this->requests);
        self::assertSame('https://tsa.example/tsr', $this->requests[0]['url']);
        self::assertStringContainsString((string) hex2bin($this->head()->getHash()), $this->requests[0]['body'], 'the request carries the hash of the head, and only that');
        $stamp = $this->em->getRepository(RevisionSealTimestamp::class)->findAll()[0];
        self::assertSame(1, $stamp->getSequence());
        self::assertSame(self::GRANTED, $stamp->getToken());
        self::assertSame('https://tsa.example/tsr', $stamp->getTsaUrl());

        self::assertSame(0, $timestamper->stampAll(), 'nothing sealed since: it is already stamped');
        self::assertCount(1, $this->requests);

        $this->seal('acta 2');
        self::assertSame(1, $timestamper->stampAll());
        self::assertCount(2, $this->requests);
        self::assertCount(2, $this->em->getRepository(RevisionSealTimestamp::class)->findAll());
    }

    public function testAChainWithNothingSealedIsNotStamped(): void
    {
        $timestamper = $this->timestamper('https://tsa.example/tsr', self::GRANTED);

        self::assertFalse($timestamper->stamp($this->centre));
        self::assertSame([], $this->requests);
    }

    public function testAnAuthorityThatRefusesStampsNothingAndTheDailyRunKeepsGoing(): void
    {
        $this->seal('acta 1');
        $timestamper = $this->timestamper('https://tsa.example/tsr', self::REFUSED, 'no es una respuesta', self::GRANTED);

        try {
            $timestamper->stamp($this->centre);
            self::fail('A refused request must not be taken for a stamp.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('refused', $e->getMessage());
        }
        self::assertSame([], $this->em->getRepository(RevisionSealTimestamp::class)->findAll());

        // The daily run swallows the failure (it logs it) and tries again the next day.
        self::assertSame(0, $timestamper->stampAll());
        self::assertCount(1, $this->warnings);
        self::assertStringContainsString('IES Prueba', $this->warnings[0]);
        self::assertSame(1, $timestamper->stampAll());
    }
}
