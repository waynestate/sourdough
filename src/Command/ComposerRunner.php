<?php

declare(strict_types=1);

namespace Waynestate\Sourdough\Command;

/**
 * Runs Composer for `sourdough security-update`.
 *
 * The seam between the command and the machine: production runs the real
 * binary through proc_open as an argument array (never a shell string, so
 * it works on Windows, macOS and Linux alike), and tests inject a fake
 * that records its calls and answers without leaving the process.
 *
 * The command array carries the binary itself first: unlike feed's git,
 * the composer binary is chosen per run (--composer, then the
 * SOURDOUGH_COMPOSER environment variable, then "composer" on PATH).
 */
interface ComposerRunner
{
    /**
     * Run $command in $cwd.
     *
     * @param list<string> $command the binary first, then its arguments
     *
     * @return array{int, string, string} exit code, stdout, stderr
     *
     * @throws \RuntimeException when the process cannot start
     */
    public function run(array $command, ?string $cwd = null): array;
}
