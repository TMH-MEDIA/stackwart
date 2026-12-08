<?php

declare(strict_types=1);

namespace App\Tests\Task;

use App\Ollama\OllamaClient;
use App\Ollama\OllamaInventory;
use App\Ollama\OllamaModelRow;
use App\Ollama\OllamaModelStatus;
use App\Ollama\OllamaRegistry;
use App\Status\StatusRepository;
use App\Storage\Database;
use App\Task\OllamaPullTask;
use App\Task\OllamaStatusTask;
use App\Task\TaskKind;
use App\Task\TaskReporter;
use App\Task\TaskRunner;
use App\Task\TaskStore;
use App\Tests\Support\FakeOllamaServer;
use PHPUnit\Framework\TestCase;

/**
 * The two Ollama background tasks (quick status check, download) against a FAKE Ollama and registry.
 */
final class OllamaTasksTest extends TestCase
{
    private string $dir;
    private TaskStore $store;
    private StatusRepository $repo;
    private FakeOllamaServer $server;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ollamatasks-test-' . bin2hex(random_bytes(4));
        $this->store = new TaskStore($this->dir);
        $this->repo = new StatusRepository(new Database(':memory:'));
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    private function fake(array $state): void
    {
        $this->server = FakeOllamaServer::start($state);
    }

    private function modelStatus(): OllamaModelStatus
    {
        return new OllamaModelStatus(new OllamaRegistry($this->server->url), $this->repo);
    }

    public function testTheStatusTaskComparesWithTheRegistryDownloadsNothingAndStoresTheAnswer(): void
    {
        $this->fake([
            'models' => [
                ['name' => 'a:latest', 'digest' => FakeOllamaServer::digestOf('A'), 'size' => 1],
                ['name' => 'b:latest', 'digest' => 'old', 'size' => 1],
                ['name' => 'c:latest', 'digest' => 'c', 'size' => 1],
            ],
            'registry' => ['a:latest' => 'A', 'b:latest' => 'B-new'],
            'catalog' => ['a', 'b', 'c'],
        ]);
        $task = $this->store->create(TaskKind::OLLAMA_STATUS);
        $runner = new TaskRunner($this->store, [TaskKind::OLLAMA_STATUS => fn (TaskReporter $r): string => OllamaStatusTask::run(new OllamaInventory($this->server->url), $this->modelStatus(), ['a'], $r)]);

        $runner->run(TaskKind::OLLAMA_STATUS, $task['id']);

        $done = $this->store->latest(TaskKind::OLLAMA_STATUS);
        self::assertSame('finished', $done['status']);
        self::assertSame('3 Modell(e) geprüft: 1 aktuell, 1 neuer Stand verfügbar, 1 nicht prüfbar.', $done['summary']);
        self::assertSame([], $this->server->pulls(), 'checking never downloads');
        self::assertNotNull($this->repo->loadOllamaModels());
    }

    public function testTheStatusTaskFailsWithTheExplanationWhenOllamaIsDown(): void
    {
        $this->fake([]);
        $task = $this->store->create(TaskKind::OLLAMA_STATUS);
        $runner = new TaskRunner($this->store, [TaskKind::OLLAMA_STATUS => fn (TaskReporter $r): string => OllamaStatusTask::run(new OllamaInventory('http://127.0.0.1:1', null, 20, 1, 2), $this->modelStatus(), [], $r)]);

        $runner->run(TaskKind::OLLAMA_STATUS, $task['id']);

        $done = $this->store->latest(TaskKind::OLLAMA_STATUS);
        self::assertSame('failed', $done['status']);
        self::assertStringContainsString('nicht erreichbar', (string) $done['error']);
    }

    public function testThePullTaskLoadsEachModelInTurnShowsProgressAndRechecksAtTheEnd(): void
    {
        $this->fake([
            'models' => [['name' => 'a:latest', 'digest' => 'old-a', 'size' => 1], ['name' => 'b:latest', 'digest' => 'old-b', 'size' => 1]],
            'registry' => ['a:latest' => 'A2', 'b:latest' => 'B2'],
            'catalog' => ['a', 'b'],
            'pullDelayMs' => 1200,
        ]);
        $task = $this->store->create(TaskKind::OLLAMA_PULL, [], ['models' => ['a:latest', 'b:latest']]);
        $seen = [];
        $runner = new TaskRunner($this->store, [TaskKind::OLLAMA_PULL => function (TaskReporter $r) use (&$seen): string {
            $poll = function () use (&$seen): void {
                $seen[] = $this->store->latest(TaskKind::OLLAMA_PULL)['items'];
            };
            // look into the task file from a second process-like moment: right after the reporter's first writes
            $summary = OllamaPullTask::run(
                new OllamaClient($this->server->url),
                new OllamaInventory($this->server->url),
                $this->modelStatus(),
                $r->task()['args']['models'],
                ['a'],
                // the real reporter, watched: after every write the task file is read back
                new class($this->store, $r, $poll) extends TaskReporter {
                    public function __construct(TaskStore $store, private readonly TaskReporter $real, private readonly \Closure $onWrite)
                    {
                        parent::__construct($store, $real->task());
                    }

                    public function setItems(array $names): void
                    {
                        $this->real->setItems($names);
                    }

                    public function update(string $name, string $state, string $message = ''): void
                    {
                        $this->real->update($name, $state, $message);
                        ($this->onWrite)();
                    }

                    public function task(): array
                    {
                        return $this->real->task();
                    }
                },
            );

            return $summary;
        }]);

        $runner->run(TaskKind::OLLAMA_PULL, $task['id']);

        $done = $this->store->latest(TaskKind::OLLAMA_PULL);
        self::assertSame('finished', $done['status']);
        self::assertSame('2 Modell(e) geladen.', $done['summary']);
        self::assertSame(['done', 'done'], array_column($done['items'], 'state'));
        self::assertSame(['a:latest', 'b:latest'], $this->server->pulls(), 'one after the other');

        $messages = array_merge(...array_map(static fn (array $items): array => array_column($items, 'message'), $seen));
        self::assertNotEmpty(array_filter($messages, static fn (string $m): bool => str_contains($m, '%')), 'a percentage was visible while loading');

        // the status was determined anew: both are current now, without another registry check by hand
        $rows = OllamaModelStatus::rows((new OllamaInventory($this->server->url))->fetch(), [], $this->repo->loadOllamaModels());
        self::assertSame([OllamaModelRow::CURRENT, OllamaModelRow::CURRENT], array_map(static fn (OllamaModelRow $r) => $r->status, $rows));
    }

