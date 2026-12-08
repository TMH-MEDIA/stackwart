<?php

declare(strict_types=1);

namespace App\Tests\Auth;

use PHPUnit\Framework\TestCase;

/**
 * The dashboard froze for the length of a long request because PHP keeps the
 * session file locked until the request ends. This proves the mechanism and
 * the fix against a real PHP server with several workers: while one request
 * is slow, a second one of the same browser (same session cookie) must be
 * answered at once - if the slow one has let go of the session.
 */
final class SessionStarterTest extends TestCase
{
    private const COOKIE = 'Cookie: stackwart=0123456789abcdef0123456789abcdef';

    /** @var resource|null */
    private $process = null;
    private string $sessionDir = '';
    private int $port = 0;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('PHP_CLI_SERVER_WORKERS (parallel built-in server) does not exist on Windows - run this in the container');
        }

        $this->sessionDir = sys_get_temp_dir() . '/session-test-' . bin2hex(random_bytes(4));
        mkdir($this->sessionDir);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
        fclose($probe);

        $this->process = proc_open(
            [PHP_BINARY, '-d', 'session.save_path=' . $this->sessionDir, '-S', "127.0.0.1:{$this->port}", '-t', dirname(__DIR__) . '/Support'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '4']),
        );
        for ($i = 0; $i < 100; $i++) {
            $conn = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.2);
            if ($conn !== false) {
                fclose($conn);

                return;
            }
            usleep(50_000);
        }
        self::fail('PHP test server did not start');
    }

    protected function tearDown(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        foreach (glob($this->sessionDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->sessionDir)) {
            rmdir($this->sessionDir);
        }
    }

    private function handle(string $query)
    {
        $ch = curl_init("http://127.0.0.1:{$this->port}/session-probe.php?{$query}");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => [self::COOKIE], CURLOPT_TIMEOUT => 20]);

        return $ch;
    }

    /**
     * Starts a slow request (3 s), then times a quick one of the same session.
     */
    private function secondsTheQuickRequestWaits(string $slowQuery): float
    {
        $multi = curl_multi_init();
        $slow = $this->handle($slowQuery);
        curl_multi_add_handle($multi, $slow);
        // drive the transfer for a moment, so the slow request really is inside the server (and holds its session)
        $until = microtime(true) + 0.6;
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.05);
        } while (microtime(true) < $until);

        $quick = $this->handle('release=1');
        $started = microtime(true);
        $answer = (string) curl_exec($quick);
        $waited = microtime(true) - $started;
        self::assertSame('authenticated=yes', $answer);

        do { // let the slow one finish
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.2);
        } while ($running > 0);
        curl_multi_remove_handle($multi, $slow);
        curl_multi_close($multi);

        return $waited;
    }

    public function testAnotherRequestWaitsForTheWholeSlowOneWhenTheSessionIsKept(): void
    {
        $waited = $this->secondsTheQuickRequestWaits('slow=1&release=0');

        self::assertGreaterThan(1.5, $waited, 'control: with the session held, the quick request is stuck behind the slow one');
    }

    public function testAnotherRequestIsAnsweredAtOnceWhenTheSlowOneLetGoOfTheSession(): void
    {
        $waited = $this->secondsTheQuickRequestWaits('slow=1&release=1');

        self::assertLessThan(1.0, $waited, 'the page stays usable while a long request is running');
    }
}
