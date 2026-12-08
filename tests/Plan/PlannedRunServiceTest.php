<?php

declare(strict_types=1);

namespace App\Tests\Plan;

use App\Docker\DockerClient;
use App\Plan\Activity\ActivityProvider;
use App\Plan\Activity\ActivityReport;
use App\Plan\Activity\ActivityService;
use App\Plan\PlannedRun;
use App\Plan\PlannedRunRepository;
use App\Plan\PlannedRunService;
use App\Status\ContainerStatus;
use App\Status\StatusRepository;
use App\Storage\Database;
use App\Update\JobLauncher;
use App\Update\UpdateJobStore;
use PHPUnit\Framework\TestCase;

final class PlannedRunServiceTest extends TestCase
{
    private Database $db;
    private PlannedRunRepository $runs;
    private UpdateJobStore $jobs;
    /** @var string[][] */
    private array $launched = [];
    /** @var string[][] */
    private array $notices = [];
    private string $jobDir;

    protected function setUp(): void
    {
        $this->db = new Database(':memory:');
        $this->runs = new PlannedRunRepository($this->db);
        $this->jobDir = sys_get_temp_dir() . '/stackwart-plan-' . bin2hex(random_bytes(4));
        $this->jobs = new UpdateJobStore($this->jobDir);

        (new StatusRepository($this->db))->saveContainers([
            new ContainerStatus('n8n', 'running', 'n8nio/n8n:2', null, 'monitor', 'unless-stopped', 'update_available', 'monitored', true),
            new ContainerStatus('web', 'running', 'nginx:1', null, 'monitor', 'unless-stopped', 'update_available', 'monitored', true),
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->jobDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->jobDir)) {
            rmdir($this->jobDir);
        }
    }

    public function testNothingHappensBeforeTheOrderedTime(): void
    {
        $this->runs->create(['web'], 5000, false, 5000);

        $this->service(busyN8n: false)->tick(4999);

        self::assertSame([], $this->launched);
        self::assertNotNull($this->runs->pending());
    }

    public function testStartsAtTheOrderedTimeAndTellsTheUser(): void
    {
        $run = $this->runs->create(['web', 'n8n'], 5000, false, 5000);

        $this->service(busyN8n: true)->tick(5000); // busy does not matter: the user did not ask to wait

        self::assertSame([['web', 'n8n']], $this->launched);
        self::assertNull($this->runs->pending());
        self::assertStringContainsString('Update-Lauf gestartet', $this->notices[0][0]);
        self::assertSame(PlannedRun::STARTED, $this->statusOf($run->id));
    }

    public function testWaitingForIdleHoldsBackWhileAContainerIsBusy(): void
    {
        $this->runs->create(['n8n'], 5000, true, 9000);

        $this->service(busyN8n: true)->tick(6000);

        self::assertSame([], $this->launched);
        self::assertNotNull($this->runs->pending(), 'still waiting, not dropped');
        self::assertSame([], $this->notices);
    }

    public function testWaitingForIdleStartsOnceNothingIsRunning(): void
    {
        $this->runs->create(['n8n'], 5000, true, 9000);

        $this->service(busyN8n: false)->tick(6000);

        self::assertSame([['n8n']], $this->launched);
    }

    public function testWaitGivesUpAtTheDeadlineAndNeverForcesTheUpdateThrough(): void
    {
        $run = $this->runs->create(['n8n'], 5000, true, 9000);

        $this->service(busyN8n: true)->tick(9000);

        self::assertSame([], $this->launched, 'activity is never overridden');
        self::assertSame(PlannedRun::EXPIRED, $this->statusOf($run->id));
        self::assertStringContainsString('nicht durchgeführt', $this->notices[0][0]);
        self::assertStringContainsString('n8n', $this->notices[0][1]);
    }

    public function testWaitsWhileAnotherUpdateRunIsStillGoing(): void
    {
        $this->runs->create(['web'], 5000, false, 5000);
        $this->jobs->create(['something']); // status "running"

        $this->service(busyN8n: false)->tick(6000);

        self::assertSame([], $this->launched);
        self::assertNotNull($this->runs->pending());
    }

    private function statusOf(int $id): string
    {
        $stmt = $this->db->pdo->prepare('SELECT status FROM planned_run WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return (string) $stmt->fetchColumn();
    }

    private function service(bool $busyN8n): PlannedRunService
    {
        $provider = new class ($busyN8n) implements ActivityProvider {
            public function __construct(private readonly bool $busy)
            {
            }

            public function describe(): ActivityReport
            {
                return new ActivityReport(true, $this->busy, $this->busy ? ['Workflow'] : []);
            }
        };

        // "web" is not n8n: it would be judged by CPU through Docker, which this
        // test must not touch - so only n8n is ever asked about.
        $activity = new ActivityService(new DockerClient('unix:///nonexistent.sock'), 'n8n', static fn () => $provider);

        $launcher = new class ($this->launched) implements JobLauncher {
            public function __construct(private array &$launched)
            {
            }

            public function launch(array $names): array
            {
                $this->launched[] = $names;

                return ['id' => 'x'];
            }
        };

        return new PlannedRunService(
            $this->runs,
            $activity,
            $launcher,
            new StatusRepository($this->db),
            $this->jobs,
            function (string $title, string $message): void {
                $this->notices[] = [$title, $message];
            },
        );
    }
}
