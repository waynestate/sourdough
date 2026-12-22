<?php

declare(strict_types=1);

namespace Waynestate\Sourdough\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Waynestate\Sourdough\Generator\GeneratorSupport;
use Waynestate\Sourdough\Generator\RawGenerator;
use Waynestate\Sourdough\Generator\RawVueGenerator;
use Waynestate\Sourdough\PlaybookMode;

/**
 * Every raw shape ships the composer.lock that goes with its composer.json
 * (the npm deal, TemplateNpmLockTest, for Composer), so a freshly baked app
 * installs from the lock instead of resolving fresh. Fresh resolution is
 * where the three-day release cooldown bites: on the days after a security
 * release, every older version of the flagged package is advisory-blocked
 * and the fixed one is still cooling down, so nothing is installable and
 * the app's first `composer install` fails. The template ships one lock per
 * combination a bake can produce (Playbook required or not, ADVISOR on or
 * off), because a lock must name exactly the packages its composer.json
 * asks for: composer.lock, composer.playbook.lock for the default Require
 * bake, and the no-advisor twins of both.
 *
 * scripts/refresh-template-locks.sh rewrites all four locks after a
 * composer.json edit; the CI job refresh-template-locks runs it on schedule.
 */
final class TemplateLockTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    /** @var bool|null whether `composer --version` ran here */
    private static ?bool $composerAvailable = null;

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDir($dir);
        }
        $this->tempDirs = [];
    }

    /** @return iterable<string, array{string}> */
    public static function shapes(): iterable
    {
        yield 'raw' => ['raw'];
        yield 'raw-vue' => ['raw-vue'];
    }

    /**
     * One lock per combination a bake can produce, and each lock names
     * exactly the packages that combination asks for: Playbook only in the
     * playbook locks, ADVISOR only in the advisor locks.
     */
    #[DataProvider('shapes')]
    public function testTheShapeShipsAllFourLocks(string $shape): void
    {
        foreach ([
            'composer.lock' => ['playbook' => false, 'advisor' => true],
            'composer.playbook.lock' => ['playbook' => true, 'advisor' => true],
            'composer.no-advisor.lock' => ['playbook' => false, 'advisor' => false],
            'composer.playbook.no-advisor.lock' => ['playbook' => true, 'advisor' => false],
        ] as $file => $want) {
            $path = dirname(__DIR__) . '/templates/' . $shape . '/' . $file;
            self::assertFileExists($path, "$shape ships $file");

            $lock = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) ($lock['content-hash'] ?? ''), "$shape/$file carries a content-hash");
            self::assertIsArray($lock['packages'] ?? null, "$shape/$file lists its packages");
            self::assertGreaterThan(1, count($lock['packages']), "$shape/$file is not empty");
            // A placeholder left in the lock would survive into every bake.
            self::assertStringNotContainsString('{{app_', (string) file_get_contents($path), "$shape/$file holds no template placeholders");

            $names = array_merge(array_column($lock['packages'], 'name'), array_column($lock['packages-dev'] ?? [], 'name'));
            if ($want['playbook']) {
                self::assertContains(RawGenerator::PLAYBOOK_PACKAGE, $names, "$shape/$file locks Playbook");
            } else {
                self::assertNotContains(RawGenerator::PLAYBOOK_PACKAGE, $names, "$shape/$file locks no Playbook");
            }
            if ($want['advisor']) {
                self::assertContains(RawGenerator::ADVISOR_PACKAGE, $names, "$shape/$file locks ADVISOR");
            } else {
                self::assertNotContains(RawGenerator::ADVISOR_PACKAGE, $names, "$shape/$file locks no ADVISOR");
            }
        }
    }

    /**
     * Bake the shape for every combination a bake can produce and hold the
     * seeded lock to what a newcomer's machine will do with it: composer
     * validate agrees with the baked composer.json (the content-hash
     * matches), the lock is the one for that combination (Playbook only in
     * Require mode, ADVISOR only when the bake kept it), and a plain
     * install takes the lock as it is, no "Updating dependencies" step.
     * Both checks are local-only, so they run offline.
     */
    #[DataProvider('shapes')]
    public function testTheBakedAppInstallsFromTheSeededLock(string $shape): void
    {
        $this->requireComposer();

        foreach ([PlaybookMode::Require, PlaybookMode::None] as $mode) {
            foreach ([true, false] as $advisor) {
                $target = $this->makeTempDir();
                $this->bake($shape, $target, $mode, $advisor);
                $label = sprintf('%s/%s/advisor=%d', $shape, $mode->value, (int) $advisor);

                self::assertFileExists($target . '/composer.lock', "$label: the bake ships composer.lock");
                foreach (['composer.playbook.lock', 'composer.no-advisor.lock', 'composer.playbook.no-advisor.lock'] as $leftover) {
                    self::assertFileDoesNotExist($target . '/' . $leftover, "$label: the unchosen lock $leftover does not survive the bake");
                }

                $manifest = json_decode((string) file_get_contents($target . '/.sourdough/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
                self::assertSame('seeded', $manifest['files']['composer.lock']['class'] ?? null, "$label: the manifest seeds the lock");

                [$exit, $output] = self::runComposer(['validate', '--no-check-publish'], $target);
                self::assertSame(0, $exit, "$label: composer validate agrees with the baked composer.json.\n$output");

                $locked = json_decode((string) file_get_contents($target . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
                $names = array_merge(array_column($locked['packages'] ?? [], 'name'), array_column($locked['packages-dev'] ?? [], 'name'));
                if (PlaybookMode::Require === $mode) {
                    self::assertContains(RawGenerator::PLAYBOOK_PACKAGE, $names, "$label: Playbook is locked");
                } else {
                    self::assertNotContains(RawGenerator::PLAYBOOK_PACKAGE, $names, "$label: Playbook is not locked");
                }
                if ($advisor) {
                    self::assertContains(RawGenerator::ADVISOR_PACKAGE, $names, "$label: ADVISOR is locked");
                } else {
                    self::assertNotContains(RawGenerator::ADVISOR_PACKAGE, $names, "$label: ADVISOR is not locked");
                }

                [$exit, $output] = self::runComposer(['install', '--dry-run', '--no-interaction', '--no-progress'], $target);
                $output = self::plain($output);
                self::assertSame(0, $exit, "$label: composer install --dry-run succeeds.\n$output");
                self::assertStringContainsString('Installing dependencies from lock file', $output, "$label: the install takes the lock as it is.\n$output");
                self::assertStringNotContainsString('Updating dependencies', $output, "$label: the install resolves nothing fresh.\n$output");
            }
        }
    }

    /**
     * The committed locks audit clean, the way the stack's composer-audit
     * gate will check them. Needs the network for the advisory database;
     * offline, the test says so and skips.
     */
    #[DataProvider('shapes')]
    public function testTheTemplateLocksAuditClean(string $shape): void
    {
        $this->requireComposer();

        foreach ([
            'composer.lock' => ['playbook' => false, 'advisor' => true],
            'composer.playbook.lock' => ['playbook' => true, 'advisor' => true],
            'composer.no-advisor.lock' => ['playbook' => false, 'advisor' => false],
            'composer.playbook.no-advisor.lock' => ['playbook' => true, 'advisor' => false],
        ] as $file => $want) {
            $scratch = $this->makeTempDir();
            // The template's own name carries a placeholder, which Composer
            // refuses to parse; swap in a valid one for the audit alone and
            // shape require the way this variant's composer.json reads.
            $decoded = json_decode(str_replace('wsu/{{app_slug}}', 'wsu/template-app', (string) file_get_contents(self::templateDir($shape) . '/composer.json')), true, 512, JSON_THROW_ON_ERROR);
            if ($want['playbook']) {
                $decoded['repositories'] = [['type' => 'git', 'url' => RawGenerator::PLAYBOOK_REPO_URL]];
                $decoded['require'][RawGenerator::PLAYBOOK_PACKAGE] = RawGenerator::PLAYBOOK_VERSION;
            }
            if (!$want['advisor']) {
                unset($decoded['require-dev'][RawGenerator::ADVISOR_PACKAGE]);
            }
            self::assertNotSame('', file_put_contents($scratch . '/composer.json', (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)));
            self::assertNotSame('', file_put_contents($scratch . '/composer.lock', (string) file_get_contents(dirname(__DIR__) . '/templates/' . $shape . '/' . $file)));

            [$exit, $output] = self::runComposer(['audit', '--locked'], $scratch, 180.0);
            if (0 !== $exit && self::isNetworkError($output)) {
                self::markTestSkipped(sprintf('composer audit needs the advisory database and the network is unreachable (%s).', self::plain(trim($output))));
            }
            self::assertSame(0, $exit, sprintf('%s/%s audits clean.', $shape, $file) . "\n" . $output);
        }
    }

    /**
     * The hash helpers work on a scratch copy: the refresh rewrites only
     * the content-hash field, and the new hash is the md5 of the ksorted
     * relevant keys, computed here independently of GeneratorSupport.
     */
    public function testRefreshLockContentHashRewritesOnlyTheHashField(): void
    {
        $scratch = $this->makeTempDir();
        $template = dirname(__DIR__) . '/templates/raw';
        self::assertNotSame('', file_put_contents($scratch . '/composer.json', (string) file_get_contents($template . '/composer.json')));
        $original = (string) file_get_contents($template . '/composer.lock');
        self::assertNotSame('', file_put_contents($scratch . '/composer.lock', $original));

        // Rename the app the way a bake does, then refresh the lock.
        $renamed = str_replace('wsu/{{app_slug}}', 'wsu/my-cool-app', (string) file_get_contents($scratch . '/composer.json'));
        self::assertNotSame('', file_put_contents($scratch . '/composer.json', $renamed));
        GeneratorSupport::refreshLockContentHash($scratch . '/composer.lock', $scratch . '/composer.json');

        $refreshed = (string) file_get_contents($scratch . '/composer.lock');
        self::assertNotSame($original, $refreshed, 'the refresh changed the lock');
        self::assertSame(1, substr_count($refreshed, '"content-hash": '), 'exactly one content-hash field');
        self::assertSame(
            self::expectedHash(json_decode($renamed, true)),
            json_decode($refreshed, true)['content-hash'],
            'the refreshed hash is the md5 of the ksorted relevant keys',
        );
        // Everything Composer wrote outside the hash field stays byte-for-byte.
        $strip = static fn(string $s): string => preg_replace('/"content-hash": "[a-f0-9]{32}"/', '"content-hash": ""', $s) ?? '';
        self::assertSame($strip($original), $strip($refreshed), 'only the hash digits changed');
    }

    private function bake(string $shape, string $target, PlaybookMode $mode, bool $advisor = true): void
    {
        $generator = 'raw-vue' === $shape ? new RawVueGenerator() : new RawGenerator();
        $generator->generate($target, 'My Cool App', [], $mode, $advisor);
    }

    /**
     * The template dir the shape bakes from: raw-vue overlays templates/raw,
     * so its composer.json is raw's.
     */
    private static function templateDir(string $shape): string
    {
        return dirname(__DIR__) . '/templates/' . ('raw-vue' === $shape ? 'raw' : $shape);
    }

    private function requireComposer(): void
    {
        if (null === self::$composerAvailable) {
            self::$composerAvailable = null !== self::composerBinary();
        }
        if (!self::$composerAvailable) {
            self::markTestSkipped('composer is not on PATH; skipping the seeded-lock checks.');
        }
    }

    /**
     * The composer executable on PATH, or null. The stack's images install
     * Composer as an extensionless phar, which proc_open starts directly; a
     * desktop Windows puts composer.bat on PATH instead, and CreateProcess
     * only finds it by its full path.
     */
    private static function composerBinary(): ?string
    {
        $names = '\\' === DIRECTORY_SEPARATOR ? ['composer.exe', 'composer.bat', 'composer.cmd', 'composer'] : ['composer'];
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            $dir = trim($dir, "\" \t");
            if ('' === $dir) {
                continue;
            }
            foreach ($names as $name) {
                $candidate = rtrim($dir, '\\/') . '/' . $name;
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Run `composer` in $cwd and return the exit code and the combined
     * output. A command that cannot start reports 127.
     *
     * @param list<string> $args
     * @return array{0: int, 1: string}
     */
    private static function runComposer(array $args, string $cwd, float $timeout = 60.0): array
    {
        $binary = self::composerBinary();
        if (null === $binary) {
            return [127, 'composer is not on PATH'];
        }
        $log = sys_get_temp_dir() . '/sourdough-test-composer-' . bin2hex(random_bytes(4)) . '.log';
        $pipes = [];
        $process = proc_open(
            array_merge([$binary], $args),
            [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
            $pipes,
            $cwd,
            getenv(),
        );
        if (!is_resource($process)) {
            return [127, 'could not start composer'];
        }
        $startedAt = microtime(true);
        $status = proc_get_status($process);
        while ($status['running']) {
            if (microtime(true) - $startedAt > $timeout) {
                proc_terminate($process);
                proc_close($process);

                return [-1, (string) @file_get_contents($log)];
            }
            usleep(200000);
            $status = proc_get_status($process);
        }
        proc_close($process);
        $output = (string) @file_get_contents($log);
        @unlink($log);

        return [$status['exitcode'], $output];
    }

    /**
     * Whether a failed composer run died on the network rather than on the
     * lock: the signatures Composer prints when it cannot reach packagist
     * or the advisory database.
     */
    private static function isNetworkError(string $output): bool
    {
        return 1 === preg_match(
            '/Could not resolve host|seems to be unreachable|Connection timed out|failed to (?:connect|open stream)|Network is unreachable|SSL certificate/i',
            self::plain($output),
        );
    }

    /** Strip ANSI color codes so assertions read the words, not the paint. */
    private static function plain(string $output): string
    {
        return (string) preg_replace('/\x1b\[[0-9;]*m/', '', $output);
    }

    /**
     * The content-hash Composer 2.11 stores for a composer.json, computed
     * here from the documented key list so the test does not lean on the
     * helper it checks.
     *
     * @param array<string, mixed> $composer
     */
    private static function expectedHash(array $composer): string
    {
        $keys = ['name', 'version', 'require', 'require-dev', 'conflict', 'replace', 'provide', 'minimum-stability', 'prefer-stable', 'repositories', 'extra'];
        $relevant = [];
        foreach (array_intersect($keys, array_keys($composer)) as $key) {
            $relevant[$key] = $composer[$key];
        }
        if (isset($composer['config']['platform'])) {
            $relevant['config']['platform'] = $composer['config']['platform'];
        }
        if (isset($composer['config']['policy'])) {
            $relevant['config']['policy'] = $composer['config']['policy'];
        }
        ksort($relevant);

        return hash('md5', (string) json_encode($relevant));
    }

    private function makeTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/sourdough-test-' . bin2hex(random_bytes(8));
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;

        return $dir;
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
