<?php

declare(strict_types=1);

namespace Waynestate\Sourdough\Tests;

use PHPUnit\Framework\TestCase;
use Waynestate\Sourdough\Generator\RawGenerator;
use Waynestate\Sourdough\PlaybookMode;

/**
 * A real boot test for the raw app's composer serve environment: bake the
 * app once, install its dependencies, run it under the PHP built-in server
 * with APP_ENV=local and SESAME_FAKE_ALLOWED=true, and prove the home page
 * serves. The second test is the negative control: the same app must not
 * serve without SESAME_FAKE_ALLOWED, which keeps this test honest.
 */
final class RawServeBootTest extends TestCase
{
    /**
     * The refusal message SESAME's fake driver throws when it cannot boot.
     */
    private const FAKE_DRIVER_REFUSAL_MESSAGE
        = 'The fake driver runs only when the environment is local or testing and SESAME_FAKE_ALLOWED is true.';

    /** The temp root holding the baked app and its logs. */
    private static string $root = '';

    /** The directory of the baked raw app. */
    private static string $appDir = '';

    public static function setUpBeforeClass(): void
    {
        self::$root = sys_get_temp_dir() . '/sourdough-boot-test-' . bin2hex(random_bytes(8));
        mkdir(self::$root, 0777, true);
        self::$appDir = self::$root . '/app';

        (new RawGenerator(__DIR__ . '/../templates/raw'))->generate(self::$appDir, 'My Cool App', [], PlaybookMode::None, false);
        self::installDependencies();
        self::ensureWayneUiShell();
    }

    public static function tearDownAfterClass(): void
    {
        self::removeDir(self::$root);
    }

    public function testBootsWithTheEnvironmentComposerServeSets(): void
    {
        $port = self::pickFreePort();
        $process = $this->startServer($port, [
            'APP_ENV' => 'local',
            'SESAME_FAKE_ALLOWED' => 'true',
        ]);

        try {
            $response = $this->get('http://127.0.0.1:' . $port . '/');
        } finally {
            self::stopProcess($process);
        }

        self::assertSame(200, $response['status'], 'The home page should serve with the composer serve environment.');
        self::assertStringNotContainsString('FakeDriverInProduction', $response['body'], 'The fake driver must not refuse to boot with the composer serve environment.');
        self::assertStringContainsString('My Cool App is running.', $response['body'], 'The home page should render the app name.');
    }

    public function testFailsWithoutSesameFakeAllowed(): void
    {
        $port = self::pickFreePort();
        $process = $this->startServer($port, [
            'APP_ENV' => 'local',
        ]);

        try {
            $response = $this->get('http://127.0.0.1:' . $port . '/');
        } finally {
            self::stopProcess($process);
        }

        $refused = $response['status'] !== 200
            || str_contains($response['body'], 'FakeDriverInProduction')
            || str_contains($response['body'], self::FAKE_DRIVER_REFUSAL_MESSAGE);

        self::assertTrue($refused, sprintf(
            'Expected the app to refuse without SESAME_FAKE_ALLOWED, but it answered %d with: %s',
            $response['status'],
            substr($response['body'], 0, 500),
        ));
    }

    /**
     * Run composer install in the baked app. The class is skipped only when
     * composer cannot run here or the install fails: never silently.
     */
    private static function installDependencies(): void
    {
        $log = self::$root . '/composer-install.log';
        $descriptors = [
            1 => ['file', $log, 'a'],
            2 => ['file', $log, 'a'],
        ];
        $pipes = [];
        $process = proc_open(
            ['composer', 'install', '--no-interaction', '--no-progress', '--no-scripts'],
            $descriptors,
            $pipes,
            self::$appDir,
        );

        if (!is_resource($process)) {
            self::markTestSkipped('composer install failed: could not start composer from the PATH.');
        }

        $startedAt = microtime(true);
        while (proc_get_status($process)['running']) {
            if (microtime(true) - $startedAt > 600.0) {
                self::stopProcess($process);
                self::markTestSkipped('composer install failed: timed out after 600 seconds. ' . self::tail($log));
            }
            usleep(200000);
        }

        $exitCode = proc_get_status($process)['exitcode'];
        self::stopProcess($process);

        if (0 !== $exitCode) {
            self::markTestSkipped(sprintf('composer install failed with exit code %d. %s', $exitCode, self::tail($log)));
        }
    }

