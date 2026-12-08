<?php

declare(strict_types=1);

namespace App\Tests\Task;

use App\Task\TaskKind;
use App\Task\TaskStore;
use App\Update\UpdateException;
use PHPUnit\Framework\TestCase;

final class TaskStoreTest extends TestCase
{
    private string $dir;
    private TaskStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/taskstore-test-' . bin2hex(random_bytes(4));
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

    public function testNoTaskYetMeansNull(): void
    {
        self::assertNull($this->store->latest(TaskKind::REFRESH));
        self::assertFalse($this->store->isRunning(TaskKind::REFRESH));
    }

    public function testCreateWritesARunningTask(): void
    {
        $task = $this->store->create(TaskKind::OLLAMA_STATUS, ['a', 'b']);

        self::assertSame('running', $task['status']);
        self::assertSame(['a', 'b'], array_column($task['items'], 'name'));
        self::assertTrue($this->store->isRunning(TaskKind::OLLAMA_STATUS), 'still starting up counts as running');
        self::assertSame($task['id'], $this->store->latest(TaskKind::OLLAMA_STATUS)['id']);
    }

    public function testKindsAreIndependentButEachOnlyRunsOnce(): void
    {
        $this->store->create(TaskKind::REFRESH);
        $this->store->create(TaskKind::OLLAMA_STATUS); // another kind: fine
        self::assertTrue($this->store->isRunning(TaskKind::OLLAMA_STATUS));

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('läuft bereits');

        $this->store->create(TaskKind::REFRESH);
    }

    public function testAFinishedTaskMakesRoomForTheNextAndCanBeDismissed(): void
    {
        $task = $this->store->create(TaskKind::REFRESH);
        $task['status'] = 'finished';
        $this->store->save($task);

        self::assertFalse($this->store->isRunning(TaskKind::REFRESH));
        $this->store->dismiss(TaskKind::REFRESH);
        self::assertNull($this->store->latest(TaskKind::REFRESH));

        $this->store->create(TaskKind::REFRESH);
        self::assertTrue($this->store->isRunning(TaskKind::REFRESH));
    }

    public function testARunningTaskCannotBeDismissed(): void
    {
        $this->store->create(TaskKind::REFRESH);

        $this->expectException(UpdateException::class);

        $this->store->dismiss(TaskKind::REFRESH);
    }

    public function testADeadProcessShowsUpAsInterruptedNotForeverRunning(): void
    {
        if (!is_dir('/proc')) {
            self::markTestSkipped('process check needs /proc (Linux)');
        }

        $task = $this->store->create(TaskKind::REFRESH);
        $task['pid'] = 4_000_000; // no such process
        $this->store->save($task);

        self::assertSame('interrupted', $this->store->latest(TaskKind::REFRESH)['status']);
        self::assertFalse($this->store->isRunning(TaskKind::REFRESH), 'a crashed task must not block all future ones');
    }

    public function testATaskThatNeverFinishesIsGivenUpOnAfterHours(): void
    {
        $task = $this->store->create(TaskKind::OLLAMA_STATUS);
        $task['startedAt'] = time() - 13 * 3600;
        $task['pid'] = getmypid(); // alive, but far too old
        $this->store->save($task);

        self::assertSame('interrupted', $this->store->latest(TaskKind::OLLAMA_STATUS)['status']);
    }

    public function testAnUnknownKindIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->store->latest('../../etc/passwd');
    }
}
