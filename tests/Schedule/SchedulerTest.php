<?php

declare(strict_types=1);

namespace App\Tests\Schedule;

use App\Backup\BackupService;
use App\Config\Config;
use App\Config\ContainerPolicy;
use App\Docker\DockerClient;
use App\Docker\DockerDesktopStatus;
use App\Docker\DockerDesktopStatusProvider;
use App\Docker\ImagePuller;
use App\Ollama\OllamaClient;
use App\Ollama\OllamaModelChecker;
use App\Registry\RegistryClient;
use App\Restore\ContainerConfigTranslator;
use App\Restore\RestoreService;
use App\Schedule\Scheduler;
use App\Schedule\SchedulerHeartbeat;
use App\Storage\Database;
use App\Storage\SettingsRepository;
use App\Update\RestartExecutor;
use App\Update\UpdateChecker;
use App\Update\UpdateRunner;
use App\Status\StatusRepository;
use App\Status\StatusService;
use PHPUnit\Framework\TestCase;

final class SchedulerTest extends TestCase
{
    private const BACKUP_PATH = '/backups';
    private const VOLUME_NAME = 'stackwart-backups-test';

    private DockerClient $docker;
    private Database $db;

    /** @var string[] */
    private array $containerIdsToCleanup = [];

    protected function setUp(): void
    {
        if (!file_exists('/var/run/docker.sock')) {
            self::markTestSkipped('requires a live Docker socket');
        }
        if (!is_dir(self::BACKUP_PATH)) {
            self::markTestSkipped('expected the "' . self::VOLUME_NAME . '" volume mounted at ' . self::BACKUP_PATH);
        }

        $this->docker = new DockerClient();
        $this->db = new Database(tempnam(sys_get_temp_dir(), 'updates-') . '.db');
    }

    protected function tearDown(): void
    {
        foreach ($this->containerIdsToCleanup as $id) {
            try {
                $this->docker->removeContainer($id);
            } catch (\Throwable) {
            }
        }
    }

    public function testMonitorPolicyNotifiesAndIntervalGatesRepeatedTicks(): void
    {
        $name = $this->createStaleContainer();
        [$proc, $pipes, $port, $scriptFile, $captureDir] = $this->startFakeServerProcess(maxWaitSeconds: 3);

        $scheduler = $this->buildScheduler(
            containerPolicies: [$name => ContainerPolicy::Monitor],
            autoApplyRestart: false,
            notifyUrl: "http://127.0.0.1:{$port}/topic",
            onlyContainer: $name,
            checkIntervalSeconds: 999999,
        );

        $scheduler->tick();
        $scheduler->tick(); // immediate second tick must be gated by the interval

        $requests = $this->stopFakeServerAndCollect($proc, $pipes, $scriptFile, $captureDir);

        self::assertCount(1, $requests, 'expected exactly one notification - second tick should have been gated by the interval');
        self::assertStringContainsString($name, $requests[0]);
        self::assertStringContainsString('nur beobachtet', $requests[0]);

        // container itself must be untouched under policy=monitor
        $inspect = $this->docker->inspectContainer($name);
        self::assertTrue($inspect['State']['Running']);

        // every pass leaves a sign of life for the system check
        self::assertEqualsWithDelta(time(), SchedulerHeartbeat::lastAt($this->db), 60);
    }

    public function testRestartPolicyOnlyNotifiesWhenAutoApplyDisabled(): void
    {
        $name = $this->createStaleContainer();
        $originalId = $this->docker->inspectContainer($name)['Id'];
        [$proc, $pipes, $port, $scriptFile, $captureDir] = $this->startFakeServerProcess(maxWaitSeconds: 3);

        $scheduler = $this->buildScheduler(containerPolicies: [], autoApplyRestart: false, notifyUrl: "http://127.0.0.1:{$port}/topic", onlyContainer: $name);

        $scheduler->tick();

        $requests = $this->stopFakeServerAndCollect($proc, $pipes, $scriptFile, $captureDir);
        self::assertCount(1, $requests);
        self::assertStringContainsString('im Dashboard bestätigen', $requests[0]);

        // must NOT have been recreated
        $stillOriginal = $this->docker->inspectContainer($name);
        self::assertSame($originalId, $stillOriginal['Id']);
    }

