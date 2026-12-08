<?php

declare(strict_types=1);

namespace App\Tests\Ollama;

use App\Ollama\OllamaClient;
use App\Ollama\OllamaClientException;
use App\Ollama\OllamaPullProgress;
use App\Ollama\OllamaUnreachableException;
use App\Tests\Support\FakeOllamaServer;
use PHPUnit\Framework\TestCase;

/**
 * Downloading with progress - against a FAKE Ollama only.
 */
final class OllamaPullTest extends TestCase
{
    private ?FakeOllamaServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    public function testTheProgressLinesArriveWhileTheDownloadRunsAndTheModelEndsUpInstalled(): void
    {
        $this->server = FakeOllamaServer::start(['catalog' => ['m'], 'pullDelayMs' => 400, 'registry' => ['m:latest' => '{"v":2}']]);
        $lines = [];

        (new OllamaClient($this->server->url))->pullModelWithProgress('m:latest', function (array $line) use (&$lines): void {
            $lines[] = [round(microtime(true), 2), $line['status'], $line['completed'] ?? null];
        });

        $statuses = array_column($lines, 1);
        self::assertSame('pulling manifest', $statuses[0]);
        self::assertSame('success', end($statuses));
        self::assertSame([250, 500, 750, 1000], array_values(array_filter(array_column($lines, 2))));
        self::assertGreaterThan(0.2, $lines[4][0] - $lines[1][0], 'the lines were delivered as they were produced, not all at the end');
        self::assertSame(['m:latest'], $this->server->pulls());
    }

    public function testAnUnknownModelIsAnOllamaErrorWithOllamasWords(): void
    {
        $this->server = FakeOllamaServer::start([]);

        try {
            (new OllamaClient($this->server->url))->pullModelWithProgress('nope:1', static function (array $line): void {
            });
            self::fail('expected an exception');
        } catch (OllamaClientException $e) {
            self::assertNotInstanceOf(OllamaUnreachableException::class, $e);
            self::assertStringContainsString('file does not exist', $e->getMessage());
        }
    }

    public function testADownloadThatEndsWithoutSuccessIsAFailureNotAQuietOne(): void
    {
        $this->server = FakeOllamaServer::start(['catalog' => ['m'], 'pullAbort' => true]);

        $this->expectException(OllamaClientException::class);
        $this->expectExceptionMessage('without confirming');

        (new OllamaClient($this->server->url))->pullModelWithProgress('m', static function (array $line): void {
        });
    }

    public function testNobodyListeningIsUnreachable(): void
    {
        $this->expectException(OllamaUnreachableException::class);

        (new OllamaClient('http://127.0.0.1:1', 5, 1))->pullModelWithProgress('m', static function (array $line): void {
        });
    }

    public function testProgressIsSummedOverAllLayers(): void
    {
        $progress = new OllamaPullProgress();
        self::assertSame('wird gestartet', $progress->describe());

        $progress->feed(['status' => 'pulling manifest']);
        self::assertSame('Verzeichnis wird geholt', $progress->describe());
        self::assertNull($progress->percent());

        $progress->feed(['status' => 'pulling aaa', 'digest' => 'sha256:aaa', 'total' => 3_000_000_000, 'completed' => 1_000_000_000]);
        $progress->feed(['status' => 'pulling bbb', 'digest' => 'sha256:bbb', 'total' => 1_000_000_000, 'completed' => 0]);
        self::assertSame(25, $progress->percent());
        self::assertStringStartsWith('25 % (', $progress->describe());

        $progress->feed(['status' => 'pulling aaa', 'digest' => 'sha256:aaa', 'total' => 3_000_000_000, 'completed' => 3_000_000_000]);
        self::assertSame(75, $progress->percent(), 'a later line of a known layer replaces its earlier figures');

        $progress->feed(['status' => 'verifying sha256 digest']);
        self::assertSame('wird geprüft', $progress->describe());
        $progress->feed(['status' => 'success']);
        self::assertSame('fertig', $progress->describe());
    }
}
