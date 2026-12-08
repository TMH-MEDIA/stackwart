<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * A fake Ollama HTTP API in a PHP built-in-server subprocess (see
 * fake-ollama-router.php for what it understands). Lets tests exercise the
 * model list and the pull flow without ever touching the real Ollama instance.
 */
final class FakeOllamaServer
{
    /** @var resource */
    private $process;

    private function __construct(
        $process,
        public readonly string $url,
        private readonly string $stateFile,
    ) {
        $this->process = $process;
    }

    /**
     * @param array<string, mixed> $state see fake-ollama-router.php
     */
    public static function start(array $state): self
    {
        $stateFile = tempnam(sys_get_temp_dir(), 'fake-ollama-');
        file_put_contents($stateFile, json_encode($state + ['models' => [], 'catalog' => [], 'newDigests' => [], 'pulls' => []]));

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) stream_socket_get_name($probe, false), (int) strrpos((string) stream_socket_get_name($probe, false), ':') + 1);
        fclose($probe);

        $process = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/fake-ollama-router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', sys_get_temp_dir() . '/fake-ollama-out.log', 'a'], 2 => ['file', sys_get_temp_dir() . '/fake-ollama-out.log', 'a']],
            $pipes,
            null,
            array_merge(getenv(), ['FAKE_OLLAMA_STATE' => $stateFile]),
        );

        for ($i = 0; $i < 100; $i++) {
            $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($conn !== false) {
                fclose($conn);

                return new self($process, "http://127.0.0.1:{$port}", $stateFile);
            }
            usleep(50_000);
        }

        proc_terminate($process);
        throw new \RuntimeException('fake Ollama server did not start');
    }

    /**
     * @return string[] names of the models pulled so far
     */
    public function pulls(): array
    {
        return json_decode((string) file_get_contents($this->stateFile), true)['pulls'];
    }

    /**
     * Changes the fake's state while it runs (e.g. "the registry now has a newer manifest").
     *
     * @param array<string, mixed> $patch top-level keys replace the old ones
     */
    public function update(array $patch): void
    {
        $state = json_decode((string) file_get_contents($this->stateFile), true);
        file_put_contents($this->stateFile, json_encode($patch + $state), LOCK_EX);
    }

    /**
     * @return array<int, array{title: string, body: string}> what was sent to the notification sink (url + "/ntfy/topic")
     */
    public function notifications(): array
    {
        return json_decode((string) file_get_contents($this->stateFile), true)['notifications'] ?? [];
    }

    /**
     * @return array<int, array{path: string, method: string, body: string, authorization: string, contentType: string}> requests to /diag/...
     */
    public function uploads(): array
    {
        return json_decode((string) file_get_contents($this->stateFile), true)['uploads'] ?? [];
    }

    /** The digest Ollama shows for a model whose manifest is $manifestBody. */
    public static function digestOf(string $manifestBody): string
    {
        return hash('sha256', $manifestBody);
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
        if (is_file($this->stateFile)) {
            unlink($this->stateFile);
        }
    }
}
