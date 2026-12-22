<?php

declare(strict_types=1);

namespace Waynestate\Sourdough\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The `sourdough security-update` command: the one-off bypass for the
 * release cooldown (D-228).
 *
 * Every app Sourdough bakes carries a three-day Composer release cooldown,
 * so when a security advisory names a locked package whose fixed release
 * is younger than three days, a plain `composer update` refuses the fix.
 * This command is the decided answer: audit the lock, update exactly the
 * packages the advisories name with `--no-cooldown`, and re-audit. It
 * never writes composer.json and never adds anything to config.policy or
 * to any ignore list: the bypass is one-off and targeted, and the
 * cooldown stays on for everything else.
 *
 * Exit codes (matching PROCTOR's 0/1/2): 0 the re-audit is clean (or
 * there was nothing to update), 1 the re-audit still lists advisories,
 * 2 tool error (no composer.json or composer.lock, a failed audit, an
 * update that could not resolve, a composer that would not start, a
 * composer.json the update rewrote).
 */
final class SecurityUpdateCommand extends Command
{
    public function __construct(private readonly ?ComposerRunner $runner = null)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('security-update')
            ->setDescription('Apply a one-off, targeted security update past the release cooldown (--no-cooldown).')
            ->addArgument('dir', InputArgument::OPTIONAL, 'The app directory to update (default: the current directory).')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Audit only; print the exact composer command it would run.')
            ->addOption('composer', null, InputOption::VALUE_REQUIRED, 'Path to the composer binary (default: composer, or the SOURDOUGH_COMPOSER environment variable).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dir = $input->getArgument('dir');
        $dir = is_string($dir) && '' !== $dir ? $dir : (getcwd() ?: '.');
        $dryRun = (bool) $input->getOption('dry-run');
        $composer = $this->composerBinary($input);

        if (!is_dir($dir)) {
            $this->errorOutput($output)->writeln(sprintf('"%s" is not a directory.', $dir));

            return 2;
        }
        foreach (['composer.json', 'composer.lock'] as $file) {
            if (!is_file($dir . '/' . $file)) {
                $this->errorOutput($output)->writeln(sprintf(
                    'No %s in "%s"; security-update needs both composer.json and composer.lock.',
                    $file,
                    $dir,
                ));

                return 2;
            }
        }

        $runner = $this->runner ?? new ProcOpenComposerRunner();

        try {
            // Both locks, read around the update, give the table its
            // before and after columns.
            $before = $this->lockedVersions($dir);
            $advisories = $this->audit($runner, $composer, $dir, $output);
            if (null === $advisories) {
                return 2;
            }

            $packages = array_keys($advisories);
            sort($packages);

            if ([] === $packages) {
                $output->writeln('No advisories in composer.lock');

                return 0;
            }

            $output->writeln(sprintf('Advisories in composer.lock: %s', implode(', ', $packages)));

            // Only the advised packages, named one by one: this is the
            // whole of the bypass, and nothing rides along with it.
            $update = array_merge([$composer, 'update'], $packages, ['--no-cooldown']);
            if ($dryRun) {
                $output->writeln('Would run: ' . implode(' ', $update));

                return 0;
            }

            $output->writeln('Running: ' . implode(' ', $update));
            // A global Composer config can carry bump-after-update, which
            // would rewrite this file while the update resolves; the
            // command promises it never writes composer.json, so the bytes
            // are snapshotted now and held to account after the update.
            $composerJson = $dir . '/composer.json';
            $composerJsonBytes = @file_get_contents($composerJson);
            if (false === $composerJsonBytes) {
                $this->errorOutput($output)->writeln(sprintf('Could not read "%s".', $composerJson));

                return 2;
            }

            [$code, $out, $err] = $runner->run($update, $dir);
            if (0 !== $code) {
                // The fix may need a dependency to move with it: one retry
                // with the door open, then Composer's words and a shrug.
                $retry = [...$update, '--with-dependencies'];
                $output->writeln('Resolution failed; retrying with --with-dependencies.');
                $output->writeln('Running: ' . implode(' ', $retry));
                [$code, $out, $err] = $runner->run($retry, $dir);
                if (0 !== $code) {
                    $errorOutput = $this->errorOutput($output);
                    $errorOutput->writeln('composer update failed:');
                    $this->writeComposerOutput($errorOutput, $out, $err);
                    $this->guardComposerJson($composerJson, $composerJsonBytes, $output);

                    return 2;
                }
            }

            if (!$this->guardComposerJson($composerJson, $composerJsonBytes, $output)) {
                return 2;
            }

            $after = $this->lockedVersions($dir);

            $table = $this->versionTable($output);
            foreach ($packages as $package) {
                $table->addRow([
                    $package,
                    $before[$package] ?? '(not locked)',
                    $after[$package] ?? '(not locked)',
                ]);
            }
            $table->render();

            $left = $this->audit($runner, $composer, $dir, $output);
            if (null === $left) {
                return 2;
            }

            if ([] === $left) {
                $output->writeln('Advisory list is now empty.');

                return 0;
            }

            $remaining = array_keys($left);
            sort($remaining);
            $output->writeln('Still advised after the update: ' . implode(', ', $remaining));

            return 1;
        } catch (\RuntimeException $e) {
            $this->errorOutput($output)->writeln('sourdough security-update failed: ' . $e->getMessage());

            return 2;
        }
    }

