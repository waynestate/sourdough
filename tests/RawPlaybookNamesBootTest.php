<?php

declare(strict_types=1);

namespace Waynestate\Sourdough\Tests;

use PHPUnit\Framework\TestCase;
use Waynestate\Sourdough\Generator\RawGenerator;
use Waynestate\Sourdough\PlaybookMode;

/**
 * A real boot test for the raw app's production variable names: bake the
 * app once, install its dependencies, run it under the PHP built-in server
 * with APP_ENV=production and every SESAME_* variable cleaned out of the
 * environment, and prove the cas driver boots with the Playbook names
 * (SESAME_CAS_BASE_URL and SESAME_CAS_SERVICE_URL), still reads the older
 * names with one deprecation line per old name, and fails naming the new
 * names when nothing is set.
 */
final class RawPlaybookNamesBootTest extends TestCase
{
    /** The temp root holding the baked app and its logs. */
    private static string $root = '';

    /** The directory of the baked raw app. */
    private static string $appDir = '';

    public static function setUpBeforeClass(): void
    {
        self::$root = sys_get_temp_dir() . '/sourdough-playbook-names-' . bin2hex(random_bytes(8));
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

    public function testBootsWithOnlyThePlaybookNames(): void
    {
        $result = self::bootAndServe([
            'SESAME_CAS_BASE_URL' => 'https://cas.example.test/cas',
            'SESAME_CAS_SERVICE_URL' => 'https://app.example.test/',
        ]);

        self::assertStringNotContainsString('is not set', $result['log'], 'The boot must not fail when the Playbook names are set.');
        self::assertStringNotContainsString('is deprecated', $result['log'], 'No deprecation line is expected when only the new names are set.');
        self::assertAnsweredByTheApp($result, 'with the Playbook names set');
    }

    public function testStillReadsTheOldNamesWithADeprecationLine(): void
    {
        $result = self::bootAndServe([
            'SESAME_CAS_URL' => 'https://cas.example.test/cas',
            'SESAME_SERVICE_URL' => 'https://app.example.test/',
        ]);

        self::assertStringContainsString('SESAME_CAS_URL is deprecated', $result['log'], 'The old CAS name must be read with a deprecation line.');
        self::assertStringContainsString('SESAME_CAS_BASE_URL', $result['log'], 'The deprecation line must name the new variable.');
        self::assertStringNotContainsString('is not set', $result['log'], 'The old names must still boot the app.');
        self::assertAnsweredByTheApp($result, 'with the old names set');
    }

    public function testFailsNamingTheNewNamesWhenNothingIsSet(): void
    {
        $result = self::bootAndServe([]);

        self::assertStringContainsString('SESAME_CAS_BASE_URL is not set', $result['log'], 'The failed boot must name the new variable, not the old one.');
    }

    /**
     * The home page request is answered by the app, not by an empty failed
     * boot: a redirect to the CAS login page, or a page.
     *
     * @param array{status: int, body: string, location: string} $result
     */
    private static function assertAnsweredByTheApp(array $result, string $context): void
    {
        $redirectToCas = 302 === $result['status'] && str_contains($result['location'], 'https://cas.example.test/cas/login');

        self::assertTrue(
            $redirectToCas || 200 === $result['status'],
            sprintf('Expected the home page to be answered %s, but it was %d with: %s', $context, $result['status'], substr($result['body'], 0, 500)),
        );
    }

    /**
     * Start the baked app under the PHP built-in server with APP_ENV=production
     * and every SESAME_* variable removed from the inherited environment,
     * then GET / and return the response and the server log. Poll until the
     * port accepts a connection, up to ten seconds.
     *
     * @param array<string, string> $extraEnv
     *
     * @return array{status: int, body: string, location: string, log: string}
     */
    private static function bootAndServe(array $extraEnv): array
    {
        $port = self::pickFreePort();
        $log = self::$root . '/server-' . $port . '.log';

        /** @var array<string, string> $env */
        $env = getenv();
        foreach (array_keys($env) as $key) {
            if (str_starts_with((string) $key, 'SESAME_')) {
                unset($env[$key]);
            }
        }
        // error_log follows LOG_FILE; keep it pointed at stderr, where the
        // server log captures it.
        unset($env['LOG_FILE']);
        $env['APP_ENV'] = 'production';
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

        try {
            $deadline = microtime(true) + 10.0;
            while (microtime(true) < $deadline) {
                $connection = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.25);
                if (is_resource($connection)) {
                    fclose($connection);

                    break;
                }
                if (!proc_get_status($process)['running']) {
                    break;
                }
                usleep(100000);
            }

            $context = stream_context_create([
                'http' => [
                    'ignore_errors' => true,
                    'follow_location' => 0,
                    'timeout' => 15,
                ],
            ]);
            $http_response_header = [];
            $body = file_get_contents('http://127.0.0.1:' . $port . '/', false, $context);

            $headers = $http_response_header;
            $statusLine = $headers[0] ?? '';
            preg_match('~^HTTP/\S+\s+(\d{3})\b~', $statusLine, $matches);
            $location = '';
            foreach ($headers as $header) {
                if (preg_match('~^Location:\s*(.+)$~i', $header, $found)) {
                    $location = trim($found[1]);
                }
            }

            return [
                'status' => isset($matches[1]) ? (int) $matches[1] : 0,
                'body' => false === $body ? '' : $body,
                'location' => $location,
                'log' => (string) file_get_contents($log),
            ];
        } finally {
            self::stopProcess($process);
        }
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
 * RawPlaybookNamesBootTest because the test boots offline. Only the two
 * functions that public/index.php calls are defined; the boot assertions
 * concern the environment, not the UI shell.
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
        // Only ever the temp root this class made.
        if ('' === self::$root || !str_starts_with($dir, self::$root) || is_link($dir) || !is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }
            $path = $dir . '/' . $entry;
            // A link is removed as a link, never followed: a vendor symlink
            // must not take its target down with the temp app.
            if (is_link($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                self::removeDir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
