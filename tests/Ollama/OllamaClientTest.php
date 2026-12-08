<?php

declare(strict_types=1);

namespace App\Tests\Ollama;

use App\Ollama\OllamaClient;
use App\Ollama\OllamaClientException;
use PHPUnit\Framework\TestCase;

final class OllamaClientTest extends TestCase
{
    private OllamaClient $client;

    protected function setUp(): void
    {
        $host = getenv('OLLAMA_TEST_HOST') ?: 'http://localhost:11434';
        $this->client = new OllamaClient($host);

        try {
            $this->client->version();
        } catch (\Throwable) {
            self::markTestSkipped("Ollama not reachable at {$host} - set OLLAMA_TEST_HOST to point at a real instance");
        }
    }

    public function testVersion(): void
    {
        $version = $this->client->version();

        self::assertArrayHasKey('version', $version);
    }

    public function testListModels(): void
    {
        $models = $this->client->listModels();

        self::assertNotEmpty($models, 'expected at least one model on this Ollama instance');
        self::assertArrayHasKey('name', $models[0]);
        self::assertArrayHasKey('digest', $models[0]);
    }

    public function testPullUnknownModelThrows(): void
    {
        // A pull request against a real instance: opt-in only (the fake-server tests cover this without risk)
        if (getenv('OLLAMA_TEST_ALLOW_PULL') !== '1') {
            self::markTestSkipped('sends a pull request to the real Ollama instance - set OLLAMA_TEST_ALLOW_PULL=1 to allow it');
        }
        $this->expectException(OllamaClientException::class);

        $this->client->pullModel('this-model-definitely-does-not-exist-xyz');
    }
}
