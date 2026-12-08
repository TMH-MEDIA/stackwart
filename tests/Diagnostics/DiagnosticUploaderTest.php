<?php

declare(strict_types=1);

namespace App\Tests\Diagnostics;

use App\Diagnostics\DiagnosticUploadException;
use App\Diagnostics\DiagnosticUploader;
use App\Tests\Support\FakeOllamaServer;
use PHPUnit\Framework\TestCase;

final class DiagnosticUploaderTest extends TestCase
{
    private const REPORT = '{"report":"Stackwart diagnostic report","containers":[{"name":"container-1"}]}';

    /** @var array<int, array{string, string, array<int, string>, int}> */
    private array $calls = [];

    /**
     * @param array{status: int, body: string}|\Throwable $answer
     */
    private function uploader(array|\Throwable $answer, string $token = ''): DiagnosticUploader
    {
        return new DiagnosticUploader(function (string $url, string $body, array $headers, int $timeout) use ($answer): array {
            $this->calls[] = [$url, $body, $headers, $timeout];
            if ($answer instanceof \Throwable) {
                throw $answer;
            }

            return $answer;
        }, $token);
    }

    public function testASuccessfulUploadSendsExactlyTheReportAsJsonAndNamesTheHost(): void
    {
        $message = $this->uploader(['status' => 200, 'body' => ''])->upload('https://hooks.example.org/webhook/abc?x=1', self::REPORT);

        self::assertSame('Gesendet an hooks.example.org (HTTP 200).', $message);
        self::assertCount(1, $this->calls);
        self::assertSame('https://hooks.example.org/webhook/abc?x=1', $this->calls[0][0]);
        self::assertSame(self::REPORT, $this->calls[0][1], 'the text that was shown, unchanged');
        self::assertContains('Content-Type: application/json', $this->calls[0][2]);
        self::assertGreaterThan(0, $this->calls[0][3], 'there is a time limit');
    }

    public function testAnyTwoHundredIsAccepted(): void
    {
        self::assertStringContainsString('HTTP 204', $this->uploader(['status' => 204, 'body' => ''])->upload('https://a.example.org/x', self::REPORT));
    }

    public function testTheTokenGoesIntoTheAuthorizationHeaderOnlyAndNeverIntoAMessage(): void
    {
        $message = $this->uploader(['status' => 200, 'body' => ''], 'secret-token-123')->upload('https://a.example.org/x', self::REPORT);

        self::assertContains('Authorization: Bearer secret-token-123', $this->calls[0][2]);
        self::assertStringNotContainsString('secret-token-123', $message);

        try {
            $this->uploader(['status' => 401, 'body' => 'secret-token-123 is wrong'], 'secret-token-123')->upload('https://a.example.org/x', self::REPORT);
            self::fail('expected an exception');
        } catch (DiagnosticUploadException $e) {
            self::assertStringNotContainsString('secret-token-123', $e->getMessage());
            self::assertStringContainsString('HTTP 401', $e->getMessage());
        }
    }

    public function testWithoutATokenThereIsNoAuthorizationHeader(): void
    {
        $this->uploader(['status' => 200, 'body' => ''])->upload('https://a.example.org/x', self::REPORT);

        foreach ($this->calls[0][2] as $header) {
            self::assertStringNotContainsString('Authorization', $header);
        }
    }

    public function testARefusalIsReportedWithTheStatus(): void
    {
        $this->expectException(DiagnosticUploadException::class);
        $this->expectExceptionMessage('nicht angenommen (HTTP 500)');

        $this->uploader(['status' => 500, 'body' => ''])->upload('https://a.example.org/x', self::REPORT);
    }

    public function testARedirectIsNotFollowedAndSaidSo(): void
    {
        $this->expectException(DiagnosticUploadException::class);
        $this->expectExceptionMessage('Weiterleitungen werden nicht verfolgt');

        $this->uploader(['status' => 302, 'body' => ''])->upload('https://a.example.org/x', self::REPORT);
    }

