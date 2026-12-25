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
    /** @var list<array{url: string, body: string, headers: list<string>, timeout: mixed}> */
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
            $this->requests[] = ['url' => $target, 'body' => (string) ($options['body'] ?? ''), 'headers' => array_values(array_map('strval', (array) ($options['headers'] ?? []))), 'timeout' => $options['timeout'] ?? null];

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

    public function testTheRequestIsAWellFormedRfc3161TimeStampReq(): void
    {
        $this->seal('acta 1');
        $this->timestamper('https://tsa.example/tsr', self::GRANTED)->stampAll();

        $request = $this->requests[0];
        $headers = array_map('strtolower', $request['headers']);
        self::assertContains('content-type: application/timestamp-query', $headers);
        self::assertContains('accept: application/timestamp-reply', $headers);
        self::assertEquals(30, $request['timeout']);

        // SEQUENCE { INTEGER 1, SEQUENCE { SEQUENCE { OID sha256, NULL }, OCTET STRING hash }, INTEGER nonce, BOOLEAN TRUE }
        $hash   = (string) hex2bin($this->head()->getHash());
        $prefix = "\x30\x44"                                                          // outer SEQUENCE, 68 bytes
            . "\x02\x01\x01"                                                         // version 1
            . "\x30\x31\x30\x0d\x06\x09\x60\x86\x48\x01\x65\x03\x04\x02\x01\x05\x00" // imprint, algorithm
            . "\x04\x20" . $hash                                                    // the hash
            . "\x02\x09\x01";                                                       // nonce: 9 bytes, the first is 0x01
        self::assertStringStartsWith($prefix, $request['body']);
        self::assertSame(2 + 68, \strlen($request['body']));
        self::assertSame("\x01\x01\xff", substr($request['body'], -3), 'the authority\'s certificate is asked for');
    }

    public function testTheDailyRunCountsEveryCentreItStamps(): void
    {
        $this->seal('acta 1');
        $other   = (new EducationalCentre())->setCode('29000003')->setName('IES Otro')->setCity('Sevilla');
        $section = (new DocumentSection())->setEducationalCentre($other)->setName('Calidad');
        $folder  = (new Folder())->setDocumentSection($section)->setName('Actas');
        $this->persist($other, $section, $folder);
        /** @var DocumentCreationService $creation */
        $creation = self::getContainer()->get(DocumentCreationService::class);
        $creation->createFromStoredFile($folder, 'otro', null, null, $creation->storeFile('otro', 'text/plain', 'otro.txt'), $this->teacher);
        $this->flush();

        self::assertSame(2, $this->timestamper('https://tsa.example/tsr', self::GRANTED, self::GRANTED)->stampAll());
    }

    public function testLongAnswersAndTruncatedOnesAreReadAsDerShould(): void
    {
        // Lengths in long form (0x81 NN) are followed; a status that is not a single byte, or bytes cut short, are not «granted».
        self::assertTrue(TrustedTimestamper::granted("\x30\x81\x07\x30\x03\x02\x01\x00\x30\x00"));
        self::assertTrue(TrustedTimestamper::granted("\x30\x05\x30\x03\x02\x01\x01"), '«granted with modifications»');
        self::assertFalse(TrustedTimestamper::granted("\x30\x06\x30\x04\x02\x02\x00\x00"), 'a two-byte status');
        self::assertFalse(TrustedTimestamper::granted("\x30\x05\x30\x03\x02\x01"), 'cut short');
        self::assertFalse(TrustedTimestamper::granted("\x30\x03\x30\x01"), 'cut short before the status');
        self::assertFalse(TrustedTimestamper::granted("\x30\x05\x30\x03\x04\x01\x00"), 'not an INTEGER');
        self::assertFalse(TrustedTimestamper::granted(''));
    }
}
