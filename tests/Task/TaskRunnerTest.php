<?php

declare(strict_types=1);

namespace App\Tests\Task;

use App\Docker\DockerDesktopStatus;
use App\Status\ContainerStatus;
use App\Status\RefreshResult;
use App\Task\RefreshSummary;
use App\Task\TaskKind;
use App\Task\TaskReporter;
use App\Task\TaskRunner;
use App\Task\TaskStore;
use App\Update\UpdateException;
use PHPUnit\Framework\TestCase;

final class TaskRunnerTest extends TestCase
{
    private string $dir;
    private TaskStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/taskrunner-test-' . bin2hex(random_bytes(4));
        $this->store = new TaskStore($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    public function testRunsTheHandlerAndStoresTheSummary(): void
    {
        $task = $this->store->create(TaskKind::REFRESH);
        $runner = new TaskRunner($this->store, [TaskKind::REFRESH => static fn (TaskReporter $r): string => 'alles gut']);

        $runner->run(TaskKind::REFRESH, $task['id']);

        $done = $this->store->latest(TaskKind::REFRESH);
        self::assertSame('finished', $done['status']);
        self::assertSame('alles gut', $done['summary']);
        self::assertNull($done['error']);
        self::assertSame(getmypid(), $done['pid']);
        self::assertNotNull($done['finishedAt']);
        self::assertFalse($this->store->isRunning(TaskKind::REFRESH));
    }

    public function testAThrowingHandlerEndsTheTaskAsFailedWithTheMessage(): void
    {
        $task = $this->store->create(TaskKind::REFRESH);
        $runner = new TaskRunner($this->store, [TaskKind::REFRESH => static function (TaskReporter $r): string {
            throw new \RuntimeException('Docker nicht erreichbar');
        }]);

        $runner->run(TaskKind::REFRESH, $task['id']);

        $done = $this->store->latest(TaskKind::REFRESH);
        self::assertSame('failed', $done['status']);
        self::assertSame('Docker nicht erreichbar', $done['error']);
        self::assertFalse($this->store->isRunning(TaskKind::REFRESH), 'a failed task must not block the next one');
    }

    public function testRefusesAnUnknownTaskId(): void
    {
        $this->store->create(TaskKind::REFRESH);
        $runner = new TaskRunner($this->store, [TaskKind::REFRESH => static fn (TaskReporter $r): string => 'x']);

        $this->expectException(UpdateException::class);

        $runner->run(TaskKind::REFRESH, 'not-the-id');
    }

    public function testProgressIsVisibleWhileTheHandlerStillRuns(): void
    {
        $task = $this->store->create(TaskKind::OLLAMA_STATUS);
        $seenWhileRunning = null;
        $runner = new TaskRunner($this->store, [TaskKind::OLLAMA_STATUS => function (TaskReporter $r) use (&$seenWhileRunning): string {
            $r->setItems(['a', 'b']);
            $r->update('a', 'done', 'aktuell');
            $r->update('b', 'running');
            $seenWhileRunning = $this->store->latest(TaskKind::OLLAMA_STATUS);

            return 'fertig';
        }]);

        $runner->run(TaskKind::OLLAMA_STATUS, $task['id']);

        self::assertSame('running', $seenWhileRunning['status']);
        self::assertSame(['done', 'running'], array_column($seenWhileRunning['items'], 'state'));
        self::assertSame(['done', 'running'], array_column($this->store->latest(TaskKind::OLLAMA_STATUS)['items'], 'state'));
    }

    public function testRefreshSummaryTexts(): void
    {
        $nothing = new RefreshResult([new ContainerStatus('a', 'running', 'img', null, 'monitor', 'no')], null);
        self::assertSame('Geprüft: bei den Containern ist nichts zu aktualisieren.', RefreshSummary::of($nothing));

        $some = new RefreshResult(
            [new ContainerStatus('a', 'running', 'img', null, 'monitor', 'no', updateAvailable: true), new ContainerStatus('b', 'running', 'img', null, 'monitor', 'no', updateAvailable: true)],
            new DockerDesktopStatus(true, '27', '4.85', '4.96', '2026-10-01', true, 'https://example.invalid'),
        );
        self::assertSame('Geprüft: 2 Container-Update(s) verfügbar, Docker Desktop 4.85 -> 4.96 verfügbar.', RefreshSummary::of($some));
    }
}
