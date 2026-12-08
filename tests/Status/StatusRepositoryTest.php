<?php

declare(strict_types=1);

namespace App\Tests\Status;

use App\Docker\DockerDesktopStatus;
use App\Status\ContainerStatus;
use App\Status\StatusRepository;
use App\Storage\Database;
use PHPUnit\Framework\TestCase;

final class StatusRepositoryTest extends TestCase
{
    private StatusRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new StatusRepository(new Database(':memory:'));
    }

    public function testNothingStoredYetMeansNull(): void
    {
        self::assertNull($this->repository->loadContainers());
        self::assertNull($this->repository->loadDockerDesktop());
    }

    public function testContainerStatusesSurviveAStoreAndLoadWithTheirTimestamp(): void
    {
        $original = [
            new ContainerStatus('web', 'running', 'nginx:latest', null, 'monitor', 'unless-stopped', 'update_available', 'monitored', true, null, null, null, 'sha256:abc'),
            new ContainerStatus('db', 'running', 'mssql:2025', 'project-a', 'monitor', 'no', 'update_available', 'monitored', true, null, 'von Compose verwaltet', null, 'sha256:def'),
            ContainerStatus::notRunning('batch', 'exited', 'alpine:3', 'compose', 'monitor', 'no'),
            ContainerStatus::failed('broken', 'x:1', null, 'monitor', 'no', 'Registry nicht erreichbar'),
        ];

        $this->repository->saveContainers($original, now: 1_700_000_000);
        $loaded = $this->repository->loadContainers();

        self::assertSame(1_700_000_000, $loaded['checkedAt']);
        self::assertEquals($original, $loaded['statuses']);
    }

    public function testSavingAgainReplacesTheEarlierResult(): void
    {
        $this->repository->saveContainers([ContainerStatus::notRunning('a', 'exited', 'i', null, 'monitor', 'no')], now: 1);
        $this->repository->saveContainers([ContainerStatus::notRunning('b', 'exited', 'i', null, 'monitor', 'no')], now: 2);

        $loaded = $this->repository->loadContainers();

        self::assertSame(2, $loaded['checkedAt']);
        self::assertCount(1, $loaded['statuses']);
        self::assertSame('b', $loaded['statuses'][0]->name);
    }

    public function testApplyRules(): void
    {
        $ok = new ContainerStatus('a', 'running', 'i', null, 'monitor', 'no', updateAvailable: true);
        $blocked = new ContainerStatus('b', 'running', 'i', 'stack', 'monitor', 'no', updateAvailable: true, applyBlocker: 'von Compose verwaltet');
        $none = new ContainerStatus('c', 'running', 'i', null, 'monitor', 'no');
        $failed = new ContainerStatus('d', 'running', 'i', null, 'monitor', 'no', updateAvailable: true, error: 'boom');

        self::assertTrue($ok->canApply());
        self::assertFalse($blocked->canApply());
        self::assertFalse($none->canApply());
        self::assertFalse($failed->canApply());
    }

    public function testDockerDesktopStatusRoundTrip(): void
    {
        $status = new DockerDesktopStatus(true, '29.6.2', '4.85.0', '4.94.0', '2026-10-05', true, 'https://docs.docker.com/desktop/release-notes/');

        $this->repository->saveDockerDesktop($status, now: 42);
        $loaded = $this->repository->loadDockerDesktop();

        self::assertSame(42, $loaded['checkedAt']);
        self::assertEquals($status, $loaded['status']);
    }
}
