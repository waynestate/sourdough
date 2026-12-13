<?php

declare(strict_types=1);

namespace Waynestate\Sourdough\Tests;

use PHPUnit\Framework\TestCase;
use Waynestate\Sourdough\Generator\ComposerSkeletonSource;
use Waynestate\Sourdough\Generator\FixtureSkeletonSource;
use Waynestate\Sourdough\Generator\LaravelBladeVueGenerator;
use Waynestate\Sourdough\Permutation;
use Waynestate\Sourdough\PhpFloor;
use Waynestate\Sourdough\PlaybookMode;
use Waynestate\Sourdough\ShapeSupport;

final class LaravelBladeVueGeneratorTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDir($dir);
        }
        $this->tempDirs = [];
    }

    public function testCopiesTheBladeOverlayThenTheIslandsOverlay(): void
    {
        $target = $this->generate();

        // The laravel-blade overlay still lands under the islands layer...
        foreach ([
            'app/Models/User.php',
            'bootstrap/app.php',
            'config/helmet.php',
            'config/sesame.php',
            'resources/views/home.blade.php',
            'routes/web.php',
        ] as $path) {
            self::assertFileExists($target . '/' . $path, $path);
        }

        // ...and the islands front end layers over it.
        foreach ([
            'package.json',
            'vite.config.js',
            'resources/js/app.js',
            'resources/js/islands/Counter.vue',
            'resources/views/dashboard.blade.php',
            'resources/views/layouts/app.blade.php',
        ] as $path) {
            self::assertFileExists($target . '/' . $path, $path);
        }

        // Vite keeps local secrets in .env.*.local files, so the blade
        // overlay's gitignore additions keep *.local out of git.
        $gitignore = (string) file_get_contents($target . '/.gitignore');
        self::assertContains('*.local', array_map('trim', explode("\n", $gitignore)));

        // The blade overlay's routes survive: the welcome route is gone, the
        // dashboard route is there.
        $web = (string) file_get_contents($target . '/routes/web.php');
        self::assertStringNotContainsString("view('welcome')", $web);
        self::assertStringContainsString("->name('dashboard')", $web);
        self::assertStringContainsString('auth.sesame', $web);
    }

    public function testShipsTheIslandsFrontEndWithoutInertiaOrZiggy(): void
    {
        $target = $this->generate();
        $package = json_decode((string) file_get_contents($target . '/package.json'), true, 512, JSON_THROW_ON_ERROR);

        // The pins match the Inertia template's front end...
        self::assertSame('^3.5.13', $package['dependencies']['vue']);
        self::assertSame('^5.2.1', $package['dependencies']['@vitejs/plugin-vue']);
        self::assertSame('^6.4.1', $package['dependencies']['vite']);
        self::assertSame('^1.0', $package['dependencies']['laravel-vite-plugin']);

        // ...but no Inertia and no Ziggy: Blade still renders the page.
        $raw = (string) file_get_contents($target . '/package.json');
        self::assertStringNotContainsString('inertia', $raw);
        self::assertStringNotContainsString('ziggy', $raw);
    }

    public function testTheLayoutAndDashboardMountTheIsland(): void
    {
        $target = $this->generate();

        $layout = (string) file_get_contents($target . '/resources/views/layouts/app.blade.php');
        self::assertStringContainsString("@vite('resources/js/app.js')", $layout);

        $dashboard = (string) file_get_contents($target . '/resources/views/dashboard.blade.php');
        self::assertStringContainsString('data-vue-island="counter"', $dashboard);

        $entry = (string) file_get_contents($target . '/resources/js/app.js');
        self::assertStringContainsString("[data-vue-island]", $entry);
        self::assertStringContainsString('counter: Counter', $entry);

        $viteConfig = (string) file_get_contents($target . '/vite.config.js');
        self::assertStringContainsString("'resources/js/app.js'", $viteConfig);
    }

    public function testMergesOnlyTheBladeComposerOverlay(): void
    {
        $target = $this->generate();
        $composer = json_decode((string) file_get_contents($target . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        // The blade overlay's stack packages land...
        self::assertSame('^0.11', $composer['require']['waynestate/sesame']);
        self::assertSame('^1.3', $composer['require']['waynestate/helmet']);
        // ...while the skeleton's own packages survive the merge.
        self::assertSame('^13.17', $composer['require']['laravel/framework']);
        self::assertSame('^8.3', $composer['require']['php']);
    }

    /**
     * The islands layer has no composer.overlay.json of its own, so the
     * blade overlay's wiring lands as-is: PHPStan runs through Pinstripe's
     * wrapper, which strips secret-looking environment variables before the
     * analysis, so a token exported in the shell never lands in PHPStan's
     * container cache (P-2345).
     */
    public function testGeneratedComposerRunsPinstripePhpStan(): void
    {
        $target = $this->generate();
        $composer = json_decode((string) file_get_contents($target . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertContains('pinstripe-phpstan analyse --memory-limit=1G', $composer['scripts']['ci']);
        self::assertSame('^1.1', $composer['require-dev']['waynestate/pinstripe']);
    }

    public function testShipsPestInheritedFromTheBladeOverlay(): void
    {
        $target = $this->generate();
        $composer = json_decode((string) file_get_contents($target . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        // The blade overlay ships the Pest wiring; the islands layer has no
        // composer.overlay.json of its own.
        self::assertSame('^4.0', $composer['require-dev']['pestphp/pest']);
        self::assertSame('^4.0', $composer['require-dev']['pestphp/pest-plugin-laravel']);
        self::assertContains('pest', $composer['scripts']['ci']);
        self::assertNotContains('phpunit', $composer['scripts']['ci']);
        self::assertSame('pest', $composer['scripts']['test']);
        self::assertTrue($composer['config']['allow-plugins']['pestphp/pest-plugin']);

        // The Pest wiring lands through the blade overlay too: Feature tests
        // get the app and a fresh database, and the TestCase boots without
        // reading a .env file (tests take their environment from phpunit.xml).
        self::assertFileExists($target . '/tests/Pest.php');
        self::assertFileExists($target . '/tests/Support/SkipEnvFile.php');
        self::assertStringContainsString('SkipEnvFile', (string) file_get_contents($target . '/tests/TestCase.php'));

        // The islands layer swaps the example test for one that fakes the
        // Vite manifest.
        $example = (string) file_get_contents($target . '/tests/Feature/ExampleTest.php');
        self::assertStringContainsString("it('returns a successful response'", $example);
        self::assertStringContainsString('$this->withoutVite();', $example);
    }

    public function testWritesTheManifestWithTheIslandsTemplateName(): void
    {
        $target = $this->generate();

        $manifest = json_decode((string) file_get_contents($target . '/.sourdough/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $manifest['schema']);
        self::assertSame('laravel-blade-vue', $manifest['template']);
        self::assertSame(['name' => 'My Cool App'], $manifest['answers']);
        self::assertSame('managed', $manifest['files']['resources/js/app.js']['class']);
        self::assertSame('seeded', $manifest['files']['README.md']['class']);
    }

    public function testReplacesEveryPlaceholder(): void
    {
        $target = $this->generate();

        foreach ($this->allFiles($target) as $file) {
            $content = (string) file_get_contents($file);
            self::assertStringNotContainsString('{{app_name}}', $content, $file);
            self::assertStringNotContainsString('{{app_slug}}', $content, $file);
            self::assertStringNotContainsString('{{app_name}}', basename($file), $file);
            self::assertStringNotContainsString('{{app_slug}}', basename($file), $file);
        }

        $package = json_decode((string) file_get_contents($target . '/package.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('my-cool-app', $package['name']);
    }

    public function testRefusesNonEmptyTarget(): void
    {
        $target = $this->makeTempDir();
        file_put_contents($target . '/existing.txt', 'here');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('already exists and is not empty');

        $this->generator()->generate($target, 'My Cool App');
    }

    public function testDoesNotCopyTheControlFiles(): void
    {
        $target = $this->generate();

        self::assertFileDoesNotExist($target . '/composer.overlay.json');
        self::assertFileDoesNotExist($target . '/env-additions.txt');
    }

    public function testShipsTheNpmCooldownAndTheNodeFloor(): void
    {
        $target = $this->generate();

        // The one-day npm release cooldown comes from Squire's vue layer...
        self::assertFileExists($target . '/.npmrc');
        self::assertStringContainsString('min-release-age=1', (string) file_get_contents($target . '/.npmrc'));

        // ...and the Node floor is pinned in both places, at the LTS the CI
        // images already run.
        self::assertFileExists($target . '/.nvmrc');
        self::assertSame('22', trim((string) file_get_contents($target . '/.nvmrc')));

        $package = json_decode((string) file_get_contents($target . '/package.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('>=22', $package['engines']['node']);
    }

    /** The islands overlay's lock file comes along, named for the app and seeded (BEST_PRACTICES 4.10). */
    public function testShipsTheLockFileNamedForTheApp(): void
    {
        TemplateNpmLockTest::assertBakedLockFile($this->generate(), 'my-cool-app');
    }

    private function generator(): LaravelBladeVueGenerator
    {
        return new LaravelBladeVueGenerator(new FixtureSkeletonSource(__DIR__ . '/fixtures/laravel-skeleton'));
    }

    /**
     * The baked pipeline carries the three CI gates: a bill of materials,
     * an accessibility gate over this shape's own rendered pages, and the
     * guards around deploy credentials (BEST_PRACTICES 4.15, 6.4 and 6.5).
     */
    public function testBakedPipelineCarriesTheCiGates(): void
    {
        $target = $this->generate();
        $ci = (string) file_get_contents($target . '/.gitlab-ci.yml');

        TemplateCiGatesTest::assertBakedPipelineGates($ci, 'laravel-blade-vue');
        foreach (['preflight/sbom@', 'preflight/secret-detection@', 'preflight/a11y@', "\na11y-pages:\n", "\n.deploy:\n"] as $gate) {
            self::assertStringContainsString($gate, $ci);
        }

        // The islands shape has its own pipeline now, so the build reaches the gate.
        self::assertStringContainsString("\nfrontend:\n", $ci);
    }

    /**
     * Practice 4.14, release half: Squire's kit (0.9.0 and later) refuses a
     * Laravel release with no APP_KEY or with APP_DEBUG on in production,
     * and stops when APP_ENV is not production, before anything installs.
     */
    public function testReleaseScriptChecksTheAppKeyAndDebug(): void
    {
        $target = $this->generate();
        $release = (string) file_get_contents($target . '/scripts/release.sh');

        self::assertStringContainsString('fail "APP_KEY is not set;', $release);
        self::assertStringContainsString('fail "APP_DEBUG must be false in production', $release);
        self::assertStringContainsString('fail "APP_ENV is \'$app_env\', not production.', $release);
    }

    public function testGeneratedReadmeCarriesTheSupportLine(): void
    {
        $target = $this->generate();
        $readme = (string) file_get_contents($target . '/README.md');

        self::assertStringContainsString('## Support', $readme);
        self::assertStringContainsString(
            ShapeSupport::load()->line(Permutation::LaravelBladeVue, PhpFloor::resolve(ComposerSkeletonSource::laravelMajor())),
            $readme,
        );
        self::assertStringNotContainsString('{{support_line}}', $readme);
    }

    private function generate(bool $advisor = true): string
    {
        $target = $this->makeTempDir();
        $this->generator()->generate($target, 'My Cool App', [], PlaybookMode::Suggest, $advisor);

        return $target;
    }

    private function makeTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/sourdough-test-' . bin2hex(random_bytes(8));
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    /**
     * @return list<string>
     */
    private function allFiles(string $dir): array
    {
        $files = [];
        foreach (scandir($dir) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry || '.sourdough' === $entry) {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $files = array_merge($files, $this->allFiles($path));
            } else {
                $files[] = $path;
            }
        }

        return $files;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
