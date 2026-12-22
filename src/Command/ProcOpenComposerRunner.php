<?php

declare(strict_types=1);

namespace Waynestate\Sourdough\Command;

/**
 * The production ComposerRunner: the real binary through proc_open.
 *
 * The argument array goes straight to CreateProcess (or exec), never
 * through a shell string, so package names and flags arrive exactly as
 * given, on Windows, macOS and Linux alike.
 */
final class ProcOpenComposerRunner implements ComposerRunner
{
    /**
     * {@inheritDoc}
     */
    public function run(array $command, ?string $cwd = null): array
    {
        // stderr goes to a file, so a chatty update can never fill its pipe
        // and stall Composer while stdout is still being read.
        $errFile = tempnam(sys_get_temp_dir(), 'sourdough-composer-');
        if (false === $errFile) {
            throw new \RuntimeException('Could not create a temporary file for composer.');
        }

        // On Windows a bare "composer" needs the PATH x PATHEXT search
        // (and a .bat or .cmd match needs cmd.exe), which BinaryResolver
        // performs; everywhere else it comes back unchanged.
        $start = (new \Waynestate\Sourdough\BinaryResolver())->resolve($command);

        $pipes = [];
        $process = @proc_open(
            $start,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
            $pipes,
            $cwd,
        );
        if (!is_resource($process)) {
            @unlink($errFile);

            throw new \RuntimeException(sprintf('Could not start "%s".', $command[0] ?? '?'));
        }

        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($process);

        $err = (string) @file_get_contents($errFile);
        @unlink($errFile);

        return [$code, false === $out ? '' : $out, $err];
    }
}
