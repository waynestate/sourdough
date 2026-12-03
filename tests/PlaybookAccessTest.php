<?php

declare(strict_types=1);

namespace Waynestate\Sourdough\Tests;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Waynestate\Sourdough\PlaybookAccess;

final class PlaybookAccessTest extends TestCase
{
    /** @var list<array{argv: list<string>, env: array<string, string>}> */
    private array $calls = [];

    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDir($dir);
        }

        $this->tempDirs = [];
        $this->calls = [];
        parent::tearDown();
    }

    public function testCiEnvSkipsTheNetworkCheck(): void
    {
        $run = $this->fakeRun(['composer' => [0, 'should-not-run'], 'git' => [0, 'should-not-run']]);
        $access = new PlaybookAccess($run, ['CI' => '1']);

        self::assertSame([
            'status' => 'skipped',
            'via' => null,
            'detail' => 'CI or non-interactive: network check skipped',
        ], $access->detect());
        self::assertSame([], $this->calls);
    }

    public function testGitSuccessWinsEvenWhenComposerHoldsAToken(): void
    {
        // The git probe is the main path: with a working git sign-in the
        // Composer token is never consulted, so composer never runs.
        $run = $this->fakeRun(['composer' => [0, 'should-not-run'], 'git' => [0, '']]);
        $env = $this->cleanEnv();
        $env['COMPOSER_AUTH'] = '{"gitlab-token":{"git.wayne.edu":"x"}}';
        $result = (new PlaybookAccess($run, $env))->detect();

        self::assertSame('access', $result['status']);
        self::assertSame('git', $result['via']);
        self::assertSame(1, count($this->calls));
        self::assertSame('git', $this->calls[0]['argv'][0]);
    }

    public function testGitSuccessNeverConsultsComposer(): void
    {
        $run = $this->fakeRun(['composer' => [0, 'should-not-run'], 'git' => [0, '']]);
        $result = (new PlaybookAccess($run, $this->cleanEnv()))->detect();

        self::assertSame('access', $result['status']);
        self::assertSame('git', $result['via']);
        foreach ($this->calls as $call) {
            self::assertNotSame('composer', $call['argv'][0]);
        }
    }

    public function testGitRefusalFallsBackToComposerAuthEnv(): void
    {
        $run = $this->fakeRun(['composer' => [0, 'should-not-run'], 'git' => [128, 'fatal: Authentication failed for \'https://git.wayne.edu/enterprise-apps/playbook.git\'']]);
        $env = $this->cleanEnv();
        $env['COMPOSER_AUTH'] = '{"gitlab-token":{"git.wayne.edu":"x"}}';
        $result = (new PlaybookAccess($run, $env))->detect();

        self::assertSame('access', $result['status']);
        self::assertSame('composer-auth', $result['via']);
        self::assertSame('git could not sign in, but Composer carries a token for git.wayne.edu (the fallback).', $result['detail']);
        // The token was found in COMPOSER_AUTH, so no composer command ran.
        self::assertSame(['git'], array_map(static fn(array $call): string => $call['argv'][0], $this->calls));
    }

    public function testGitRefusalFallsBackToAuthJsonInComposerHome(): void
    {
        $home = $this->tempDir();
        file_put_contents($home . '/auth.json', '{"gitlab-token":{"git.wayne.edu":"x"}}');
        $run = $this->fakeRun(['composer' => [0, 'should-not-run'], 'git' => [128, 'fatal: Authentication failed']]);
        $result = (new PlaybookAccess($run, ['COMPOSER_HOME' => $home]))->detect();

        self::assertSame('access', $result['status']);
        self::assertSame('composer-auth', $result['via']);
        self::assertSame(['git'], array_map(static fn(array $call): string => $call['argv'][0], $this->calls));
    }

    public function testGitRefusalFallsBackToComposerConfigToken(): void
    {
        $run = $this->fakeRun(['composer' => [0, "token\n"], 'git' => [128, 'fatal: Authentication failed']]);
        $result = (new PlaybookAccess($run, $this->cleanEnv()))->detect();

        self::assertSame('access', $result['status']);
        self::assertSame('composer-auth', $result['via']);
        self::assertSame(['git', 'composer'], array_map(static fn(array $call): string => $call['argv'][0], $this->calls));
    }

    public function testGitAuthFailureMeansNoAccess(): void
    {
        $run = $this->fakeRun(['composer' => [1, ''], 'git' => [128, 'fatal: Authentication failed']]);
        $result = (new PlaybookAccess($run, $this->cleanEnv()))->detect();

        self::assertSame('no-access', $result['status']);
        self::assertNull($result['via']);
    }

    public function testGitDnsFailureMeansOfflineWithoutConsultingComposer(): void
    {
        // Offline is not a refusal: the host was never reached, so the
        // Composer token fallback is not consulted either.
        $run = $this->fakeRun(['composer' => [0, 'should-not-run'], 'git' => [128, 'Could not resolve host: git.wayne.edu']]);
        $result = (new PlaybookAccess($run, $this->cleanEnv()))->detect();

        self::assertSame('offline', $result['status']);
        self::assertNull($result['via']);
        foreach ($this->calls as $call) {
            self::assertNotSame('composer', $call['argv'][0]);
        }
    }

    public function testGitTimeoutMeansOfflineWithoutConsultingComposer(): void
    {
        $run = $this->fakeRun(['composer' => [0, 'should-not-run'], 'git' => [124, 'timeout']]);
        $result = (new PlaybookAccess($run, $this->cleanEnv()))->detect();

        self::assertSame('offline', $result['status']);
        self::assertNull($result['via']);
        foreach ($this->calls as $call) {
            self::assertNotSame('composer', $call['argv'][0]);
        }
    }

    public function testGitCallDisablesTerminalPrompts(): void
    {
        $run = $this->fakeRun(['composer' => [1, ''], 'git' => [0, '']]);
        (new PlaybookAccess($run, $this->cleanEnv(), 12))->detect();

        $gitCall = null;
        foreach ($this->calls as $call) {
            if ($call['argv'][0] === 'git') {
                $gitCall = $call;
            }
        }

        self::assertNotNull($gitCall);
        self::assertSame('0', $gitCall['env']['GIT_TERMINAL_PROMPT']);
        self::assertSame(['git', 'ls-remote'], array_slice($gitCall['argv'], 0, 2));
    }

    public function testInstalledLooksForTheVendorPackage(): void
    {
        $appDir = $this->tempDir();

        self::assertFalse(PlaybookAccess::installed($appDir));

        mkdir($appDir . '/vendor/waynestate/playbook', 0777, true);

        self::assertTrue(PlaybookAccess::installed($appDir));
    }

    public function testHowToLeadsWithGitSignInAndKeepsTheTokenFallback(): void
    {
        $lines = PlaybookAccess::howTo();
        $text = implode("\n", $lines);

        // The first line is the intro; the last is the closing sentence the
        // README renderer pops off.
        self::assertStringContainsString('private package on git.wayne.edu', $lines[0]);
        self::assertSame('Then run this command again.', end($lines));

        // The main path is the developer's own git sign-in, no token.
        self::assertStringContainsString('git clone https://git.wayne.edu/enterprise-apps/playbook.git', $text);
        self::assertStringContainsString('Git Credential Manager', $text);
        self::assertStringContainsString('no token is needed', $text);

        // The token remains only as the fallback, with both scopes.
        self::assertStringContainsString('read_api', $text);
        self::assertStringContainsString('read_repository', $text);
        self::assertStringContainsString('gitlab-token.git.wayne.edu', $text);
        self::assertStringContainsString('Windows PowerShell:', $text);
        self::assertStringContainsString('Linux or macOS:', $text);

        // A git repository needs no gitlab-domains entry, so the old
        // --append gitlab-domains commands are gone.
        self::assertStringNotContainsString('gitlab-domains', $text);
        self::assertStringNotContainsString("\u{2014}", $text);
        self::assertStringNotContainsString("\u{2013}", $text);
    }

    public function testIsCiRecognisesKnownVariables(): void
    {
        self::assertFalse(PlaybookAccess::isCi([]));
        self::assertFalse(PlaybookAccess::isCi(['CI' => '0']));
        self::assertFalse(PlaybookAccess::isCi(['CI' => 'false']));
        self::assertTrue(PlaybookAccess::isCi(['GITLAB_CI' => 'true']));
    }

    /**
     * A stand-in for the shell: records every call (argv and env) and
     * answers from a canned table keyed by the command name.
     *
     * @param array<string, array{0: int, 1: string}> $results
     */
    private function fakeRun(array $results): \Closure
    {
        $this->calls = [];

        return function (array $argv, array $env, int $timeoutSeconds) use ($results): array {
            /** @var list<string> $argv */
            /** @var array<string, string> $env */
            $this->calls[] = ['argv' => $argv, 'env' => $env];

            return $results[$argv[0] ?? ''] ?? [1, ''];
        };
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/playbook-access-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    /**
     * An env with no trace of the real machine's Composer setup, so no
     * real auth.json can leak into a test.
     *
     * @return array<string, string>
     */
    private function cleanEnv(): array
    {
        return ['COMPOSER_HOME' => $this->tempDir()];
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }
}
