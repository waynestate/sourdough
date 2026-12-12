<?php

declare(strict_types=1);

namespace Waynestate\Sourdough\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Waynestate\Sourdough\Generator\FixtureSkeletonSource;
use Waynestate\Sourdough\Generator\LaravelBladeGenerator;
use Waynestate\Sourdough\Generator\LaravelBladeVueGenerator;
use Waynestate\Sourdough\Generator\LaravelInertiaGenerator;
use Waynestate\Sourdough\Generator\RawGenerator;
use Waynestate\Sourdough\Generator\RawVueGenerator;
use Waynestate\Sourdough\PlaybookMode;

/**
 * A brand-new raw app passes PROCTOR with nothing to explain (weld#2): bake
 * it, install its dependencies the way the README's first step does, run
 * `proctor check` exactly as `composer proctor` runs it, and fail on any
 * WARN or FAIL line and on PROCTOR's out-of-date notice. Each shape runs
 * twice: once as files on disk (a bake nobody has committed yet), once
 * after `git init` and a first commit, where PROCTOR grades only what git
 * tracks.
 *
 * No exceptions. The template's own Oracle code still calls oci_* on purpose
 * (most WSU apps need Oracle, and Citadel's images carry oci8): the raw
 * helper src/Oracle.php carries a reasoned proctor-ignore raw-oci marker
 * above each call, and Squire's deploy-time probe oracle-check.php is an
 * unchanged Squire kit file in .squire.json. PROCTOR 1.1 reports both as
 * INFO lines ending in "(allowed: <reason>)", and EXPECTED_ALLOWED holds
 * them to exactly those four calls, so the allowance stays on the label
 * where everyone can read it. A loaf with a known air pocket is still
 * sold, but the baker writes it on the label.
 *
 * The class is skipped only when composer cannot run here or the install
 * fails, with the reason: never silently.
 */
final class ProctorCleanBakeTest extends TestCase
{
    /**
     * The raw-oci calls a raw bake ships on purpose, as "call at path": each
     * must be printed as an allowed INFO line, never a WARN.
     *
     * @var list<string>
     */
    private const EXPECTED_ALLOWED = [
        '`oci_connect()` at oracle-check.php',
        '`oci_parse()` at oracle-check.php',
        '`oci_connect()` at src/Oracle.php',
        '`oci_parse()` at src/Oracle.php',
    ];

    /** The temp root holding the baked apps and their logs. */
    private static string $root = '';

    /** @var array<string, string> shape => baked and installed app dir */
    private static array $apps = [];

    public static function tearDownAfterClass(): void
    {
        if ('' !== self::$root) {
            self::removeDir(self::$root);
        }
        self::$root = '';
        self::$apps = [];
    }

    /** @return iterable<string, array{string}> */
    public static function shapes(): iterable
    {
        yield 'raw' => ['raw'];
        yield 'raw-vue' => ['raw-vue'];
    }

    #[DataProvider('shapes')]
    public function testAFreshBakePassesProctorWithNoWarnings(string $shape): void
    {
        $app = self::app($shape);

        $this->assertCleanRun($shape . ', files on disk', self::proctor($app));
    }

    #[DataProvider('shapes')]
    public function testAFreshBakeStaysCleanOnceCommitted(string $shape): void
    {
        $app = self::app($shape);
        if (!is_dir($app . '/.git')) {
            foreach ([['init', '-q'], ['add', '-A'], ['-c', 'user.name=Sourdough Test', '-c', 'user.email=sourdough-test@example.invalid', 'commit', '-q', '-m', 'First bake']] as $args) {
                [$exit, $output] = self::runCommand(array_merge(['git'], $args), $app);
                if (0 !== $exit) {
                    self::markTestSkipped('git could not commit the bake: ' . $output);
                }
            }
        }

        $this->assertCleanRun($shape . ', committed', self::proctor($app));
    }

