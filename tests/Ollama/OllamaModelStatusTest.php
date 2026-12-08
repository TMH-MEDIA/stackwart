<?php

declare(strict_types=1);

namespace App\Tests\Ollama;

use App\Ollama\OllamaInventory;
use App\Ollama\OllamaModelRow;
use App\Ollama\OllamaModelStatus;
use App\Ollama\OllamaRegistry;
use App\Status\StatusRepository;
use App\Storage\Database;
use App\Tests\Support\FakeOllamaServer;
use PHPUnit\Framework\TestCase;

final class OllamaModelStatusTest extends TestCase
{
    private ?FakeOllamaServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    /**
     * @param array<string, mixed> $state
     */
    private function setUpServer(array $state): void
    {
        $this->server = FakeOllamaServer::start($state);
    }

    /**
     * @return array<string, OllamaModelRow> by name
     */
    private function rows(OllamaModelStatus $status, StatusRepository $repo, array $configured): array
    {
        $installed = (new OllamaInventory($this->server->url))->fetch();
        $rows = [];
        foreach (OllamaModelStatus::rows($installed, $configured, $repo->loadOllamaModels()) as $row) {
            $rows[$row->name] = $row;
        }

        return $rows;
    }

    public function testEveryKindOfStatus(): void
    {
        $same = '{"v":1}';
        $this->setUpServer([
            'models' => [
                ['name' => 'current:latest', 'digest' => FakeOllamaServer::digestOf($same), 'size' => 1_000_000_000, 'modified_at' => '2026-09-12T10:11:12.123456789+02:00'],
                ['name' => 'outdated:7b', 'digest' => FakeOllamaServer::digestOf('{"old":1}'), 'size' => 2_000_000_000],
                ['name' => 'homemade:latest', 'digest' => 'abc', 'size' => 5],
                ['name' => 'hf.co/user/model:Q4', 'digest' => 'def', 'size' => 5],
                ['name' => 'unchecked:latest', 'digest' => 'ghi', 'size' => 5],
            ],
            'registry' => ['current:latest' => $same, 'outdated:7b' => '{"new":2}', 'unchecked:latest' => '{"u":1}'],
        ]);
        $repo = new StatusRepository(new Database(':memory:'));
        $status = new OllamaModelStatus(new OllamaRegistry($this->server->url), $repo);
        $installed = (new OllamaInventory($this->server->url))->fetch();

        // before any check: nothing is known yet
        self::assertSame(OllamaModelRow::UNCHECKED, $this->rows($status, $repo, [])['current:latest']->status);

        $status->check($installed, ['current', 'gone-model']);
        $rows = $this->rows($status, $repo, ['current', 'gone-model']);

        self::assertSame(OllamaModelRow::CURRENT, $rows['current:latest']->status);
        self::assertTrue($rows['current:latest']->configured);
        self::assertSame(OllamaModelRow::UPDATE, $rows['outdated:7b']->status);
        self::assertSame(OllamaModelRow::UNKNOWN, $rows['homemade:latest']->status);
        self::assertStringContainsString('nicht gefunden', (string) $rows['homemade:latest']->reason);
        self::assertSame(OllamaModelRow::UNKNOWN, $rows['hf.co/user/model:Q4']->status);
        self::assertStringContainsString('nicht aus der Ollama-Registry', (string) $rows['hf.co/user/model:Q4']->reason);
        self::assertSame(OllamaModelRow::MISSING, $rows['gone-model:latest']->status);
        self::assertFalse($rows['gone-model:latest']->installed);
        self::assertSame('2026-09-12T10:11:12.123456789+02:00', $rows['current:latest']->modifiedAt);
        self::assertSame(12, strlen($rows['current:latest']->shortDigest()));
        self::assertNotNull($repo->loadOllamaModels(), 'the result is stored with its time');
    }

    public function testTheTableIsInstalledModelsFirstThenTheMonitoredOnesThatAreMissing(): void
    {
        $this->setUpServer(['models' => [['name' => 'b:latest', 'digest' => 'x', 'size' => 1], ['name' => 'a:latest', 'digest' => 'y', 'size' => 1]]]);
        $installed = (new OllamaInventory($this->server->url))->fetch();

        $rows = OllamaModelStatus::rows($installed, ['zeta', 'a'], null);

        self::assertSame(['a:latest', 'b:latest', 'zeta:latest'], array_map(static fn (OllamaModelRow $r) => $r->name, $rows), 'sorted installed, then missing; "a" and "a:latest" are one model');
    }

    public function testAfterADownloadTheSameStoredAnswerSaysCurrent(): void
    {
        $this->setUpServer([
            'models' => [['name' => 'm:latest', 'digest' => 'old', 'size' => 1]],
            'registry' => ['m:latest' => '{"new":1}'],
            'catalog' => ['m'],
        ]);
        $repo = new StatusRepository(new Database(':memory:'));
        $status = new OllamaModelStatus(new OllamaRegistry($this->server->url), $repo);
        $status->check((new OllamaInventory($this->server->url))->fetch(), []);
        self::assertSame(OllamaModelRow::UPDATE, $this->rows($status, $repo, [])['m:latest']->status);

        (new \App\Ollama\OllamaClient($this->server->url))->pullModel('m'); // the fake leaves sha256(manifest) behind

        self::assertSame(OllamaModelRow::CURRENT, $this->rows($status, $repo, [])['m:latest']->status, 'the digest in /api/tags matches the stored registry digest, no new check needed');
    }

    public function testADeadRegistryIsReportedOnceNotTimedOutPerModel(): void
    {
        $this->setUpServer(['models' => [['name' => 'a:latest', 'digest' => 'x', 'size' => 1], ['name' => 'b:latest', 'digest' => 'y', 'size' => 1], ['name' => 'c:latest', 'digest' => 'z', 'size' => 1]]]);
        $repo = new StatusRepository(new Database(':memory:'));
        $status = new OllamaModelStatus(new OllamaRegistry('http://192.0.2.1', 1, 2), $repo); // black hole
        $installed = (new OllamaInventory($this->server->url))->fetch();

        $started = microtime(true);
        $stored = $status->check($installed, []);

        self::assertLessThan(3.5, microtime(true) - $started, 'one connect timeout, not three');
        foreach (['a:latest', 'b:latest', 'c:latest'] as $name) {
            self::assertNull($stored['models'][$name]['remoteDigest']);
            self::assertStringContainsString('nicht erreichbar', (string) $stored['models'][$name]['error']);
        }
    }

    public function testNamesAreNormalised(): void
    {
        self::assertSame('llama3:latest', OllamaModelStatus::normalize('llama3'));
        self::assertSame('llama3:8b', OllamaModelStatus::normalize('llama3:8b'));
        self::assertTrue(OllamaModelStatus::sameDigest('sha256:ABC', 'abc'));
    }
}