    /**
     * Make sure public/wayne-ui.php exists in the baked app. The template
     * expects the pinned WayneUI release copy to be fetched there with curl
     * (see the comment in its public/index.php); it is not part of the
     * template, and this test boots offline. When the file is missing, a
     * minimal stand-in for the two functions public/index.php calls is
     * written instead, so the boot can be exercised without a network. An
     * already-fetched real file is left untouched.
     */
    private static function ensureWayneUiShell(): void
    {
        $target = self::$appDir . '/public/wayne-ui.php';
        if (is_file($target)) {
            return;
        }

        $shim = <<<'PHP'
<?php

declare(strict_types=1);

/**
 * Minimal stand-in for WayneUI's standalone wayne-ui.php, installed by
 * RawServeBootTest because the test boots offline. Only the two functions
 * that public/index.php calls are defined; the boot assertions concern the
 * environment, not the UI shell.
 */

function wsu_shell_start(array $opts = []): string
{
    $name = htmlspecialchars((string) ($opts['app_name'] ?? ''), ENT_QUOTES);

    return '<!doctype html><html><head><title>' . $name . '</title></head><body>';
}

function wsu_shell_end(): string
{
    return '</body></html>';
}
PHP;

        if (false === file_put_contents($target, $shim)) {
            self::fail('Could not write the WayneUI shell stand-in to ' . $target);
        }
    }

    /**
     * Find a free TCP port on 127.0.0.1 by binding one and reading it back.
     */
    private static function pickFreePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if (!is_resource($socket)) {
            self::fail('Could not open a socket to find a free port.');
        }

        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        if (!is_string($name)) {
            self::fail('Could not read the free port back from the socket.');
        }

        $position = strrpos($name, ':');
        if (false === $position) {
            self::fail('Could not read the free port back from the socket.');
        }

        return (int) substr($name, $position + 1);
    }

    /**
     * Start the baked app under the PHP built-in server on the given port.
     * The environment is the current one plus $extraEnv; when $extraEnv does
     * not carry SESAME_FAKE_ALLOWED it is removed, so a leak from the host
     * cannot flip the negative control. Poll until the port accepts a
     * connection, up to ten seconds.
     *
     * @param array<string, string> $extraEnv
     *
     * @return resource The process handle of the started server.
     */
    private function startServer(int $port, array $extraEnv)
    {
        $log = self::$root . '/server-' . $port . '.log';

        /** @var array<string, string> $env */
        $env = getenv();
        if (!array_key_exists('SESAME_FAKE_ALLOWED', $extraEnv)) {
            unset($env['SESAME_FAKE_ALLOWED']);
        }
        foreach ($extraEnv as $key => $value) {
            $env[$key] = $value;
        }

        $descriptors = [
            1 => ['file', $log, 'a'],
            2 => ['file', $log, 'a'],
        ];
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', 'public'],
            $descriptors,
            $pipes,
            self::$appDir,
            $env,
        );

        if (!is_resource($process)) {
            self::fail('Could not start the PHP built-in server.');
        }

        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            $connection = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.25);
            if (is_resource($connection)) {
                fclose($connection);

                return $process;
            }
            if (!proc_get_status($process)['running']) {
                break;
            }
            usleep(100000);
        }

        self::stopProcess($process);
        self::fail(sprintf('The built-in server did not accept connections on port %d. %s', $port, self::tail($log)));
    }

    /**
     * Stop a process started by this test: terminate it, then close it.
     *
     * @param resource $process
     */
    private static function stopProcess($process): void
    {
        proc_terminate($process);
        proc_close($process);
    }

    /**
     * GET a URL and return its status code and body.
     *
     * @return array{status: int, body: string}
     */
    private function get(string $url): array
    {
        $context = stream_context_create([
            'http' => [
                'ignore_errors' => true,
                'timeout' => 15,
            ],
        ]);
        $body = file_get_contents($url, false, $context);
        if (false === $body) {
            self::fail('Could not fetch ' . $url . '.');
        }

        $statusLine = $http_response_header[0] ?? '';
        preg_match('~^HTTP/\S+\s+(\d{3})\b~', $statusLine, $matches);

        return [
            'status' => isset($matches[1]) ? (int) $matches[1] : 0,
            'body' => $body,
        ];
    }

    /**
     * The last bytes of a log, for failure and skip messages.
     */
    private static function tail(string $file, int $bytes = 500): string
    {
        if (!is_file($file)) {
            return '(no log)';
        }
        $contents = (string) file_get_contents($file);

        return strlen($contents) > $bytes ? substr($contents, -$bytes) : $contents;
    }

    private static function removeDir(string $dir): void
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
                self::removeDir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
