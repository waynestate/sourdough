<?php

declare(strict_types=1);

namespace Waynestate\Sourdough\Tests;

use PHPUnit\Framework\TestCase;
use Waynestate\Sourdough\Generator\GeneratorSupport;

final class GeneratorSupportTest extends TestCase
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

    public function testInstallsTheLaravelFlavourFilesFromTheSquireCopy(): void
    {
        $target = $this->makeTempDir();

        (new GeneratorSupport())->installSquireFiles($target, 'laravel');

        $decoded = json_decode((string) file_get_contents(__DIR__ . '/../templates/squire/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || !is_array($decoded['files'] ?? null)) {
            self::fail('templates/squire/manifest.json must list its files');
        }

        $installed = 0;
        foreach ($decoded['files'] as $key => $entry) {
            if (!is_string($key) || !str_starts_with($key, 'laravel/')) {
                continue;
            }
            $path = substr($key, strlen('laravel/'));
            if (in_array($path, GeneratorSupport::NO_LONGER_SHIPPED, true)) {
                continue;
            }
            $installed++;

            $file = $target . '/' . $path;

            // The file is installed at its flavour path, as-is.
            self::assertFileExists($file, $path);
            self::assertSame(
                (string) file_get_contents(__DIR__ . '/../templates/squire/laravel/' . $path),
                (string) file_get_contents($file),
                $path,
            );

            // The executable bit comes from the manifest's mode. This needs
            // a Unix filesystem; the test suite runs in Docker.
            $mode = 0644;
            if (is_array($entry) && isset($entry['mode'])) {
                $mode = intval((string) $entry['mode'], 8);
            }
            self::assertSame(0 !== ($mode & 0100), 0 !== (fileperms($file) & 0100), $path);
        }

        // Whatever the copy's manifest still lists, the kit's
        // local-running files never land in a generated app.
        foreach (GeneratorSupport::NO_LONGER_SHIPPED as $path) {
            self::assertFileDoesNotExist($target . '/' . $path, $path);
        }

        self::assertGreaterThan(0, $installed, 'the laravel flavour must install at least one file');
    }

    public function testLaravelFlavourExecutableBitsMatchTheManifest(): void
    {
        $target = $this->makeTempDir();

        (new GeneratorSupport())->installSquireFiles($target, 'laravel');

        // Spot checks straight from the manifest: the 755 files are
        // executable, the 644 files are not.
        foreach ([
            'build.sh',
            'deployments/001-first-release.sh',
            'scripts/release.sh',
            '.squire/fallback/citadel-apache-entrypoint',
            '.squire/fallback/citadel-deploy',
        ] as $path) {
            self::assertNotSame(0, fileperms($target . '/' . $path) & 0111, $path . ' should be executable');
        }

        foreach ([
            'health.php',
            '.squire/Dockerfile',
        ] as $path) {
            self::assertSame(0, fileperms($target . '/' . $path) & 0111, $path . ' should not be executable');
        }

        // The 0.12.0 kit no longer ships the parity scripts, the compose
        // file or the env example; Parity reads the app itself now.
        foreach ([
            'scripts/parity.sh',
            'scripts/parity.ps1',
            'docker-compose.squire.yml',
            '.env.squire.example',
            '.squire/haproxy.cfg',
        ] as $path) {
            self::assertFileDoesNotExist($target . '/' . $path, $path);
        }
    }

    /**
     * The kit install leaves the record `squire init` would: Squire's
     * manifest shape (version, target, groups, php, files by hash), so
     * Squire and PROCTOR both read the kit files as Squire's.
     */
    public function testRecordsTheInstalledKitInSquireJson(): void
    {
        $target = $this->makeTempDir();
        // The raw template's own front controller is already there, so the
        // kit's appMayOwn copy is skipped and must not be recorded.
        mkdir($target . '/public', 0777, true);
        file_put_contents($target . '/public/index.php', "<?php\n");

        (new GeneratorSupport())->installSquireFiles($target, 'raw');

        $raw = (string) file_get_contents($target . '/.squire.json');
        self::assertStringEndsWith("}\n", $raw);
        $record = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $kit = json_decode((string) file_get_contents(__DIR__ . '/../templates/squire/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($record);
        self::assertIsArray($kit);
        self::assertSame(['squire', 'version', 'target', 'groups', 'php', 'files'], array_keys($record));
        self::assertSame($kit['version'], $record['version']);
        self::assertSame('raw', $record['target']);
        self::assertSame(['release', 'images'], $record['groups']);
        self::assertSame('8.6r1', $record['php'], 'the line the copy names in .squire/Dockerfile');

        $files = $record['files'];
        self::assertIsArray($files);
        self::assertArrayHasKey('scripts/release.sh', $files);
        self::assertArrayNotHasKey('public/index.php', $files, 'the app\'s own file is not Squire\'s');
        self::assertArrayHasKey('public/.htaccess', $files, 'an appMayOwn file Squire did write is recorded');
        $sorted = $files;
        ksort($sorted);
        self::assertSame($sorted, $files, 'files are sorted, as Squire writes them');
        $kitFiles = $kit['files'];
        self::assertIsArray($kitFiles);
        foreach ($files as $path => $hash) {
            $entry = $kitFiles['raw/' . $path] ?? null;
            self::assertIsArray($entry, $path);
            self::assertSame($entry['sha256'], $hash, $path . ': the hash Squire exported');
        }
    }

    public function testLeavesAnExistingSquireRecordAlone(): void
    {
        $target = $this->makeTempDir();
        file_put_contents($target . '/.squire.json', "{\"target\": \"raw\", \"files\": {}}\n");

        (new GeneratorSupport())->installSquireFiles($target, 'raw');

        self::assertSame("{\"target\": \"raw\", \"files\": {}}\n", (string) file_get_contents($target . '/.squire.json'));
    }

    public function testInstallsTheVueNpmrcWhenTheTargetHasNone(): void
    {
        $target = $this->makeTempDir();

        (new GeneratorSupport())->installNpmrc($target);

        // The file arrives as-is from Squire's vue layer, cooldown included.
        self::assertFileExists($target . '/.npmrc');
        self::assertSame(
            (string) file_get_contents(__DIR__ . '/../templates/squire/vue/.npmrc'),
            (string) file_get_contents($target . '/.npmrc'),
        );
        self::assertStringContainsString('min-release-age=1', (string) file_get_contents($target . '/.npmrc'));
    }

    public function testMergesTheCooldownIntoAnExistingNpmrc(): void
    {
        $target = $this->makeTempDir();
        // No trailing newline on purpose: the merge must keep the file
        // readable and add the line on its own.
        file_put_contents($target . '/.npmrc', 'fund=false');

        (new GeneratorSupport())->installNpmrc($target);

        // The app's own line survives, and the cooldown lands once, after it.
        self::assertSame("fund=false\nmin-release-age=1\n", (string) file_get_contents($target . '/.npmrc'));
    }

    public function testLeavesAnExistingNpmrcThatAlreadySetsTheCooldown(): void
    {
        $target = $this->makeTempDir();
        $existing = "# the app's own cooldown\nmin-release-age=0\n";
        file_put_contents($target . '/.npmrc', $existing);

        (new GeneratorSupport())->installNpmrc($target);

        // The app's value wins; nothing is appended or rewritten.
        self::assertSame($existing, (string) file_get_contents($target . '/.npmrc'));
    }

    public function testMissingVueNpmrcInTheSquireCopyThrows(): void
    {
        $squire = $this->makeTempDir();
        $target = $this->makeTempDir();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('does not exist');

        (new GeneratorSupport($squire))->installNpmrc($target);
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