    public function testRestartPolicyAutoAppliesWhenEnabled(): void
    {
        $name = $this->createStaleContainer();
        $originalId = $this->docker->inspectContainer($name)['Id'];
        [$proc, $pipes, $port, $scriptFile, $captureDir] = $this->startFakeServerProcess(maxWaitSeconds: 30);

        $scheduler = $this->buildScheduler(containerPolicies: [], autoApplyRestart: true, notifyUrl: "http://127.0.0.1:{$port}/topic", onlyContainer: $name);

        $scheduler->tick();

        $requests = $this->stopFakeServerAndCollect($proc, $pipes, $scriptFile, $captureDir);
        self::assertCount(1, $requests);
        self::assertStringContainsString('aktualisiert', $requests[0]);

        $recreated = $this->docker->inspectContainer($name);
        $this->containerIdsToCleanup[] = $recreated['Id'];
        self::assertNotSame($originalId, $recreated['Id']);
        self::assertSame('alpine:3.19.1', $recreated['Config']['Image']);
        self::assertTrue($recreated['State']['Running']);
    }

    public function testDockerDesktopUpdateIsAnnouncedOncePerNewVersionNotOnEveryCheck(): void
    {
        $version = '4.94.0';
        $desktop = new class ($version) implements DockerDesktopStatusProvider {
            public function __construct(public string $latest)
            {
            }

            public function check(): DockerDesktopStatus
            {
                return new DockerDesktopStatus(true, '29.6.2', '4.85.0', $this->latest, '2026-10-05', true, 'https://docs.docker.com/desktop/release-notes/');
            }
        };

        [$proc, $pipes, $port, $scriptFile, $captureDir] = $this->startFakeServerProcess(maxWaitSeconds: 8);

        // a filter that matches no container: only the Docker Desktop part is under test
        $scheduler = $this->buildScheduler([], false, "http://127.0.0.1:{$port}/topic", onlyContainer: '(none)', desktop: $desktop);

        $scheduler->tick();
        $this->db->pdo->exec('DELETE FROM schedule_state'); // pretend the next day's check is due
        $scheduler->tick();                                  // same version again: must stay quiet
        $desktop->latest = '4.95.0';
        $this->db->pdo->exec('DELETE FROM schedule_state');
        $scheduler->tick();                                  // a newer version: announce again

        $requests = $this->stopFakeServerAndCollect($proc, $pipes, $scriptFile, $captureDir);

        self::assertCount(2, $requests, 'one message per new version, not one per check');
        self::assertStringContainsString('Docker Desktop 4.85.0 -> 4.94.0', $requests[0]);
        self::assertStringContainsString('ALLE Container', $requests[0]);
        self::assertStringContainsString('Docker Desktop 4.85.0 -> 4.95.0', $requests[1]);
    }

    public function testComposeManagedContainerIsNeverAutoAppliedEvenWhenEnabled(): void
    {
        $name = $this->createStaleContainer(['com.docker.compose.project' => 'some-stack']);
        $originalId = $this->docker->inspectContainer($name)['Id'];
        [$proc, $pipes, $port, $scriptFile, $captureDir] = $this->startFakeServerProcess(maxWaitSeconds: 3);

        $scheduler = $this->buildScheduler(containerPolicies: [], autoApplyRestart: true, notifyUrl: "http://127.0.0.1:{$port}/topic", onlyContainer: $name);

        $scheduler->tick();

        $requests = $this->stopFakeServerAndCollect($proc, $pipes, $scriptFile, $captureDir);
        self::assertCount(1, $requests);
        self::assertStringContainsString('von Compose verwaltet', $requests[0]);
        self::assertStringContainsString('some-stack', $requests[0]);

        // auto-apply is ON, yet the container must be exactly as it was
        self::assertSame($originalId, $this->docker->inspectContainer($name)['Id']);
    }

    /**
     * Creates a container whose local image looks outdated relative to the
     * real registry (same retag trick as UpdateCheckerTest) so a tick()
     * deterministically finds "update available" without depending on
     * anything actually changing upstream.
     *
     * @param array<string, string> $labels
     */
    private function createStaleContainer(array $labels = []): string
    {
        $this->docker->pullImage('alpine:3.18.6');
        $this->docker->pullImage('alpine:3.19.1');
        $this->docker->tagImage('alpine:3.18.6', 'alpine', '3.19.1');

        $name = 'scheduler-test-' . bin2hex(random_bytes(4));
        $payload = [
            'Image' => 'alpine:3.19.1',
            'Cmd' => ['sh', '-c', 'sleep 300'],
        ];
        if ($labels !== []) {
            $payload['Labels'] = $labels;
        }
        $id = $this->docker->createContainer($payload, $name);
        $this->containerIdsToCleanup[] = $id;
        $this->docker->startContainer($id);

        return $name;
    }

