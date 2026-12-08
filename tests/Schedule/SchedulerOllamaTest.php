<?php

declare(strict_types=1);

namespace App\Tests\Schedule;

use App\Backup\BackupService;
use App\Config\Config;
use App\Docker\DockerClient;
use App\Docker\ImagePuller;
use App\Ollama\OllamaClient;
use App\Ollama\OllamaInventory;
use App\Ollama\OllamaModelChecker;
use App\Ollama\OllamaModelRow;
use App\Ollama\OllamaModelStatus;
use App\Ollama\OllamaRegistry;
use App\Registry\RegistryClient;
use App\Restore\ContainerConfigTranslator;
use App\Restore\RestoreService;
use App\Schedule\Scheduler;
use App\Status\StatusRepository;
use App\Status\StatusService;
use App\Storage\Database;
use App\Storage\SettingsRepository;
use App\Tests\Support\FakeOllamaServer;
use App\Update\RestartExecutor;
use App\Update\UpdateChecker;
use App\Update\UpdateRunner;
use PHPUnit\Framework\TestCase;

/**
 * The scheduler's Ollama part. No Docker and no real Ollama or registry needed:
 * the container check is marked as just done, Ollama, its registry and the
 * notification sink are one fake server.
 *
 * Automatic downloads are OFF by default: the scheduler only checks and reports.
 */
final class SchedulerOllamaTest extends TestCase
{
    private Database $db;
    private StatusRepository $repository;
    private ?FakeOllamaServer $server = null;
    private string $dbFile;

