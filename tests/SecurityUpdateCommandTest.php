<?php

declare(strict_types=1);

namespace Waynestate\Sourdough\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Waynestate\Sourdough\Command\ComposerRunner;
use Waynestate\Sourdough\Command\SecurityUpdateCommand;

/**
 * `sourdough security-update`, the one-off cooldown bypass (D-228): audit
 * the lock, update exactly the advised packages with --no-cooldown,
 * re-audit. Composer is faked with a recording runner, so nothing here
 * touches the network or a real composer binary.
 */
final class SecurityUpdateCommandTest extends TestCase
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

    public function testADirectoryWithoutAComposerJsonIsRefused(): void
    {
        $dir = $this->makeAppDir(withComposerJson: false);
        $runner = new FakeComposerRunner();

        $tester = $this->executeCommand($dir, $runner);

        self::assertSame(2, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('composer.json', $tester->getDisplay());
        self::assertSame([], $runner->calls, 'a refused directory runs no composer at all');
    }

    public function testADirectoryWithoutALockFileIsRefused(): void
    {
        $dir = $this->makeAppDir();
        $runner = new FakeComposerRunner();

        $tester = $this->executeCommand($dir, $runner);

        self::assertSame(2, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('composer.lock', $tester->getDisplay());
        self::assertSame([], $runner->calls, 'a refused directory runs no composer at all');
    }

    public function testNoAdvisoriesExitsCleanlyWithoutAnUpdate(): void
    {
        $dir = $this->makeAppDir(lock: ['acme/a' => 'v1.0.0']);
        $runner = new FakeComposerRunner();

        $tester = $this->executeCommand($dir, $runner);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('No advisories in composer.lock', $tester->getDisplay());
        self::assertCount(1, $runner->calls, 'a clean audit updates nothing');
        self::assertSame(['composer', 'audit', '--locked', '--format=json'], $runner->commands()[0]);
    }

    public function testItUpdatesExactlyTheAdvisedPackages(): void
    {
        // acme/c is locked and unadvised: it must never appear in the
        // update, and acme/b comes first in the audit on purpose, so the
        // sorted order is the command's, not the audit's.
        $dir = $this->makeAppDir(lock: ['acme/b' => 'v2.0.0', 'acme/a' => 'v1.0.0', 'acme/c' => 'v9.9.9']);
        $runner = new FakeComposerRunner(
            advisories: ['acme/b' => [self::advisory()], 'acme/a' => [self::advisory()]],
            afterUpdate: ['acme/b' => 'v2.0.1', 'acme/a' => 'v1.0.1', 'acme/c' => 'v9.9.9'],
        );

        $tester = $this->executeCommand($dir, $runner);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame([
            ['composer', 'audit', '--locked', '--format=json'],
            ['composer', 'update', 'acme/a', 'acme/b', '--no-cooldown'],
            ['composer', 'audit', '--locked', '--format=json'],
        ], $runner->commands());
        $display = $tester->getDisplay();
        self::assertStringContainsString('v1.0.0', $display);
        self::assertStringContainsString('v1.0.1', $display);
        self::assertStringContainsString('v2.0.0', $display);
        self::assertStringContainsString('v2.0.1', $display);
        self::assertStringNotContainsString('acme/c', $display, 'the unadvised package neither moves nor shows');
        self::assertStringContainsString('Advisory list is now empty.', $display);
    }

    public function testAResolutionFailureRetriesOnceWithDependencies(): void
    {
        $dir = $this->makeAppDir(lock: ['acme/a' => 'v1.0.0']);
        $runner = new FakeComposerRunner(
            advisories: ['acme/a' => [self::advisory()]],
            afterUpdate: ['acme/a' => 'v1.0.1'],
            updateFailures: [[1, '', 'Your requirements could not be resolved to an installable set of packages.']],
        );

        $tester = $this->executeCommand($dir, $runner);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame([
            ['composer', 'audit', '--locked', '--format=json'],
            ['composer', 'update', 'acme/a', '--no-cooldown'],
            ['composer', 'update', 'acme/a', '--no-cooldown', '--with-dependencies'],
            ['composer', 'audit', '--locked', '--format=json'],
        ], $runner->commands());
        self::assertStringContainsString('retrying with --with-dependencies', $tester->getDisplay());
    }

    public function testTwoFailedUpdatesPrintComposerAndExitNonZero(): void
    {
        $dir = $this->makeAppDir(lock: ['acme/a' => 'v1.0.0']);
        $runner = new FakeComposerRunner(
            advisories: ['acme/a' => [self::advisory()]],
            updateFailures: [
                [1, '', 'first attempt: no resolution'],
                [1, '', 'second attempt: still no resolution'],
            ],
        );

        $tester = $this->executeCommand($dir, $runner);

        self::assertSame(2, $tester->getStatusCode(), $tester->getDisplay());
        self::assertCount(3, $runner->calls, 'two update attempts and no re-audit');
        self::assertStringContainsString('composer update failed:', $tester->getDisplay());
        self::assertStringContainsString('second attempt: still no resolution', $tester->getDisplay());
    }

    public function testARestlessReAuditExitsOneAndListsWhatIsLeft(): void
    {
        $dir = $this->makeAppDir(lock: ['acme/a' => 'v1.0.0']);
        $runner = new FakeComposerRunner(
            advisories: ['acme/a' => [self::advisory()]],
            remaining: ['acme/a' => [self::advisory()]],
            afterUpdate: ['acme/a' => 'v1.0.1'],
        );

        $tester = $this->executeCommand($dir, $runner);

        self::assertSame(1, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Still advised after the update: acme/a', $tester->getDisplay());
    }

    public function testADryRunPrintsTheCommandAndRunsNothingElse(): void
    {
        $dir = $this->makeAppDir(lock: ['acme/b' => 'v2.0.0', 'acme/a' => 'v1.0.0']);
        $runner = new FakeComposerRunner(advisories: ['acme/b' => [self::advisory()], 'acme/a' => [self::advisory()]]);

        $tester = $this->executeCommand($dir, $runner, ['--dry-run' => true]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertCount(1, $runner->calls, 'a dry run audits and stops');
        self::assertStringContainsString('Would run: composer update acme/a acme/b --no-cooldown', $tester->getDisplay());
        self::assertStringNotContainsString('Running:', $tester->getDisplay());
    }

    public function testTheComposerOptionNamesTheBinary(): void
    {
        $dir = $this->makeAppDir(lock: ['acme/a' => 'v1.0.0']);
        $runner = new FakeComposerRunner();

        $tester = $this->executeCommand($dir, $runner, ['--composer' => '/opt/composer']);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(['/opt/composer', 'audit', '--locked', '--format=json'], $runner->commands()[0]);
    }

    public function testComposerJsonKeepsEveryByte(): void
    {
        $dir = $this->makeAppDir(lock: ['acme/a' => 'v1.0.0']);
        $before = file_get_contents($dir . '/composer.json');
        self::assertIsString($before);
        $runner = new FakeComposerRunner(
            advisories: ['acme/a' => [self::advisory()]],
            afterUpdate: ['acme/a' => 'v1.0.1'],
        );

        $tester = $this->executeCommand($dir, $runner);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame($before, file_get_contents($dir . '/composer.json'), 'the bypass touches no policy');
    }

    public function testAnUpdateThatRewritesComposerJsonIsRestoredAndFails(): void
    {
        // A global bump-after-update config bumps the constraints while the
        // update resolves; the command must put the bytes back, say so, and
        // stop, because the new lock no longer matches the restored file.
        $dir = $this->makeAppDir(lock: ['acme/a' => 'v1.0.0']);
        $original = file_get_contents($dir . '/composer.json');
        self::assertIsString($original);
        $runner = new FakeComposerRunner(
            advisories: ['acme/a' => [self::advisory()]],
            afterUpdate: ['acme/a' => 'v1.0.1'],
            rewriteComposerJson: "{\n    \"name\": \"test/app\",\n    \"require\": {\"acme/a\": \"^1.0.1\"}\n}\n",
        );

        $tester = $this->executeCommand($dir, $runner);

        self::assertSame(2, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame($original, file_get_contents($dir . '/composer.json'), 'the bumped constraints are put back');
        self::assertStringContainsString('bump-after-update', $tester->getDisplay());
        self::assertStringContainsString('review before committing', $tester->getDisplay());
    }

    public function testAFailedUpdateThatRewritesComposerJsonStillRestoresIt(): void
    {
        $dir = $this->makeAppDir(lock: ['acme/a' => 'v1.0.0']);
        $original = file_get_contents($dir . '/composer.json');
        self::assertIsString($original);
        $runner = new FakeComposerRunner(
            advisories: ['acme/a' => [self::advisory()]],
            updateFailures: [[1, '', 'no resolution']],
            rewriteComposerJson: "{\n    \"name\": \"test/app\",\n    \"require\": {\"acme/a\": \"^1.0.1\"}\n}\n",
        );

        $tester = $this->executeCommand($dir, $runner);

        self::assertSame(2, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame($original, file_get_contents($dir . '/composer.json'), 'a failed update may have half-rewritten the file too');
        self::assertStringContainsString('bump-after-update', $tester->getDisplay());
    }

    public function testTheCliRegistersTheSecurityUpdateCommand(): void
    {
        $bin = file_get_contents(dirname(__DIR__) . '/bin/sourdough');
        self::assertIsString($bin);
        self::assertStringContainsString('$application->addCommand(new SecurityUpdateCommand());', $bin);
    }

    // Helpers.

    /**
     * @param array<string, mixed> $options
     */
    private function executeCommand(string $dir, FakeComposerRunner $runner, array $options = []): CommandTester
    {
        $tester = new CommandTester(new SecurityUpdateCommand($runner));
        $tester->execute(['dir' => $dir] + $options);

        return $tester;
    }

    /**
     * A minimal app: the fixed composer.json bytes and, when asked, a
     * composer.lock pinning the given versions.
     *
     * @param array<string, string>|null $lock package name to version
     */
    private function makeAppDir(bool $withComposerJson = true, ?array $lock = null): string
    {
        $dir = sys_get_temp_dir() . '/sourdough-security-update-test-' . bin2hex(random_bytes(8));
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;

        if ($withComposerJson) {
            file_put_contents($dir . '/composer.json', "{\n    \"name\": \"test/app\",\n    \"require\": {}\n}\n");
        }
        if (null !== $lock) {
            $packages = [];
            foreach ($lock as $name => $version) {
                $packages[] = ['name' => $name, 'version' => $version];
            }
            file_put_contents(
                $dir . '/composer.lock',
                json_encode(['packages' => $packages, 'packages-dev' => []], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            );
        }

        return $dir;
    }

    /**
     * One advisory entry, shaped like Packagist's through Composer's JSON.
     *
     * @return array<string, mixed>
     */
    private static function advisory(): array
    {
        return [
            'advisoryId' => 'PACKAGIST-SA-TEST',
            'packageName' => 'acme/a',
            'affectedVersions' => '<1.0.1',
            'title' => 'A test hole',
        ];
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
            if (is_dir($path) && !is_link($path)) {
                $this->removeDir($path);
            } else {
                @chmod($path, 0666);
                unlink($path);
            }
        }
        rmdir($dir);
    }
}

/**
 * The ComposerRunner the command stands on in these tests: it records
 * every command, answers the audits from its constructor, plays queued
 * failures for the updates, rewrites the fixture lock on a successful
 * update, the way the real binary would, and can overwrite composer.json
 * on every update attempt, standing in for a global bump-after-update
 * config that bumps constraints mid-resolution.
 */
final class FakeComposerRunner implements ComposerRunner
{
    /** @var list<array{command: list<string>, cwd: string|null}> */
    public array $calls = [];

    /** @var list<array{int, string, string}> */
    private array $updateFailures;

    private int $audits = 0;

    /**
     * @param array<string, list<mixed>> $advisories what the first audit finds
     * @param array<string, list<mixed>> $remaining what the re-audit finds
     * @param array<string, string>|null $afterUpdate the lock a successful update writes
     * @param list<array{int, string, string}> $updateFailures queued non-zero update results
     * @param string|null $rewriteComposerJson bytes written over composer.json on every update attempt, standing in for a global bump-after-update config
     */
    public function __construct(
        private readonly array $advisories = [],
        private readonly array $remaining = [],
        private readonly ?array $afterUpdate = null,
        array $updateFailures = [],
        private readonly ?string $rewriteComposerJson = null,
    ) {
        $this->updateFailures = $updateFailures;
    }

    /**
     * The recorded commands, binary first, in the order they ran.
     *
     * @return list<list<string>>
     */
    public function commands(): array
    {
        return array_map(static fn(array $call): array => $call['command'], $this->calls);
    }

    public function run(array $command, ?string $cwd = null): array
    {
        $this->calls[] = ['command' => $command, 'cwd' => $cwd];

        if ('audit' === ($command[1] ?? null)) {
            $this->audits++;
            $advisories = 1 === $this->audits ? $this->advisories : $this->remaining;

            return [0 === count($advisories) ? 0 : 1, (string) json_encode(['advisories' => $advisories]), ''];
        }

        if ('update' === ($command[1] ?? null)) {
            if (null !== $this->rewriteComposerJson && null !== $cwd) {
                file_put_contents($cwd . '/composer.json', $this->rewriteComposerJson);
            }
            $failure = array_shift($this->updateFailures);
            if (null !== $failure) {
                return $failure;
            }
            if (null !== $this->afterUpdate && null !== $cwd) {
                $this->writeLock($cwd);
            }

            return [0, 'Updating dependencies', ''];
        }

        throw new \RuntimeException('unexpected composer command: ' . implode(' ', $command));
    }

    private function writeLock(string $cwd): void
    {
        $packages = [];
        foreach ($this->afterUpdate ?? [] as $name => $version) {
            $packages[] = ['name' => $name, 'version' => $version];
        }
        file_put_contents(
            $cwd . '/composer.lock',
            json_encode(['packages' => $packages, 'packages-dev' => []], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );
    }
}
