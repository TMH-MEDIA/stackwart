<?php

declare(strict_types=1);

namespace App\Tests\Update;

use App\Update\UpdateException;
use App\Update\UpdateJobStore;
use PHPUnit\Framework\TestCase;

final class UpdateJobStoreTest extends TestCase
{
    private string $dir;
    private UpdateJobStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/jobstore-test-' . bin2hex(random_bytes(4));
        $this->store = new UpdateJobStore($this->dir);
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

    public function testNoRunYetMeansNull(): void
    {
        self::assertNull($this->store->latest());
        self::assertFalse($this->store->isRunning());
    }

    public function testCreateWritesAPendingRunThatCountsAsRunning(): void
    {
        $job = $this->store->create(['n8n', 'web']);

        self::assertSame('running', $job['status']);
        self::assertSame(['n8n', 'web'], array_column($job['items'], 'name'));
        self::assertSame(['pending', 'pending'], array_column($job['items'], 'state'));
        self::assertTrue($this->store->isRunning(), 'still starting up (pid 0, started just now) counts as running');
        self::assertSame($job['id'], $this->store->latest()['id']);
    }

    public function testASecondRunCannotStartWhileOneIsGoing(): void
    {
        $this->store->create(['a']);

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('läuft bereits');

        $this->store->create(['b']);
    }

    public function testAFinishedRunMakesRoomForTheNextAndCanBeDismissed(): void
    {
        $job = $this->store->create(['a']);
        $job['status'] = 'finished';
        $job['finishedAt'] = time();
        $this->store->save($job);

        self::assertFalse($this->store->isRunning());

        $this->store->dismiss();
        self::assertNull($this->store->latest());

        $this->store->create(['b']); // no exception
        self::assertTrue($this->store->isRunning());
    }

    public function testADeadProcessShowsUpAsInterruptedNotForeverRunning(): void
    {
        if (!is_dir('/proc')) {
            self::markTestSkipped('process check needs /proc (Linux)');
        }

        $job = $this->store->create(['a']);
        $job['pid'] = 4_000_000; // no such process
        $this->store->save($job);

        self::assertSame('interrupted', $this->store->latest()['status']);
        self::assertFalse($this->store->isRunning(), 'a crashed run must not block all future runs');
    }

    public function testARunThatNeverFinishesIsGivenUpOnAfterHours(): void
    {
        $job = $this->store->create(['a']);
        $job['startedAt'] = time() - 7 * 3600;
        $job['pid'] = getmypid(); // alive, but far too old
        $this->store->save($job);

        self::assertSame('interrupted', $this->store->latest()['status']);
    }

    public function testRunningRunCannotBeDismissed(): void
    {
        $this->store->create(['a']);

        $this->expectException(UpdateException::class);

        $this->store->dismiss();
    }
}
