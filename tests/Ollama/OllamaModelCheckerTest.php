<?php

declare(strict_types=1);

namespace App\Tests\Ollama;

use App\Ollama\OllamaClient;
use App\Ollama\OllamaModelChecker;
use PHPUnit\Framework\TestCase;

final class OllamaModelCheckerTest extends TestCase
{
    private OllamaModelChecker $checker;

    protected function setUp(): void
    {
        $host = getenv('OLLAMA_TEST_HOST') ?: 'http://localhost:11434';
        $client = new OllamaClient($host);

        try {
            $models = $client->listModels();
        } catch (\Throwable) {
            self::markTestSkipped("Ollama not reachable at {$host} - set OLLAMA_TEST_HOST to point at a real instance");
        }

        if (empty($models)) {
            self::markTestSkipped('no models present on this Ollama instance to check against');
        }

        $this->checker = new OllamaModelChecker($client);
    }

    public function testReportsUpToDateForAlreadyPresentModel(): void
    {
        // Deliberately only exercises an already-pulled model (smallest
        // available, nomic-embed-text) - this hits the *real*, shared Ollama
        // instance (unlike the disposable containers the Docker tests use),
        // so we must never trigger a download of a model that isn't already
        // there.
        // check() pulls: against the real instance only when explicitly allowed
        // (the fake-server tests cover the same logic without any risk).
        if (getenv('OLLAMA_TEST_ALLOW_PULL') !== '1') {
            self::markTestSkipped('pulls from the real Ollama instance - set OLLAMA_TEST_ALLOW_PULL=1 to allow it');
        }
        $result = $this->checker->check('nomic-embed-text');

        self::assertFalse($result->updateAvailable);
        self::assertNotNull($result->oldDigest);
        self::assertSame($result->oldDigest, $result->newDigest);
    }

    public function testMissingModelIsSkippedWithoutAnyDownloadByDefault(): void
    {
        // A model that isn't on the instance must NOT be pulled unless
        // pull_missing is on - a typo/placeholder in the config would
        // otherwise start a multi-GB download. This name doesn't exist
        // anywhere, so if the guard failed this would error out instead.
        $result = $this->checker->check('definitely-not-a-real-model-xyz');

        self::assertTrue($result->skippedMissing);
        self::assertFalse($result->updateAvailable);
        self::assertNull($result->oldDigest);
    }
}
