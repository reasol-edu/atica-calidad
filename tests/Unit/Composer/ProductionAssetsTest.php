<?php

declare(strict_types=1);

namespace App\Tests\Unit\Composer;

use App\Composer\ProductionAssets;
use PHPUnit\Framework\TestCase;

/** The automatic build of the assets after `composer install --no-dev`. */
final class ProductionAssetsTest extends TestCase
{
    public function testItBuildsTheCssFirstAndThenTheAssets(): void
    {
        self::assertSame([['tailwind:build', '--minify'], ['asset-map:compile']], ProductionAssets::commands());
    }

    public function testItDoesNothingInDevMode(): void
    {
        $dev = new class {
            public function isDevMode(): bool
            {
                return true;
            }
        };
        $assets  = \dirname(__DIR__, 3) . '/public/assets';
        $existed = is_dir($assets);

        ob_start();
        ProductionAssets::build($dev);
        $output = (string) ob_get_clean();

        self::assertSame('', $output, 'A plain `composer install` builds nothing (it would freeze AssetMapper in development).');
        self::assertSame($existed, is_dir($assets), 'public/assets is not created.');
    }

    public function testItCanBeSkippedWithAnEnvironmentVariable(): void
    {
        $production = new class {
            public function isDevMode(): bool
            {
                return false;
            }
        };
        putenv('ATICA_SKIP_ASSET_BUILD=1');
        try {
            ob_start();
            ProductionAssets::build($production);
            self::assertSame('', (string) ob_get_clean());
        } finally {
            putenv('ATICA_SKIP_ASSET_BUILD');
        }
    }

    public function testComposerRunsItAfterEveryInstallAndUpdate(): void
    {
        /** @var array{scripts: array<string, list<string>>} $composer */
        $composer = json_decode((string) file_get_contents(\dirname(__DIR__, 3) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        foreach (['post-install-cmd', 'post-update-cmd'] as $event) {
            self::assertContains('App\\Composer\\ProductionAssets::build', $composer['scripts'][$event], "Missing in $event.");
            self::assertSame('@auto-scripts', $composer['scripts'][$event][0], 'After auto-scripts (which installs the importmap).');
        }
    }

    public function testTheDockerBuildAndTheBinariesSkipComposerScripts(): void
    {
        // They build on their own and, running the scripts, would build twice.
        $root = \dirname(__DIR__, 3);
        self::assertStringContainsString('--no-scripts', (string) file_get_contents($root . '/Dockerfile'));
        self::assertStringContainsString('--no-scripts', (string) file_get_contents($root . '/.github/workflows/build.yml'));
    }
}