    public function testOnlyTheSecurityOnlyFloorWarningsAreAllowed(): void
    {
        $allowed = [
            'WARN php-floor: php floor 8.3 is in security-only support until 2027-12-31 (384 days left)',
            'WARN node-eol: node 22 (.nvmrc) is in security-only support until 2027-04-30 (139 days left)',
            'WARN node-eol: engines.node ">=22" (package.json) allows node 22, which is in security-only support until 2027-04-30 (139 days left)',
            'PASS php-floor: fine',
            'INFO portability: dynamic-call: cannot analyze 5 call(s)',
        ];
        $refused = [
            'WARN robots-txt: public/robots.txt is missing',
            'WARN lock-committed: composer.lock is out of sync with composer.json (content-hash differs); run composer update',
            'WARN php-floor: php floor 8.2 is end of life since 2026-12-31',
            'WARN node-eol: node 20 has no support left',
            'FAIL php-floor: php floor 8.3 is past its security support',
            'FAIL composer-version: composer 2.9.5 is below the CREED policy tools.composer.minimum 2.11.0',
        ];

        foreach ($allowed as $line) {
            self::assertFalse(self::isUnexpected($line), $line);
        }
        foreach ($refused as $line) {
            self::assertTrue(self::isUnexpected($line), $line);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function everyShape(): iterable
    {
        foreach (['raw', 'raw-vue', 'laravel-blade', 'laravel-blade-vue', 'laravel-inertia'] as $shape) {
            yield $shape => [$shape];
        }
    }

    /**
     * What clears PROCTOR's other three first-day warnings, held on every
     * shape offline (the Laravel shapes bake from the trimmed skeleton
     * fixture, so they need no network here):
     *
     * - script-pair: `.squire.json` records the Squire kit files the bake
     *   wrote, scripts/release.sh among them, as `squire init` would, so
     *   PROCTOR reads the release script as a deploy-host script.
     * - robots-txt: public/robots.txt keeps every crawler out, a decision.
     * - app-env: the pipeline sets no APP_ENV, SESAME_DRIVER or
     *   SESAME_FAKE_ALLOWED of its own; the a11y-pages job reads the local
     *   settings from .env.example (raw) or .env (Laravel) instead.
     */
    #[DataProvider('everyShape')]
    public function testEveryBakeRecordsSquiresKitKeepsCrawlersOutAndSetsNoEnvironmentInCi(string $shape): void
    {
        $dir = sys_get_temp_dir() . '/sourdough-proctor-shape-' . bin2hex(random_bytes(8));
        try {
            self::bakeOffline($shape, $dir);
            $laravel = str_starts_with($shape, 'laravel-');

            $record = json_decode((string) file_get_contents($dir . '/.squire.json'), true, 512, JSON_THROW_ON_ERROR);
            $kit = json_decode((string) file_get_contents(dirname(__DIR__) . '/templates/squire/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($record);
            self::assertIsArray($kit);
            self::assertSame($kit['version'], $record['version'], "$shape: the record names the kit the bake installed");
            self::assertSame($laravel ? 'laravel' : 'raw', $record['target'], "$shape: Squire's target");
            self::assertSame(['release', 'images'], $record['groups'], "$shape: the groups the bake installed");
            self::assertMatchesRegularExpression('/^\d+\.\d+r\d+$/', (string) $record['php'], "$shape: a PHP line Squire can read back");
            $files = $record['files'];
            self::assertIsArray($files);
            foreach (['build.sh', 'deployments/001-first-release.sh', 'scripts/release.sh', 'health.php', 'oracle-check.php', '.squire/Dockerfile'] as $path) {
                self::assertArrayHasKey($path, $files, "$shape: $path is recorded as Squire's");
            }
            foreach ($files as $path => $hash) {
                $content = (string) file_get_contents($dir . '/' . $path);
                self::assertSame(hash('sha256', str_replace("\r\n", "\n", $content)), $hash, "$shape: $path is recorded with Squire's hash of what was written");
            }
            if (!$laravel) {
                self::assertArrayNotHasKey('public/index.php', $files, "$shape: the app's own front controller is not Squire's");
            }

            $robots = (string) file_get_contents($dir . '/public/robots.txt');
            self::assertMatchesRegularExpression('/^User-agent: \*$/m', $robots, "$shape: one group for every crawler");
            self::assertMatchesRegularExpression('/^Disallow: \/$/m', $robots, "$shape: crawlers stay out");

            foreach (explode("\n", (string) file_get_contents($dir . '/.gitlab-ci.yml')) as $number => $line) {
                if (1 === preg_match('/^\s*#/', $line)) {
                    continue;
                }
                self::assertDoesNotMatchRegularExpression(
                    '/\b(APP_ENV|SESAME_DRIVER|SESAME_FAKE_ALLOWED)\s*[=:]/',
                    $line,
                    sprintf('%s: .gitlab-ci.yml line %d sets an environment of its own', $shape, $number + 1),
                );
            }
        } finally {
            self::removeDir($dir);
        }
    }

    private static function bakeOffline(string $shape, string $dir): void
    {
        $skeleton = new FixtureSkeletonSource(__DIR__ . '/fixtures/laravel-skeleton');
        $generator = match ($shape) {
            'raw' => new RawGenerator(),
            'raw-vue' => new RawVueGenerator(),
            'laravel-blade' => new LaravelBladeGenerator($skeleton),
            'laravel-blade-vue' => new LaravelBladeVueGenerator($skeleton),
            'laravel-inertia' => new LaravelInertiaGenerator($skeleton),
            default => throw new \InvalidArgumentException($shape),
        };
        $generator->generate($dir, 'My Cool App', [], PlaybookMode::None, true);
    }

    /**
     * Whether a PROCTOR output line breaks "nothing to explain". Any FAIL and
     * any WARN do, with one narrow allowance: the php-floor and node-eol
     * WARNs that say "is in security-only support until <date> (<n> days
     * left)". The stack keeps PHP at ^8.3 until each package's 2.0 (D-076)
     * and Node on 22 stack-wide (D-113), and CREED's policy lists both lines
     * as security-only, so every fresh bake carries these. Remove this
     * allowance when the floors move. A FAIL (php-floor after 2027-12-31),
     * any other WARN, or these two checks worded otherwise still fail.
     */
    private static function isUnexpected(string $line): bool
    {
        if (str_starts_with($line, 'FAIL ')) {
            return true;
        }
        if (!str_starts_with($line, 'WARN ')) {
            return false;
        }

        return 1 !== preg_match('/^WARN (?:php-floor|node-eol): .* is in security-only support until \d{4}-\d{2}-\d{2} \(\d+ days? left\)$/', $line);
    }

    /**
     * @param array{exit: int, stdout: string, stderr: string} $run
     */
    private function assertCleanRun(string $label, array $run): void
    {
        $report = $run['stdout'] . "\n--- stderr ---\n" . $run['stderr'];

        $unexpected = [];
        $allowed = [];
        foreach (preg_split('/\R/', $run['stdout']) ?: [] as $line) {
            if (self::isUnexpected($line)) {
                $unexpected[] = $line;
                continue;
            }
            if (str_starts_with($line, 'INFO raw-oci: ') && str_contains($line, ' (allowed: ')) {
                $allowed[] = (string) preg_replace('/^INFO raw-oci: (`[^`]+` at [^:]+):\d+.*$/', '$1', $line);
            }
        }

        self::assertSame([], $unexpected, "$label: a fresh bake must pass PROCTOR with nothing to explain.\n" . $report);
        sort($allowed);
        $expected = self::EXPECTED_ALLOWED;
        sort($expected);
        self::assertSame($expected, $allowed, "$label: the template's own Oracle calls are allowed out loud, each with its reason.\n" . $report);
        self::assertSame(0, $run['exit'], "$label: proctor check exits 0.\n" . $report);
        self::assertStringContainsString('RESULT: pass', $run['stdout'], "$label: PROCTOR passes.\n" . $report);
        self::assertStringNotContainsString('is out of date', $run['stderr'], "$label: the bake requires the newest PROCTOR line, so no update notice.\n" . $report);
    }

    /**
     * The shape baked and installed once per class run: the default answers
     * apart from Playbook, which is private on git.wayne.edu and has no
     * PROCTOR finding of its own, so the test needs no sign-in.
     */
    private static function app(string $shape): string
    {
        if (isset(self::$apps[$shape])) {
            return self::$apps[$shape];
        }
        if ('' === self::$root) {
            self::$root = sys_get_temp_dir() . '/sourdough-proctor-test-' . bin2hex(random_bytes(8));
            mkdir(self::$root, 0777, true);
        }

        $dir = self::$root . '/' . $shape;
        $generator = 'raw-vue' === $shape ? new RawVueGenerator() : new RawGenerator();
        $generator->generate($dir, 'My Cool App', [], PlaybookMode::None, true);

        // The same install the README's first step runs. The release
        // cooldown is off, as in the smoke installs: a security fix still
        // inside the app's three days must not turn this test red.
        [$exit, $output] = self::runCommand(
            ['composer', 'install', '--no-interaction', '--no-progress', '--no-scripts'],
            $dir,
            ['COMPOSER_POLICY_COOLDOWN_PERIOD' => '0'],
            900.0,
        );
        if (0 !== $exit) {
            self::markTestSkipped(sprintf('composer install failed in the %s bake (exit %d): %s', $shape, $exit, self::tail($output)));
        }

        return self::$apps[$shape] = $dir;
    }

    /**
     * Run `proctor check` the way `composer proctor` does, with the update
     * notice left on (it stays silent in CI by itself).
     *
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private static function proctor(string $app): array
    {
        $out = $app . '/../' . basename($app) . '-proctor.out';
        $err = $app . '/../' . basename($app) . '-proctor.err';
        $env = getenv();
        unset($env['WAYNE_NO_UPDATE_CHECK']);

        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, 'vendor/bin/proctor', 'check'],
            [1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']],
            $pipes,
            $app,
            $env,
        );
        if (!is_resource($process)) {
            self::fail('Could not start PROCTOR.');
        }
        $exit = self::wait($process, 600.0);

        return [
            'exit' => $exit,
            'stdout' => (string) file_get_contents($out),
            'stderr' => (string) file_get_contents($err),
        ];
    }

    /**
     * Run a command in $cwd with the current environment plus $extraEnv.
     *
     * @param list<string>          $command
     * @param array<string, string> $extraEnv
     *
     * @return array{0: int, 1: string} the exit code and the combined output
     */
    private static function runCommand(array $command, string $cwd, array $extraEnv = [], float $timeout = 120.0): array
    {
        $log = self::$root . '/' . bin2hex(random_bytes(4)) . '.log';
        $pipes = [];
        $process = proc_open(
            $command,
            [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
            $pipes,
            $cwd,
            array_merge(getenv(), $extraEnv),
        );
        if (!is_resource($process)) {
            return [127, sprintf('could not start %s', $command[0])];
        }
        $exit = self::wait($process, $timeout);

        return [$exit, (string) @file_get_contents($log)];
    }

    /**
     * Wait for a process and return its exit code; -1 when it ran past
     * $timeout seconds and was stopped.
     *
     * @param resource $process
     */
    private static function wait($process, float $timeout): int
    {
        $startedAt = microtime(true);
        $status = proc_get_status($process);
        while ($status['running']) {
            if (microtime(true) - $startedAt > $timeout) {
                proc_terminate($process);
                proc_close($process);

                return -1;
            }
            usleep(200000);
            $status = proc_get_status($process);
        }
        proc_close($process);

        return $status['exitcode'];
    }

    private static function tail(string $text, int $bytes = 800): string
    {
        return strlen($text) > $bytes ? substr($text, -$bytes) : $text;
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            if (is_file($dir) || is_link($dir)) {
                @unlink($dir);
            }

            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                self::removeDir($path);
            } else {
                @chmod($path, 0666);
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