    protected function setUp(): void
    {
        $this->dbFile = tempnam(sys_get_temp_dir(), 'sched-ollama-') . '.db';
        $this->db = new Database($this->dbFile);
        $this->repository = new StatusRepository($this->db);
        $this->setLastRun('containers', time()); // not due: this test is about Ollama only
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        foreach ([$this->dbFile, $this->dbFile . '-wal', $this->dbFile . '-shm'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    private function setLastRun(string $key, int $timestamp): void
    {
        $this->db->pdo->prepare('INSERT INTO schedule_state (key, last_run_at) VALUES (:k, :t) ON CONFLICT(key) DO UPDATE SET last_run_at = excluded.last_run_at')
            ->execute(['k' => $key, 't' => $timestamp]);
    }

    private function lastRun(string $key): int
    {
        $stmt = $this->db->pdo->prepare('SELECT last_run_at FROM schedule_state WHERE key = :k');
        $stmt->execute(['k' => $key]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * The fake: "mistral" has a newer manifest in the registry than installed, "llama3" is current.
     */
    private function scheduler(bool $ollamaEnabled, bool $autoPull = false, ?string $ollamaHost = null): Scheduler
    {
        $this->server = FakeOllamaServer::start([
            'models' => [
                ['name' => 'mistral:latest', 'digest' => 'old-mistral', 'size' => 1],
                ['name' => 'llama3:latest', 'digest' => FakeOllamaServer::digestOf('L'), 'size' => 1],
            ],
            'catalog' => ['mistral', 'llama3'],
            'registry' => ['mistral:latest' => 'M-new', 'llama3:latest' => 'L'],
        ]);
        $host = $ollamaHost ?? $this->server->url;
        $config = new Config(
            checkIntervalSeconds: 86400,
            notifyChannels: [['type' => 'ntfy', 'url' => $this->server->url . '/ntfy/test']],
            backupEnabled: false,
            backupPath: sys_get_temp_dir(),
            backupVolumeName: 'v',
            backupRetentionDays: 14,
            backupDbHooks: [],
            containerPolicies: [],
            ollamaEnabled: $ollamaEnabled,
            ollamaHost: $host,
            ollamaModels: ['mistral', 'llama3'],
            ollamaCheckIntervalSeconds: 604800,
            ollamaAutoPull: $autoPull,
        );
        $settings = new SettingsRepository($this->db, $config);

        $docker = new DockerClient();
        $registry = new RegistryClient();
        $translator = new ContainerConfigTranslator();
        $puller = new ImagePuller($docker, $registry, sys_get_temp_dir() . '/image-dl-test');
        $backup = new BackupService($docker, $this->db, sys_get_temp_dir(), 'v', 14);
        $restore = new RestoreService($docker, $this->db, $translator, sys_get_temp_dir(), 'v');
        $statusService = new StatusService($docker, new UpdateRunner(new UpdateChecker($docker, $registry), $config, $puller), $config, $this->repository);

        return new Scheduler(
            $statusService,
            new RestartExecutor($docker, $backup, $restore, $translator, $puller),
            new OllamaModelChecker(new OllamaClient($host)),
            $config,
            $settings,
            $this->db,
            null,
            new OllamaModelStatus(new OllamaRegistry($this->server->url), $this->repository),
            new OllamaInventory($host),
        );
    }

    public function testSwitchingOllamaOnDoesNotCheckOrPullAnythingRightAway(): void
    {
        $scheduler = $this->scheduler(true);
        self::assertSame(0, $this->lastRun('ollama'), 'never checked before');

        $scheduler->tick();

        self::assertSame([], $this->server->pulls());
        self::assertSame([], $this->server->notifications());
        self::assertGreaterThan(0, $this->lastRun('ollama'), 'the clock is running now');
    }

    public function testWithAutomaticDownloadsOffTheSchedulerOnlyReportsAndNeverDownloads(): void
    {
        $scheduler = $this->scheduler(true);
        $this->setLastRun('ollama', time() - 8 * 86400);

        $scheduler->tick();

        self::assertSame([], $this->server->pulls(), 'nothing is pulled silently any more');
        $sent = $this->server->notifications();
        self::assertCount(1, $sent);
        self::assertStringContainsString('neuer Stand für mistral:latest verfügbar - im Dashboard aktualisieren', $sent[0]['body']);
        self::assertStringNotContainsString('llama3', $sent[0]['body'], 'the current model is not mentioned');
        self::assertGreaterThan(time() - 5, $this->lastRun('ollama'));

        $stored = $this->repository->loadOllamaModels();
        self::assertNotNull($stored, 'the dashboard shows what the scheduler found');
        $rows = OllamaModelStatus::rows((new OllamaInventory($this->server->url))->fetch(), [], $stored);
        self::assertSame([OllamaModelRow::CURRENT, OllamaModelRow::UPDATE], array_map(static fn (OllamaModelRow $r): string => $r->status, $rows));
    }

    public function testTheSameFindingIsReportedOnlyOnce(): void
    {
        $scheduler = $this->scheduler(true);
        $this->setLastRun('ollama', time() - 8 * 86400);
        $scheduler->tick();

        $this->setLastRun('ollama', time() - 8 * 86400); // a week later, nobody has updated
        $scheduler->tick();
        self::assertCount(1, $this->server->notifications(), 'told once per finding');

        $this->server->update(['registry' => ['mistral:latest' => 'M-newer', 'llama3:latest' => 'L']]); // upstream moved again
        $this->setLastRun('ollama', time() - 8 * 86400);
        $scheduler->tick();
        self::assertCount(2, $this->server->notifications(), 'a new finding is a new message');
        self::assertSame([], $this->server->pulls());
    }

    public function testWithAutomaticDownloadsOnTheSchedulerLoadsAsBefore(): void
    {
        $scheduler = $this->scheduler(true, autoPull: true);
        $this->setLastRun('ollama', time() - 8 * 86400);

        $scheduler->tick();

        self::assertSame(['mistral:latest', 'llama3:latest'], $this->server->pulls());
        $titles = array_column($this->server->notifications(), 'title');
        self::assertContains('Stackwart: Ollama-Modell aktualisiert', $titles);
    }

    public function testAnUnreachableOllamaIsReportedInPlainWords(): void
    {
        $scheduler = $this->scheduler(true, ollamaHost: 'http://127.0.0.1:1');
        $this->setLastRun('ollama', time() - 8 * 86400);

        $scheduler->tick();

        $sent = $this->server->notifications();
        self::assertCount(1, $sent);
        self::assertStringContainsString('nicht erreichbar', $sent[0]['body']);
    }

    public function testWhileOllamaIsOffTheClockKeepsResettingSoSwitchingOnLaterIsAlsoCalm(): void
    {
        $scheduler = $this->scheduler(false);
        $this->setLastRun('ollama', time() - 100 * 86400); // switched off for months

        $scheduler->tick();

        self::assertSame([], $this->server->pulls());
        self::assertSame([], $this->server->notifications());
        self::assertGreaterThan(time() - 5, $this->lastRun('ollama'));
    }
}