    /**
     * The composer binary for this run: --composer first, then the
     * SOURDOUGH_COMPOSER environment variable (Composer installed off
     * PATH), then "composer" on PATH.
     */
    private function composerBinary(InputInterface $input): string
    {
        $option = $input->getOption('composer');
        if (is_string($option) && '' !== $option) {
            return $option;
        }

        $fromEnv = getenv('SOURDOUGH_COMPOSER');
        if (false !== $fromEnv && '' !== $fromEnv) {
            return $fromEnv;
        }

        return 'composer';
    }

    /**
     * The audit's advisories, keyed by package name, or null when the
     * audit could not be run or read (the reason is already on the
     * output). A non-zero exit is normal here: composer audit exits 1
     * when it finds something, and the JSON says what.
     *
     * @return array<string, list<mixed>>|null
     */
    private function audit(ComposerRunner $runner, string $composer, string $dir, OutputInterface $output): ?array
    {
        [, $out, $err] = $runner->run([$composer, 'audit', '--locked', '--format=json'], $dir);
        $advisories = $this->decodeAdvisories($out);
        if (null === $advisories) {
            $errorOutput = $this->errorOutput($output);
            $errorOutput->writeln('composer audit failed:');
            $this->writeComposerOutput($errorOutput, $out, $err);

            return null;
        }

        return $advisories;
    }

    /**
     * The advisories map out of `composer audit --format=json`: package
     * name to its advisory entries. The key is absent when the app's
     * policy ignores advisories, which reads as "none". Null when the
     * output is not the audit's JSON at all.
     *
     * @return array<string, list<mixed>>|null
     */
    private function decodeAdvisories(string $stdout): ?array
    {
        $text = trim($stdout);
        $start = strpos($text, '{');
        if (false === $start) {
            return null;
        }
        $decoded = json_decode(substr($text, $start), true);
        if (!is_array($decoded)) {
            return null;
        }
        $advisories = $decoded['advisories'] ?? [];
        if (!is_array($advisories)) {
            return [];
        }

        /** @var array<string, list<mixed>> $advisories */
        return $advisories;
    }

    /**
     * The versions composer.lock pins, package name to version, dev
     * packages included: an audit of the lock sees them too.
     *
     * @return array<string, string>
     *
     * @throws \RuntimeException when the lock cannot be read or decoded
     */
    private function lockedVersions(string $dir): array
    {
        $lock = $this->readLock($dir);
        $versions = [];
        foreach (['packages', 'packages-dev'] as $section) {
            $packages = $lock[$section] ?? [];
            if (!is_array($packages)) {
                continue;
            }
            foreach ($packages as $package) {
                if (is_array($package)
                    && is_string($package['name'] ?? null)
                    && is_string($package['version'] ?? null)) {
                    $versions[$package['name']] = $package['version'];
                }
            }
        }

        return $versions;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws \RuntimeException when the lock cannot be read or decoded
     */
    private function readLock(string $dir): array
    {
        $raw = @file_get_contents($dir . '/composer.lock');
        if (false === $raw) {
            throw new \RuntimeException(sprintf('Could not read "%s".', $dir . '/composer.lock'));
        }
        $lock = json_decode($raw, true);
        if (!is_array($lock)) {
            throw new \RuntimeException(sprintf('"%s" is not valid JSON.', $dir . '/composer.lock'));
        }

        return $lock;
    }

    /**
     * Composer's own words for the failure lines: stdout and stderr,
     * trimmed, whichever is not empty.
     */
    private function writeComposerOutput(OutputInterface $output, string $stdout, string $stderr): void
    {
        $stdout = trim($stdout);
        $stderr = trim($stderr);
        if ('' !== $stdout) {
            $output->writeln($stdout);
        }
        if ('' !== $stderr) {
            $output->writeln($stderr);
        }
        if ('' === $stdout && '' === $stderr) {
            $output->writeln('(no output)');
        }
    }

    /**
     * The before/after table, built straight onto whatever output the
     * command got: the real CLI's ConsoleOutput and the tester's
     * StreamOutput both take a Table the same way.
     */
    private function versionTable(OutputInterface $output): Table
    {
        $table = new Table($output);
        $table->setHeaders(['Package', 'Old version', 'New version']);

        return $table;
    }

    /**
     * Holds the promise that this command never writes composer.json. A
     * global Composer config can carry bump-after-update, which rewrites
     * the constraints while the update resolves; the bytes are compared
     * after the update, and when they moved they are put back and a
     * warning is printed. Returns false when the file was rewritten, so
     * the caller can stop: the new lock no longer matches the restored
     * file, and that mismatch needs a human eye before it is committed.
     */
    private function guardComposerJson(string $composerJson, string $bytes, OutputInterface $output): bool
    {
        $current = @file_get_contents($composerJson);
        if (false !== $current && $current === $bytes) {
            return true;
        }

        if (false === @file_put_contents($composerJson, $bytes)) {
            $this->errorOutput($output)->writeln(sprintf(
                'composer.json changed during the update and the snapshot could not be written back to "%s".',
                $composerJson,
            ));

            return false;
        }

        $this->errorOutput($output)->writeln(sprintf(
            'composer.json was rewritten during the update (a Composer config such as bump-after-update bumped its constraints); the original bytes were restored to "%s". The new composer.lock no longer matches them, so review before committing.',
            $composerJson,
        ));

        return false;
    }

    /**
     * Errors go to stderr in the real CLI (ConsoleOutput) but to the single
     * output under CommandTester (StreamOutput), which has no error stream.
     */
    private function errorOutput(OutputInterface $output): OutputInterface
    {
        return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
    }
}
