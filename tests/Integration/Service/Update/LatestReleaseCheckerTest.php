<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Update;

use App\Entity\GlobalSettingValue;
use App\Entity\SettingDefinition;
use App\Entity\SettingType;
use App\Service\Update\LatestReleaseChecker;
use App\Service\Update\UpdateStatus;
use App\Tests\Integration\RepositoryTestCase;
use App\Tests\Support\ReleaseHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;

/** The new-version notice: off unless turned on, then the GitHub check, the comparison and its cache. */
final class LatestReleaseCheckerTest extends RepositoryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ReleaseHttpClient::clear();
    }

    private function checker(): LatestReleaseChecker
    {
        /** @var LatestReleaseChecker $checker */
        $checker = self::getContainer()->get(LatestReleaseChecker::class);

        return $checker;
    }

    /** The setting as the migration seeds it (off), with the value the platform's administrator chose, if any. */
    private function setting(?bool $value): void
    {
        $definition = (new SettingDefinition())
            ->setKey(LatestReleaseChecker::SETTING)->setType(SettingType::Boolean)->setDefaultValue('false')
            ->setGlobalScope(true)->setCentreScope(false)->setTeacherScope(false)
            ->setCategory('settings.category.maintenance')->setCategoryOrder(5)->setPosition(20);
        $this->persist($definition);
        if ($value !== null) {
            $this->persist((new GlobalSettingValue())->setDefinition($definition)->setValue($value ? 'true' : 'false'));
        }
    }

    public function testItIsOffByDefaultAndThenNothingGoesOut(): void
    {
        $this->setting(null);
        ReleaseHttpClient::willPublish('v99.0.0');

        self::assertSame(UpdateStatus::DISABLED, $this->checker()->status()->state);
        self::assertSame(0, ReleaseHttpClient::$requests, 'an external call is opt-in: nothing leaves the server until it is turned on');
    }

    public function testWithoutItsDefinitionItIsOffToo(): void
    {
        ReleaseHttpClient::willPublish('v99.0.0');

        self::assertSame(UpdateStatus::DISABLED, $this->checker()->status()->state);
        self::assertSame(0, ReleaseHttpClient::$requests);
    }

    public function testANewerReleaseIsReported(): void
    {
        $this->setting(true);
        ReleaseHttpClient::willPublish('v99.0.0');

        $status = $this->checker()->status();

        self::assertTrue($status->isNewer());
        self::assertSame('99.0.0', $status->version);
        // The address is built from the project's repository: the one in the answer (another domain) is ignored.
        self::assertSame('https://github.com/reasol-edu/atica-calidad/releases/tag/v99.0.0', $status->url);
        self::assertSame('https://api.github.com/repos/reasol-edu/atica-calidad/releases/latest', ReleaseHttpClient::$lastUrl);
        self::assertStringContainsString('User-Agent: ATICA-Calidad/', implode("\n", array_map(static fn (mixed $h): string => \is_string($h) ? $h : '', ReleaseHttpClient::$lastHeaders)), 'GitHub requires a User-Agent');
    }

    public function testTheInstalledVersionIsNotNewerThanItself(): void
    {
        $this->setting(true);
        $installed = self::getContainer()->getParameter('app.version');
        self::assertIsString($installed);
        ReleaseHttpClient::willPublish('v' . $installed);

        $status = $this->checker()->status();

        self::assertSame(UpdateStatus::CURRENT, $status->state);
        self::assertFalse($status->isNewer());
    }

    public function testAnOlderReleaseShowsNothing(): void
    {
        $this->setting(true);
        ReleaseHttpClient::willPublish('v0.0.1');

        self::assertSame(UpdateStatus::CURRENT, $this->checker()->status()->state);
    }

    public function testAFailedRequestShowsNothingAndIsCached(): void
    {
        $this->setting(true);
        $checker = $this->checker();

        self::assertSame(UpdateStatus::UNKNOWN, $checker->status()->state);
        self::assertSame(UpdateStatus::UNKNOWN, $checker->status()->state);
        self::assertSame(UpdateStatus::UNKNOWN, $checker->status()->state);

        self::assertSame(1, ReleaseHttpClient::$requests, 'a server without internet must not wait on every load: the failure is cached too');
    }

    public function testASuccessIsCachedToo(): void
    {
        $this->setting(true);
        ReleaseHttpClient::willPublish('v99.0.0');
        $checker = $this->checker();

        $checker->status();
        $checker->status();

        self::assertSame(1, ReleaseHttpClient::$requests);
    }

    public function testAnErrorStatusIsUnknown(): void
    {
        $this->setting(true);
        ReleaseHttpClient::willReturnStatus(403, '{"message":"rate limit exceeded"}');

        self::assertSame(UpdateStatus::UNKNOWN, $this->checker()->status()->state);
    }

    /** @return iterable<string, array{string}> */
    public static function badTags(): iterable
    {
        yield 'no version' => ['latest'];
        yield 'with text' => ['v1.2.3<script>'];
        yield 'incomplete' => ['v1.2'];
    }

    #[DataProvider('badTags')]
    public function testAnUnexpectedTagIsIgnored(string $tag): void
    {
        $this->setting(true);
        ReleaseHttpClient::willPublish($tag);

        self::assertSame(UpdateStatus::UNKNOWN, $this->checker()->status()->state);
    }
}
