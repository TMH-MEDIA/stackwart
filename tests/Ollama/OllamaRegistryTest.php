<?php

declare(strict_types=1);

namespace App\Tests\Ollama;

use App\Ollama\OllamaRegistry;
use App\Ollama\OllamaRegistryException;
use App\Tests\Support\FakeOllamaServer;
use PHPUnit\Framework\TestCase;

/**
 * The quick "is it current" check: the digest of the installed model equals the
 * SHA-256 of the registry's manifest body. Against a FAKE registry only.
 */
final class OllamaRegistryTest extends TestCase
{
    private ?FakeOllamaServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    public function testTheDigestIsTheSha256OfTheManifestBody(): void
    {
        $body = '{"schemaVersion":2,"layers":[{"digest":"sha256:1"}]}';
        $this->server = FakeOllamaServer::start(['registry' => ['mistral:latest' => $body, 'someone/model:7b' => $body . 'x']]);
        $registry = new OllamaRegistry($this->server->url);

        self::assertSame('sha256:' . hash('sha256', $body), $registry->digestOf('mistral'));
        self::assertSame('sha256:' . hash('sha256', $body), $registry->digestOf('mistral:latest'));
        self::assertSame('sha256:' . hash('sha256', $body . 'x'), $registry->digestOf('someone/model:7b'));
    }

    public function testAnUnknownModelIsExplainedNotAFatalError(): void
    {
        $this->server = FakeOllamaServer::start([]);

        $this->expectException(OllamaRegistryException::class);
        $this->expectExceptionMessage('nicht gefunden');

        (new OllamaRegistry($this->server->url))->digestOf('my-own-model');
    }

    public function testARegistryErrorNamesTheStatus(): void
    {
        $this->server = FakeOllamaServer::start(['registryStatus' => 503]);

        $this->expectException(OllamaRegistryException::class);
        $this->expectExceptionMessage('HTTP 503');

        (new OllamaRegistry($this->server->url))->digestOf('mistral');
    }

    public function testOfflineSaysSoQuickly(): void
    {
        $started = microtime(true);
        try {
            (new OllamaRegistry('http://127.0.0.1:1', 2, 3))->digestOf('mistral');
            self::fail('expected an exception');
        } catch (OllamaRegistryException $e) {
            self::assertStringContainsString('nicht erreichbar', $e->getMessage());
        }
        self::assertLessThan(5.0, microtime(true) - $started);
    }

    public function testNamesAreMappedTheWayTheRegistryExpectsThem(): void
    {
        self::assertSame(['library/mistral', 'latest'], OllamaRegistry::split('mistral'));
        self::assertSame(['library/llama3', '8b'], OllamaRegistry::split('llama3:8b'));
        self::assertSame(['someone/model', 'q4'], OllamaRegistry::split('someone/model:q4'));
        self::assertSame(['someone/model', 'latest'], OllamaRegistry::split('someone/model'));
    }

    public function testModelsFromOtherRegistriesAreRecognised(): void
    {
        self::assertTrue(OllamaRegistry::isOllamaRegistryModel('mistral:latest'));
        self::assertTrue(OllamaRegistry::isOllamaRegistryModel('someone/model:7b'));
        self::assertFalse(OllamaRegistry::isOllamaRegistryModel('hf.co/user/model:Q4'));
        self::assertFalse(OllamaRegistry::isOllamaRegistryModel('localhost:5000/model:1'));
    }
}
