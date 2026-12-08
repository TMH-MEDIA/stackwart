<?php

declare(strict_types=1);

namespace App\Tests\Notify;

use App\Notify\NotificationService;
use PHPUnit\Framework\TestCase;

final class NotificationServiceTest extends TestCase
{
    public function testSendsNtfyRequestWithTitleAndAuthHeader(): void
    {
        // A real subprocess, not just an unaccepted server socket in this
        // process: send() blocks on curl_exec() waiting for a response, so
        // accept()+respond has to happen concurrently, not after send()
        // returns - otherwise curl just times out waiting for nothing and
        // the "success" path is never actually exercised.
        [$proc, $pipes, $port, $scriptFile, $captureFile] = $this->startFakeServerProcess();

        putenv('NTFY_TEST_TOKEN=secret-token-value');
        $service = new NotificationService([
            ['type' => 'ntfy', 'url' => "http://127.0.0.1:{$port}/mytopic", 'token_env' => 'NTFY_TEST_TOKEN'],
        ]);

        $errors = $service->send('Test Title', 'Test message body');
        putenv('NTFY_TEST_TOKEN');

        self::assertSame([], $errors, 'a delivered notification reports no errors');

        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($proc);
        $request = file_get_contents($captureFile);
        unlink($scriptFile);
        unlink($captureFile);

        self::assertNotEmpty($request, 'fake server never captured a request - send() likely failed, check its error_log output above');
        self::assertStringContainsString('POST /mytopic', $request);
        self::assertStringContainsString('Title: Test Title', $request);
        self::assertStringContainsString('Authorization: Bearer secret-token-value', $request);
        self::assertStringContainsString('Test message body', $request);
    }

    public function testUnreachableChannelDoesNotThrow(): void
    {
        // port 1 - well-known/privileged, nothing listens there in a test env
        $service = new NotificationService([
            ['type' => 'ntfy', 'url' => 'http://127.0.0.1:1/unreachable'],
        ], timeoutSeconds: 2);

        $errors = $service->send('Title', 'Message');

        // send() didn't throw, but the failure is reported back to callers that care (the dashboard's test button)
        self::assertCount(1, $errors);
        self::assertStringContainsString('127.0.0.1:1', $errors[0]);
    }

    public function testNeverSendsToTheExamplePlaceholderTopic(): void
    {
        // ntfy topics are public: the unedited example URL must not be used.
        // Prove it by pointing the placeholder at a live fake server and
        // checking that no request ever arrives.
        [$proc, $pipes, $port, $scriptFile, $captureFile] = $this->startFakeServerProcess(acceptSeconds: 2);

        $service = new NotificationService([
            ['type' => 'ntfy', 'url' => "http://127.0.0.1:{$port}/DEINE-TOPIC-HIER"],
        ], timeoutSeconds: 2);
        $service->send('Title', 'Message');

        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($proc);
        $captured = file_get_contents($captureFile);
        unlink($scriptFile);
        unlink($captureFile);

        self::assertSame('', $captured, 'nothing may be sent to the placeholder URL');
    }

    public function testUnsupportedChannelTypeDoesNotThrow(): void
    {
        $service = new NotificationService([
            ['type' => 'discord', 'url' => 'http://example.invalid/webhook'],
        ]);

        $service->send('Title', 'Message');

        self::assertTrue(true);
    }

    /**
     * Starts a one-shot fake HTTP server in a real subprocess so it can
     * accept()+respond concurrently with this process's blocking curl call.
     *
     * @return array{0: resource, 1: array<int, resource>, 2: int, 3: string, 4: string}
     */
    private function startFakeServerProcess(int $acceptSeconds = 15): array
    {
        $captureFile = tempnam(sys_get_temp_dir(), 'capture-');

        $script = <<<'PHP'
            <?php
            $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
            $name = stream_socket_get_name($server, false);
            $port = (int) substr($name, strrpos($name, ':') + 1);
            fwrite(STDOUT, "PORT:{$port}\n");
            fflush(STDOUT);

            $conn = @stream_socket_accept($server, (int) $argv[2]);
            if ($conn !== false) {
                stream_set_timeout($conn, 5);
                $request = fread($conn, 8192);
                fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
                fclose($conn);
                file_put_contents($argv[1], $request);
            }
            fclose($server);
            PHP;

        $scriptFile = tempnam(sys_get_temp_dir(), 'fakesrv-') . '.php';
        file_put_contents($scriptFile, $script);

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(['php', $scriptFile, $captureFile, (string) $acceptSeconds], $descriptors, $pipes);
        self::assertIsResource($proc, 'failed to start fake server subprocess');

        $portLine = fgets($pipes[1]);
        self::assertNotFalse($portLine, 'fake server subprocess produced no output');
        $port = (int) substr(trim($portLine), strlen('PORT:'));

        return [$proc, $pipes, $port, $scriptFile, $captureFile];
    }
}
