<?php

declare(strict_types=1);

namespace App\Tests\Ollama;

use App\Ollama\OllamaClient;
use App\Ollama\OllamaClientException;
use App\Ollama\OllamaInventory;
use App\Ollama\OllamaModelChecker;
use App\Ollama\OllamaUnreachableException;
use App\Tests\Support\FakeOllamaServer;
use PHPUnit\Framework\TestCase;

/**
 * Ollama client, quick inventory and model check against a FAKE Ollama - these
 * tests never talk to a real instance (a pull there can download many GB).
 */
final class OllamaFakeServerTest extends TestCase
{
    private ?FakeOllamaServer $server = null;
    private ?string $cacheFile = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        if ($this->cacheFile !== null && is_file($this->cacheFile)) {
            unlink($this->cacheFile);
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    private function server(array $state = []): FakeOllamaServer
    {
        return $this->server = FakeOllamaServer::start($state);
    }

    /**
     * @return array<string, mixed>
     */
    private static function twoModels(): array
    {
        return ['models' => [
            ['name' => 'mistral:latest', 'digest' => 'd-mistral', 'size' => 4_000_000_000],
            ['name' => 'llama3:latest', 'digest' => 'd-llama', 'size' => 5_000_000_000],
        ]];
    }

    public function testListModelsReadsApiTags(): void
    {
        $client = new OllamaClient($this->server(self::twoModels())->url);

        self::assertSame(['mistral:latest', 'llama3:latest'], array_column($client->listModels(), 'name'));
    }

    public function testNothingListeningIsAnUnreachableErrorAndFast(): void
    {
        // a port nothing listens on: refused at once, no waiting for the full timeout
        $started = microtime(true);
        try {
            (new OllamaClient('http://127.0.0.1:1', timeoutSeconds: 30, connectTimeoutSeconds: 2))->listModels();
            self::fail('expected an exception');
        } catch (OllamaUnreachableException $e) {
            self::assertStringContainsString('127.0.0.1:1', $e->getMessage());
        }
        self::assertLessThan(5.0, microtime(true) - $started);
    }

    public function testAnAddressThatIsNotOllamaIsAnUnreachableError(): void
    {
        $base = $this->server()->url;

        foreach (['/html', '/empty', '/nomodels'] as $prefix) {
            try {
                (new OllamaClient($base . $prefix))->listModels();
                self::fail("expected an exception for {$prefix}");
            } catch (OllamaUnreachableException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testOllamasOwnErrorIsAClientErrorButNotUnreachable(): void
    {
        $client = new OllamaClient($this->server()->url);

        try {
            $client->pullModel('does-not-exist');
            self::fail('expected an exception');
        } catch (OllamaClientException $e) {
            self::assertNotInstanceOf(OllamaUnreachableException::class, $e);
            self::assertStringContainsString('does not exist', $e->getMessage());
        }
    }

    public function testInventoryListsTheInstalledModelsSortedAndPullsNothing(): void
    {
        $server = $this->server(self::twoModels() + ['catalog' => ['mistral', 'llama3']]);

        $result = (new OllamaInventory($server->url))->fetch();

        self::assertTrue($result->reachable);
        self::assertNull($result->error);
        self::assertSame(['llama3:latest', 'mistral:latest'], $result->modelNames());
        self::assertSame(5_000_000_000, $result->models[0]['size']);
        self::assertSame([], $server->pulls(), 'looking must never pull');
    }

    public function testInventoryExplainsAnUnreachableOllamaOnLocalhostWithTheDockerHostHint(): void
    {
        $result = (new OllamaInventory('http://localhost:1', null, 20, 1, 2))->fetch();

        self::assertFalse($result->reachable);
        self::assertSame([], $result->models);
        self::assertStringContainsString('Ollama unter http://localhost:1 nicht erreichbar', (string) $result->error);
        self::assertStringContainsString('host.docker.internal', (string) $result->error);
        self::assertStringContainsString('localhost', (string) $result->error);
    }

    public function testInventoryExplanationForOtherHostsAsksAboutAddressAndPort(): void
    {
        $result = (new OllamaInventory('http://192.0.2.1:11434', null, 20, 1, 2))->fetch();

        self::assertFalse($result->reachable);
        self::assertStringContainsString('Adresse und Port', (string) $result->error);
    }

    public function testInventoryExplainsAnAddressThatIsNotOllama(): void
    {
        $result = (new OllamaInventory($this->server()->url . '/html'))->fetch();

        self::assertFalse($result->reachable);
        self::assertStringContainsString('nicht erreichbar', (string) $result->error);
    }

    public function testInventoryRemembersTheLastAnswerForAMoment(): void
    {
        $server = $this->server(self::twoModels());
        $this->cacheFile = sys_get_temp_dir() . '/ollama-inventory-' . bin2hex(random_bytes(4)) . '.json';
        $inventory = new OllamaInventory($server->url, $this->cacheFile, 60);

        $first = $inventory->fetch();
        $server->stop();
        $this->server = null;

        $second = $inventory->fetch(); // server is gone, the cached answer is returned
        self::assertTrue($second->reachable);
        self::assertSame($first->modelNames(), $second->modelNames());

        $fresh = $inventory->fetch(fresh: true);
        self::assertFalse($fresh->reachable, 'fresh = ask again');
    }

    public function testInventoryCacheIsNotUsedForAnotherHost(): void
    {
        $server = $this->server(self::twoModels());
        $this->cacheFile = sys_get_temp_dir() . '/ollama-inventory-' . bin2hex(random_bytes(4)) . '.json';
        (new OllamaInventory($server->url, $this->cacheFile, 60))->fetch();

        $other = (new OllamaInventory('http://127.0.0.1:1', $this->cacheFile, 60, 1, 2))->fetch();

        self::assertFalse($other->reachable);
    }

    public function testCheckerReportsANewDigestAfterPullingAnUpdatedModel(): void
    {
        $server = $this->server(self::twoModels() + ['catalog' => ['mistral', 'llama3'], 'newDigests' => ['mistral:latest' => 'd-mistral-2']]);
        $checker = new OllamaModelChecker(new OllamaClient($server->url));

        $updated = $checker->check('mistral');
        $current = $checker->check('llama3');

        self::assertTrue($updated->updateAvailable);
        self::assertSame('d-mistral', $updated->oldDigest);
        self::assertSame('d-mistral-2', $updated->newDigest);
        self::assertFalse($current->updateAvailable);
        self::assertSame(['mistral:latest', 'llama3:latest'], $server->pulls());
    }

    public function testCheckerSkipsAMissingModelWithoutPulling(): void
    {
        $server = $this->server(self::twoModels() + ['catalog' => ['qwen']]);

        $result = (new OllamaModelChecker(new OllamaClient($server->url)))->check('qwen');

        self::assertTrue($result->skippedMissing);
        self::assertSame([], $server->pulls());
    }
}
