<?php

declare(strict_types=1);

namespace App\Tests\Check;

use App\Check\CheckContext;
use App\Check\CheckItem;
use App\Check\CheckReport;
use App\Check\Probes;
use App\Check\SystemCheck;
use App\Schedule\SchedulerHeartbeat;
use App\Status\StatusRepository;
use App\Storage\Database;
use App\Task\SystemCheckTask;
use App\Task\TaskKind;
use App\Task\TaskReporter;
use App\Task\TaskRunner;
use App\Task\TaskStore;
use PHPUnit\Framework\TestCase;

/**
 * How the check is stored, run as a background task and kept alive by the scheduler's sign of life.
 */
final class CheckStorageAndTaskTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/syscheck-test-' . bin2hex(random_bytes(4));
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

    public function testHeartbeatIsNullUntilTheSchedulerRunsThenKeepsTheLatestTime(): void
    {
        $db = new Database(':memory:');

        self::assertNull(SchedulerHeartbeat::lastAt($db));

        SchedulerHeartbeat::record($db, 1_700_000_000);
        SchedulerHeartbeat::record($db, 1_700_000_060);

        self::assertSame(1_700_000_060, SchedulerHeartbeat::lastAt($db));
    }

    public function testTheResultIsStoredAndLoadedAgain(): void
    {
        $repository = new StatusRepository(new Database(':memory:'));
        self::assertNull($repository->loadSystemCheck());

        $report = new CheckReport([
            new CheckItem('docker', 'Zugriff auf Docker', CheckItem::OK, 'Docker 27', 'ok'),
            new CheckItem('disk', 'Freier Speicherplatz', CheckItem::WARN, 'Frei: 3 GB', 'eng', 'Platz schaffen'),
        ], 1_800_000_000);
        $repository->saveSystemCheck($report);

        self::assertEquals($report, $repository->loadSystemCheck());
    }

    public function testTheTaskKindIsKnownToTheDashboard(): void
    {
        self::assertTrue(TaskKind::isValid('system-check'));
        self::assertSame('system-check', TaskKind::SYSTEM_CHECK);
    }

    public function testStepStateSummarisesTheItemsOfAStep(): void
    {
        $ok = new CheckItem('a', 'A', CheckItem::OK, 's');
        $warn = new CheckItem('b', 'B', CheckItem::WARN, 's');
        $error = new CheckItem('c', 'C', CheckItem::ERROR, 's');
        $skipped = new CheckItem('d', 'D', CheckItem::SKIPPED, 's');

        self::assertSame(['done', 'in Ordnung'], SystemCheckTask::stepState([$ok, $skipped]));
        self::assertSame(['done', '1 Warnung'], SystemCheckTask::stepState([$ok, $warn]));
        self::assertSame(['done', '2 Warnungen'], SystemCheckTask::stepState([$warn, $warn]));
        self::assertSame(['failed', '1 Fehler'], SystemCheckTask::stepState([$warn, $error]));
    }

    public function testTheTaskReportsEveryStepStoresTheResultAndReturnsTheVerdict(): void
    {
        $probes = new class () implements Probes {
            public function docker(): array
            {
                throw new \RuntimeException('kein Socket');
            }

            public function writeTest(string $dir): array
            {
                return ['exists' => true, 'writable' => true, 'error' => null];
            }

            public function disk(string $dir): array
            {
                return ['free' => 50 * 1024 ** 3, 'total' => 100 * 1024 ** 3];
            }

            public function file(string $path): array
            {
                return ['exists' => true, 'readable' => true, 'writable' => true];
            }

            public function dns(string $host): bool
            {
                return true;
            }

            public function head(string $url, int $timeoutSeconds): array
            {
                return ['status' => 200, 'ms' => 10, 'date' => null, 'error' => null];
            }

            public function tlsDownload(): array
            {
                return ['bytes' => 10_000_000, 'seconds' => 1.0, 'image' => 'x:1'];
            }

            public function ollamaVersion(string $host): string
            {
                return '1';
            }

            public function n8nWorkflows(string $url): int
            {
                return 1;
            }

            public function tool(): array
            {
                return ['version' => '1', 'commit' => null, 'php' => '8.3', 'missing_extensions' => [], 'missing_tables' => [], 'database_ok' => true, 'heartbeat' => time()];
            }
        };
        $store = new TaskStore($this->dir);
        $repository = new StatusRepository(new Database(':memory:'));
        $check = new SystemCheck($probes, new CheckContext());
        $task = $store->create(TaskKind::SYSTEM_CHECK);
        $runner = new TaskRunner($store, [TaskKind::SYSTEM_CHECK => static fn (TaskReporter $r): string => SystemCheckTask::run($check, $repository, $r)]);

        $runner->run(TaskKind::SYSTEM_CHECK, $task['id']);

        $done = $store->latest(TaskKind::SYSTEM_CHECK);
        self::assertSame('finished', $done['status']);
        self::assertSame('1 Hinweis (1 Fehler)', $done['summary']);
        self::assertSame(array_values(SystemCheck::STEPS), array_column($done['items'], 'name'));
        self::assertSame(['failed', 'done', 'done', 'done', 'done', 'done'], array_column($done['items'], 'state'));
        self::assertSame('1 Fehler', $done['items'][0]['message']);
        self::assertSame(1, $repository->loadSystemCheck()?->errorCount());
    }
}
