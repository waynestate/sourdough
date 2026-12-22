<?php

declare(strict_types=1);

namespace Waynestate\Sourdough;

/**
 * Resolves a bare command name to something proc_open can start on Windows.
 *
 * proc_open's array form hands the binary straight to CreateProcess, and
 * CreateProcess only resolves names that carry an extension: a desktop
 * Windows installs Composer as composer.bat or composer.cmd beside PATH,
 * so a bare "composer" starts nothing there (the stack's images install an
 * extensionless phar, which is why this never bit in CI). On Windows, when
 * the binary has neither a path separator nor an extension, this searches
 * PATH with PATHEXT the way the OS does, first match wins: an .exe or .com
 * comes back as an argument array with the full path, and a .bat or .cmd
 * comes back as one command line run through cmd.exe /d /s /c, because a
 * batch file needs a shell. Every other case (another operating system, a
 * path, an explicit extension, no match) comes back unchanged, so the
 * caller's own not-found handling applies.
 *
 * The OS check and the file lookup are injectable closures, so the tests
 * exercise the Windows path on any machine.
 */
final class BinaryResolver
{
    /** @var \Closure(): (string|null) */
    private \Closure $osFamily;

    /** @var \Closure(string): bool */
    private \Closure $fileExists;

    /**
     * @param \Closure(): (string|null)|null $osFamily   the operating system family; PHP_OS_FAMILY by default
     * @param \Closure(string): bool|null      $fileExists whether a path is a file; is_file() by default
     */
    public function __construct(?\Closure $osFamily = null, ?\Closure $fileExists = null)
    {
        $this->osFamily = $osFamily ?? static fn(): string => PHP_OS_FAMILY;
        $this->fileExists = $fileExists ?? static fn(string $path): bool => is_file($path);
    }

    /**
     * What proc_open should start for $command under $env.
     *
     * @param list<string> $command
     * @param array<string, mixed>|null $env  the process environment; the real one when null
     *
     * @return list<string>|string  an argument array, or one command line for cmd.exe
     */
    public function resolve(array $command, ?array $env = null): array|string
    {
        if ([] === $command || '' === $command[0]) {
            return $command;
        }

        $binary = $command[0];
        if ('Windows' !== (string) ($this->osFamily)()) {
            return $command;
        }
        // A path separator or an extension already resolves on Windows.
        if (strpbrk($binary, '/\\') !== false || str_contains($binary, '.')) {
            return $command;
        }

        $env ??= getenv();
        $lower = [];
        foreach ($env as $key => $value) {
            if (is_string($value)) {
                $lower[strtolower($key)] = $value;
            }
        }
        $path = $lower['path'] ?? '';
        $pathext = $lower['pathext'] ?? '.COM;.EXE;.BAT;.CMD';

        foreach (self::splitList($path) as $dir) {
            foreach (self::splitList($pathext) as $ext) {
                $candidate = rtrim(str_replace('/', '\\', $dir), '\\') . '\\' . $binary . $ext;
                if (!($this->fileExists)($candidate)) {
                    continue;
                }
                if (in_array(strtolower($ext), ['.bat', '.cmd'], true)) {
                    return self::cmdLine($candidate, array_slice($command, 1));
                }

                return array_merge([$candidate], array_slice($command, 1));
            }
        }

        return $command;
    }

    /**
     * Split a PATH or PATHEXT value into its entries.
     *
     * @return list<string>
     */
    private static function splitList(string $value): array
    {
        $entries = [];
        foreach (explode(';', $value) as $entry) {
            $entry = trim($entry, " \t\"");
            if ('' !== $entry) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * The command line that runs $path (a .bat or .cmd) through cmd.exe.
     *
     * /d skips AUTOEXEC.BAT, and /s makes cmd strip exactly the outer quote
     * pair of the wrapped payload, so the quoted path survives to the batch
     * file. The path is always quoted (PATH entries may carry spaces); each
     * argument is quoted only when it carries a space, tab or a cmd
     * metacharacter, with embedded quotes escaped per the Windows
     * command-line rules.
     *
     * @param list<string> $args
     */
    private static function cmdLine(string $path, array $args): string
    {
        $parts = ['"' . $path . '"'];
        foreach ($args as $arg) {
            $arg = (string) $arg;
            // Quote anything cmd would split or reinterpret, plus a token
            // that ends in a backslash: left bare, it would escape the
            // payload's closing quote.
            if (preg_match('/[ \t"&|<>^]/', $arg) !== 1 && !str_ends_with($arg, '\\')) {
                $parts[] = $arg;
                continue;
            }

            $parts[] = '"' . self::escapeQuoted($arg) . '"';
        }

        return 'cmd.exe /d /s /c "' . implode(' ', $parts) . '"';
    }

    /**
     * Escape a token that is about to be wrapped in double quotes, so the
     * target receives it verbatim: a backslash run directly before a quote
     * is doubled (each pair stays one literal backslash) and the quote gets
     * its own escaping backslash; a backslash run at the very end is doubled
     * so it does not escape the closing quote. Every other character,
     * including ordinary backslashes, is left alone.
     */
    private static function escapeQuoted(string $token): string
    {
        $out = '';
        $length = strlen($token);
        for ($i = 0; $i < $length; $i++) {
            $char = $token[$i];
            if ('"' !== $char) {
                $out .= $char;
                continue;
            }

            $backslashes = 0;
            $j = strlen($out) - 1;
            while ($j >= 0 && '\\' === $out[$j]) {
                $backslashes++;
                $j--;
            }
            $out = substr($out, 0, strlen($out) - $backslashes)
                . str_repeat('\\\\', $backslashes)
                . '\\"';
        }

        $backslashes = 0;
        $j = strlen($out) - 1;
        while ($j >= 0 && '\\' === $out[$j]) {
            $backslashes++;
            $j--;
        }

        return substr($out, 0, strlen($out) - $backslashes) . str_repeat('\\\\', $backslashes);
    }
}