    public function testAWrongModelNameFailsThatModelWithAClearMessageAndTheNextOneStillLoads(): void
    {
        $this->fake(['models' => [], 'catalog' => ['good'], 'registry' => ['good:latest' => 'G']]);
        $task = $this->store->create(TaskKind::OLLAMA_PULL);
        $runner = new TaskRunner($this->store, [TaskKind::OLLAMA_PULL => fn (TaskReporter $r): string => OllamaPullTask::run(
            new OllamaClient($this->server->url),
            new OllamaInventory($this->server->url),
            $this->modelStatus(),
            ['typo:latest', 'good:latest'],
            [],
            $r,
        )]);

        $runner->run(TaskKind::OLLAMA_PULL, $task['id']);

        $done = $this->store->latest(TaskKind::OLLAMA_PULL);
        self::assertSame('finished', $done['status']);
        self::assertSame('1 Modell(e) geladen, 1 mit Fehler.', $done['summary']);
        self::assertSame(['failed', 'done'], array_column($done['items'], 'state'));
        self::assertStringContainsString('gibt es in der Ollama-Registry nicht', $done['items'][0]['message']);
    }

    public function testAnAbortedDownloadFailsThatModelWithAClearMessageAndNeverBlocksTheNextDownload(): void
    {
        $this->fake(['models' => [], 'catalog' => ['m', 'n'], 'pullAbort' => true]);
        $task = $this->store->create(TaskKind::OLLAMA_PULL);
        $runner = new TaskRunner($this->store, [TaskKind::OLLAMA_PULL => fn (TaskReporter $r): string => OllamaPullTask::run(
            new OllamaClient($this->server->url),
            new OllamaInventory($this->server->url),
            $this->modelStatus(),
            ['m:latest', 'n:latest'],
            [],
            $r,
        )]);

        $runner->run(TaskKind::OLLAMA_PULL, $task['id']);
        $done = $this->store->latest(TaskKind::OLLAMA_PULL);

        // "ended without confirming" is an Ollama-side failure of this model: the task goes on to the next one
        self::assertSame('finished', $done['status']);
        self::assertSame(['failed', 'failed'], array_column($done['items'], 'state'));
        self::assertStringContainsString('without confirming', $done['items'][0]['message']);
        self::assertFalse($this->store->isRunning(TaskKind::OLLAMA_PULL), 'a failed download never blocks the next one');
    }

    public function testWhenOllamaIsGoneTheRestIsNotTriedAndTheTaskFails(): void
    {
        $this->fake([]);
        $task = $this->store->create(TaskKind::OLLAMA_PULL);
        $runner = new TaskRunner($this->store, [TaskKind::OLLAMA_PULL => fn (TaskReporter $r): string => OllamaPullTask::run(
            new OllamaClient('http://127.0.0.1:1', 5, 1),
            new OllamaInventory('http://127.0.0.1:1', null, 20, 1, 2),
            $this->modelStatus(),
            ['a:latest', 'b:latest'],
            [],
            $r,
        )]);

        $runner->run(TaskKind::OLLAMA_PULL, $task['id']);
        $done = $this->store->latest(TaskKind::OLLAMA_PULL);

        self::assertSame('failed', $done['status']);
        self::assertStringContainsString('Abbruch', (string) $done['error']);
        self::assertSame(['failed', 'skipped'], array_column($done['items'], 'state'));
    }

    public function testTheTaskKeepsWhatItWasAskedToDo(): void
    {
        $task = $this->store->create(TaskKind::OLLAMA_PULL, [], ['models' => ['x:1']]);

        self::assertSame(['x:1'], $this->store->latest(TaskKind::OLLAMA_PULL)['args']['models']);
        self::assertSame($task['id'], $this->store->latest(TaskKind::OLLAMA_PULL)['id']);
        $this->fake([]); // tearDown stops it
    }
}
