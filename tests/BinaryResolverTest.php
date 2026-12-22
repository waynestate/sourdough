<?php

declare(strict_types=1);

namespace Waynestate\Sourdough\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Waynestate\Sourdough\BinaryResolver;

/**
 * The Windows proc_open fix, exercised on any machine: the OS family and
 * the file lookup are injected, so the tests run the Windows path on Linux.
 */
final class BinaryResolverTest extends TestCase
{
    /** @var list<string> the files the fake machine has */
    private array $files = [];

    /**
     * A resolver whose machine reports $os and holds the files listed so
     * far. File lookups are case-insensitive on a "Windows" machine, the
     * way the real one is (PATHEXT carries uppercase extensions).
     *
     * @param list<string> $files
     */
    private function resolver(string $os, array $files = []): BinaryResolver
    {
        $this->files = $files;
        $windows = 'Windows' === $os;

        return new BinaryResolver(
            static fn(): string => $os,
            function (string $path) use ($windows): bool {
                if (!$windows) {
                    return in_array($path, $this->files, true);
                }

                foreach ($this->files as $file) {
                    if (strcasecmp($file, $path) === 0) {
                        return true;
                    }
                }

                return false;
            },
        );
    }

    public function testItLeavesEveryCommandUntouchedOffWindows(): void
    {
        $resolver = $this->resolver('Linux', ['C:\\bin\\composer.bat']);
        $env = ['PATH' => 'C:\\bin', 'PATHEXT' => '.BAT'];

        self::assertSame(['composer', 'install'], $resolver->resolve(['composer', 'install'], $env));
        self::assertSame(['git', 'ls-remote'], $resolver->resolve(['git', 'ls-remote'], $env));
    }

    public function testItFindsAnExeOnPathAndKeepsTheArgumentArray(): void
    {
        $resolver = $this->resolver('Windows', ['C:\\bin\\composer.exe']);

        $resolved = $resolver->resolve(
            ['composer', 'install', '--no-interaction'],
            ['PATH' => 'C:\\bin', 'PATHEXT' => '.com;.exe'],
        );

        self::assertSame(['C:\\bin\\composer.exe', 'install', '--no-interaction'], $resolved);
    }

    public function testItUsesTheDefaultPathextWhenNoneIsSet(): void
    {
        // The default order is .COM;.EXE;.BAT;.CMD, so the .exe wins even
        // though the candidate comes back in PATHEXT's own casing.
        $resolver = $this->resolver('Windows', ['C:\\bin\\composer.bat', 'C:\\bin\\composer.exe']);

        $resolved = $resolver->resolve(['composer'], ['PATH' => 'C:\\bin']);

        self::assertIsArray($resolved);
        self::assertSame('c:\\bin\\composer.exe', strtolower((string) $resolved[0]));
    }

    public function testItRunsABatchFileThroughCmdWithQuotedPath(): void
    {
        $resolver = $this->resolver('Windows', ['C:\\Program Files\\Composer\\composer.bat']);

        $resolved = $resolver->resolve(
            ['composer', 'install'],
            ['PATH' => 'C:\\Program Files\\Composer', 'PATHEXT' => '.bat'],
        );

        self::assertSame(
            'cmd.exe /d /s /c ""C:\Program Files\Composer\composer.bat" install"',
            $resolved,
        );
    }

    public function testItQuotesArgumentsThatCarrySpaces(): void
    {
        $resolver = $this->resolver('Windows', ['C:\\bin\\composer.bat']);
        $env = ['PATH' => 'C:\\bin', 'PATHEXT' => '.bat'];

        $resolved = $resolver->resolve(
            ['composer', 'update', 'waynestate/advisor', '--with "quoted arg"'],
            $env,
        );

        self::assertSame(
            "cmd.exe /d /s /c \"\"C:\\bin\\composer.bat\" update waynestate/advisor \"--with \\\"quoted arg\\\"\"\"",
            $resolved,
        );
    }

    public function testItQuotesArgumentsWithCmdMetacharacters(): void
    {
        $resolver = $this->resolver('Windows', ['C:\\bin\\composer.bat']);

        // A bare "&" would split the command line; quoted, it survives.
        self::assertSame(
            'cmd.exe /d /s /c ""C:\bin\composer.bat" "a&b""',
            $resolver->resolve(['composer', 'a&b'], ['PATH' => 'C:\\bin', 'PATHEXT' => '.bat']),
        );
    }