    public function testAnUnreachableReceiverIsExplained(): void
    {
        $this->expectException(DiagnosticUploadException::class);
        $this->expectExceptionMessage('a.example.org ist nicht erreichbar (Connection refused)');

        $this->uploader(new \RuntimeException('Connection refused'))->upload('https://a.example.org/x', self::REPORT);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedAddresses(): array
    {
        return [
            'plain http to another host' => ['http://example.org/x'],
            'ftp' => ['ftp://example.org/x'],
            'no scheme' => ['example.org/x'],
            'user and password inside' => ['https://user:pw@example.org/x'],
            'only a user' => ['https://user@example.org/x'],
            'empty' => [''],
            'javascript' => ['javascript:alert(1)'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedAddresses')]
    public function testWrongAddressesAreRefusedBeforeAnythingIsSent(string $url): void
    {
        try {
            $this->uploader(['status' => 200, 'body' => ''])->upload($url, self::REPORT);
            self::fail('expected the address to be refused');
        } catch (DiagnosticUploadException) {
            self::assertSame([], $this->calls);
        }
    }

    public function testPlainHttpIsFineForThisComputerOnly(): void
    {
        foreach (['http://localhost:8080/x', 'http://127.0.0.1/x', 'http://[::1]:9000/x'] as $url) {
            self::assertSame($url, DiagnosticUploader::validateUrl($url));
        }
    }

    public function testTooBigEmptyOrNonJsonReportsAreNeverSent(): void
    {
        foreach ([str_repeat(' ', DiagnosticUploader::MAX_BYTES) . '{}', '', 'this is not json', '{"broken":'] as $text) {
            try {
                $this->uploader(['status' => 200, 'body' => ''])->upload('https://a.example.org/x', $text);
                self::fail('expected the text to be refused');
            } catch (DiagnosticUploadException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame([], $this->calls);
    }

    public function testTheLimitItselfIsStillAllowed(): void
    {
        $text = '{"x":"' . str_repeat('a', DiagnosticUploader::MAX_BYTES - 8) . '"}';
        self::assertSame(DiagnosticUploader::MAX_BYTES, strlen($text));

        $this->uploader(['status' => 200, 'body' => ''])->upload('https://a.example.org/x', $text);

        self::assertCount(1, $this->calls);
    }

    public function testRealCurlPostsJsonWithTheTokenToTheReceiver(): void
    {
        $server = FakeOllamaServer::start([]);
        try {
            $message = (new DiagnosticUploader(DiagnosticUploader::overCurl(), 'tok-1'))->upload($server->url . '/diag/ok', self::REPORT);
            $seen = $server->uploads();
        } finally {
            $server->stop();
        }

        self::assertStringContainsString('(HTTP 200)', $message);
        self::assertCount(1, $seen);
        self::assertSame('POST', $seen[0]['method']);
        self::assertSame(self::REPORT, $seen[0]['body']);
        self::assertSame('application/json', $seen[0]['contentType']);
        self::assertSame('Bearer tok-1', $seen[0]['authorization']);
    }

    public function testRealCurlDoesNotFollowARedirectToAnotherHost(): void
    {
        $server = FakeOllamaServer::start([]);
        try {
            try {
                (new DiagnosticUploader(DiagnosticUploader::overCurl()))->upload($server->url . '/diag/redirect', self::REPORT);
                self::fail('expected an exception');
            } catch (DiagnosticUploadException $e) {
                self::assertStringContainsString('HTTP 302', $e->getMessage());
            }
            $seen = $server->uploads();
        } finally {
            $server->stop();
        }

        self::assertCount(1, $seen, 'exactly one request - the target of the redirect was never contacted');
    }

    public function testRealCurlReportsAServerError(): void
    {
        $server = FakeOllamaServer::start([]);
        try {
            $this->expectException(DiagnosticUploadException::class);
            $this->expectExceptionMessage('HTTP 500');
            (new DiagnosticUploader(DiagnosticUploader::overCurl()))->upload($server->url . '/diag/fail', self::REPORT);
        } finally {
            $server->stop();
        }
    }

    public function testRealCurlReportsNobodyListening(): void
    {
        $this->expectException(DiagnosticUploadException::class);
        $this->expectExceptionMessage('nicht erreichbar');

        (new DiagnosticUploader(DiagnosticUploader::overCurl(), '', 3))->upload('http://127.0.0.1:1/x', self::REPORT);
    }

    public function testTheHostIsShownWithItsPort(): void
    {
        self::assertSame('hooks.example.org', DiagnosticUploader::hostOf('https://hooks.example.org/a/b'));
        self::assertSame('127.0.0.1:5678', DiagnosticUploader::hostOf('http://127.0.0.1:5678/webhook'));
    }
}