    /**
     * @param array<string, ContainerPolicy> $containerPolicies
     */
    private function buildScheduler(array $containerPolicies, bool $autoApplyRestart, string $notifyUrl, string $onlyContainer, int $checkIntervalSeconds = 0, ?DockerDesktopStatusProvider $desktop = null): Scheduler
    {
        $config = new Config(
            checkIntervalSeconds: $checkIntervalSeconds,
            notifyChannels: [['type' => 'ntfy', 'url' => $notifyUrl]],
            backupEnabled: true,
            backupPath: self::BACKUP_PATH,
            backupVolumeName: self::VOLUME_NAME,
            backupRetentionDays: 14,
            backupDbHooks: [],
            containerPolicies: $containerPolicies,
            ollamaEnabled: false,
            ollamaHost: 'http://localhost:11434',
            ollamaModels: [],
            ollamaCheckIntervalSeconds: 604800,
        );

        $settings = new SettingsRepository($this->db, $config);
        $settings->setAutoApplyRestart($autoApplyRestart);

        $translator = new ContainerConfigTranslator();
        $registry = new RegistryClient();
        $puller = new ImagePuller($this->docker, $registry, sys_get_temp_dir() . '/image-dl-test');
        $backup = new BackupService($this->docker, $this->db, $config->backupPath, $config->backupVolumeName, $config->backupRetentionDays);
        $restore = new RestoreService($this->docker, $this->db, $translator, $config->backupPath, $config->backupVolumeName);
        $updateRunner = new UpdateRunner(new UpdateChecker($this->docker, $registry), $config, $puller);
        $restartExecutor = new RestartExecutor($this->docker, $backup, $restore, $translator, $puller, healthTimeoutSeconds: 20, stabilitySeconds: 2);
        $ollamaChecker = new OllamaModelChecker(new OllamaClient($config->ollamaHost));

        // Only ever look at this test's own container: the tests run next to
        // the real stack, and an auto-apply test must never be able to
        // recreate one of its containers.
        $statusService = new StatusService(
            $this->docker,
            $updateRunner,
            $config,
            new StatusRepository($this->db),
            $desktop, // null by default: a real Docker Desktop check would add a notification the other tests do not expect
            static fn (string $name): bool => $name === $onlyContainer,
        );

        return new Scheduler($statusService, $restartExecutor, $ollamaChecker, $config, $settings, $this->db);
    }

    /**
     * Starts a one-shot-per-connection fake HTTP server in a real subprocess
     * so it can accept()+respond concurrently with this process's blocking
     * curl calls inside tick() - otherwise every notification would just sit
     * timing out since nothing accepts the connection until tick() returns.
     * Keeps accepting for $maxWaitSeconds, so a test can also prove a SECOND
     * notification never arrives (interval gating).
     *
     * @return array{0: resource, 1: array<int, resource>, 2: int, 3: string, 4: string}
     */
    private function startFakeServerProcess(int $maxWaitSeconds): array
    {
        $captureDir = sys_get_temp_dir() . '/fakesrv-capture-' . bin2hex(random_bytes(4));
        mkdir($captureDir);

        $script = <<<'PHP'
            <?php
            $maxWaitSeconds = (int) $argv[1];
            $captureDir = $argv[2];

            $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
            $name = stream_socket_get_name($server, false);
            $port = (int) substr($name, strrpos($name, ':') + 1);
            fwrite(STDOUT, "PORT:{$port}\n");
            fflush(STDOUT);

            stream_set_blocking($server, false);
            $deadline = microtime(true) + $maxWaitSeconds;
            $i = 0;
            while (microtime(true) < $deadline) {
                $conn = @stream_socket_accept($server, 0);
                if ($conn === false) {
                    usleep(20_000);
                    continue;
                }
                stream_set_timeout($conn, 3);
                $request = fread($conn, 8192);
                fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
                fclose($conn);
                file_put_contents($captureDir . '/' . $i . '.txt', $request);
                $i++;
            }
            fclose($server);
            PHP;

        $scriptFile = tempnam(sys_get_temp_dir(), 'fakesrv-') . '.php';
        file_put_contents($scriptFile, $script);

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(['php', $scriptFile, (string) $maxWaitSeconds, $captureDir], $descriptors, $pipes);
        self::assertIsResource($proc, 'failed to start fake server subprocess');

        $portLine = fgets($pipes[1]);
        self::assertNotFalse($portLine, 'fake server subprocess produced no output');
        $port = (int) substr(trim($portLine), strlen('PORT:'));

        return [$proc, $pipes, $port, $scriptFile, $captureDir];
    }

    /**
     * @param resource $proc
     * @param array<int, resource> $pipes
     * @return string[]
     */
    private function stopFakeServerAndCollect($proc, array $pipes, string $scriptFile, string $captureDir): array
    {
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($proc); // blocks until the subprocess's own bounded accept loop finishes

        $files = glob($captureDir . '/*.txt') ?: [];
        sort($files);
        $requests = array_map('file_get_contents', $files);

        foreach ($files as $file) {
            unlink($file);
        }
        rmdir($captureDir);
        unlink($scriptFile);

        return $requests;
    }
}