    public function testItEscapesATrailingBackslashSoItCannotEscapeTheClosingQuote(): void
    {
        $resolver = $this->resolver('Windows', ['C:\\bin\\composer.bat']);

        self::assertSame(
            "cmd.exe /d /s /c \"\"C:\\bin\\composer.bat\" \"C:\\end\\\\\"\"",
            $resolver->resolve(['composer', 'C:\\end\\'], ['PATH' => 'C:\\bin', 'PATHEXT' => '.bat']),
        );
    }

    public function testPathextOrderDecidesWhichMatchWins(): void
    {
        $resolver = $this->resolver(
            'Windows',
            ['C:\\bin\\composer.bat', 'C:\\bin\\composer.exe'],
        );

        // A custom order flips the winner from the .exe to the .bat.
        $flipped = $resolver->resolve(['composer'], ['PATH' => 'C:\\bin', 'PATHEXT' => '.bat;.exe']);
        self::assertSame('cmd.exe /d /s /c ""C:\bin\composer.bat""', $flipped);
    }

    public function testPathOrderDecidesWhichDirectoryWins(): void
    {
        $resolver = $this->resolver(
            'Windows',
            ['C:\\first\\composer.bat', 'C:\\second\\composer.exe'],
        );

        self::assertSame(
            'cmd.exe /d /s /c ""C:\first\composer.bat""',
            $resolver->resolve(['composer'], ['PATH' => 'C:\\first;C:\\second', 'PATHEXT' => '.bat']),
        );

        self::assertSame(
            ['C:\\second\\composer.exe'],
            $resolver->resolve(['composer'], ['PATH' => 'C:\\second;C:\\first', 'PATHEXT' => '.exe']),
        );
    }

    public function testItLeavesTheCommandAloneWhenNothingMatches(): void
    {
        $resolver = $this->resolver('Windows', ['C:\\bin\\other.exe']);

        self::assertSame(['composer'], $resolver->resolve(['composer'], ['PATH' => 'C:\\bin']));
        self::assertSame(['composer'], $resolver->resolve(['composer'], ['PATH' => '']));
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     */
    #[DataProvider('alreadyResolved')]
    public function testItLeavesCommandsThatAlreadyResolveUntouched(array $command, array $env): void
    {
        $resolver = $this->resolver('Windows', ['C:\\bin\\composer.bat']);

        self::assertSame($command, $resolver->resolve($command, $env));
    }

    /**
     * @return iterable<string, array{list<string>, array<string, string>}>
     */
    public static function alreadyResolved(): iterable
    {
        yield 'an explicit extension' => [['composer.phar', 'install'], ['PATH' => 'C:\\bin']];
        yield 'a path separator' => [['C:\\tools\\composer', 'install'], ['PATH' => 'C:\\bin']];
        yield 'a relative path' => [['vendor\\bin\\composer', 'install'], ['PATH' => 'C:\\bin']];
        yield 'an empty name' => [['', 'install'], ['PATH' => 'C:\\bin']];
        yield 'an empty command' => [[], ['PATH' => 'C:\\bin']];
    }

    public function testItReadsEnvironmentKeysCaseInsensitively(): void
    {
        $resolver = $this->resolver('Windows', ['C:\\bin\\composer.bat']);

        self::assertSame(
            'cmd.exe /d /s /c ""C:\bin\composer.bat""',
            $resolver->resolve(['composer'], ['path' => 'C:\\bin', 'PATHEXT' => '.bat']),
        );
    }

    public function testItNormalizesForwardSlashesInPathEntries(): void
    {
        $resolver = $this->resolver('Windows', ['C:\\bin\\composer.exe']);

        self::assertSame(
            ['C:\\bin\\composer.exe'],
            $resolver->resolve(['composer'], ['PATH' => 'C:/bin', 'PATHEXT' => '.exe']),
        );
    }

    public function testEmptyEntriesAndWhitespaceAreSkipped(): void
    {
        $resolver = $this->resolver('Windows', ['C:\\bin\\composer.bat']);

        self::assertSame(
            'cmd.exe /d /s /c ""C:\bin\composer.bat""',
            $resolver->resolve(['composer'], ['PATH' => '; C:\\bin ;; ', 'PATHEXT' => '; .bat ;']),
        );
    }
}
