<?php

declare(strict_types=1);

namespace App\Tests\Backup;

use App\Backup\BackupService;
use App\Docker\DockerClient;
use App\Storage\Database;
use PHPUnit\Framework\TestCase;

/**
 * Every test backs up its own disposable container - never "whichever
 * container happens to be running on this host".
 */
final class BackupServiceTest extends TestCase
{
    private const BACKUP_PATH = '/backups';
    private const VOLUME_NAME = 'stackwart-backups-test';

    private DockerClient $docker;
    private BackupService $backup;
    private Database $db;

    private string $containerName;
    private string $volumeName;

    /** @var string[] */
    private array $containerIdsToCleanup = [];

    protected function setUp(): void
    {
        if (!file_exists('/var/run/docker.sock')) {
            self::markTestSkipped('requires a live Docker socket (run inside a container with it and a "' . self::VOLUME_NAME . '" volume mounted at ' . self::BACKUP_PATH . ')');
        }
        if (!is_dir(self::BACKUP_PATH)) {
            self::markTestSkipped('expected the "' . self::VOLUME_NAME . '" volume mounted at ' . self::BACKUP_PATH);
        }

        $this->docker = new DockerClient();
        $this->db = new Database(tempnam(sys_get_temp_dir(), 'updates-') . '.db');
        $this->backup = new BackupService($this->docker, $this->db, self::BACKUP_PATH, self::VOLUME_NAME, retentionDays: 14);

        $suffix = bin2hex(random_bytes(4));
        $this->containerName = 'backup-test-' . $suffix;
        $this->volumeName = 'backup-test-vol-' . $suffix;
        $this->docker->ensureImage('alpine:3');
    }

    protected function tearDown(): void
    {
        foreach ($this->containerIdsToCleanup as $id) {
            try {
                $this->docker->removeContainer($id);
            } catch (\Throwable) {
            }
        }
        try {
            $this->docker->removeVolume($this->volumeName);
        } catch (\Throwable) {
        }
    }

    public function testBackupContainerWithNamedVolume(): void
    {
        $this->startContainer(["{$this->volumeName}:/data"], 'mkdir -p /data && echo volume-payload > /data/file.txt');

        $result = $this->backup->backupContainer($this->containerName);

        self::assertSame($this->containerName, $result->containerName);
        self::assertGreaterThan(0, $result->backupId);
        self::assertFileExists($result->configPath);

        $decoded = json_decode(file_get_contents($result->configPath), true);
        self::assertSame($this->containerName, ltrim($decoded['Name'], '/'));

        $volumeSnapshots = array_values(array_filter($result->snapshots, fn ($s) => $s->type === 'volume' && !$s->skipped));
        self::assertCount(1, $volumeSnapshots);
        self::assertFileExists(self::BACKUP_PATH . '/' . $volumeSnapshots[0]->archivePath);
        self::assertGreaterThan(0, $volumeSnapshots[0]->sizeBytes);
    }

    public function testBackupContainerWithBindMount(): void
    {
        // /etc exists on every Linux daemon (also inside Docker Desktop's VM),
        // so this is a real bind mount without depending on host-specific paths.
        $this->startContainer(['/etc:/hostetc:ro']);

        $result = $this->backup->backupContainer($this->containerName);

        $bindSnapshots = array_values(array_filter($result->snapshots, fn ($s) => $s->type === 'bind' && !$s->skipped));
        self::assertCount(1, $bindSnapshots);
        self::assertFileExists(self::BACKUP_PATH . '/' . $bindSnapshots[0]->archivePath);
        self::assertGreaterThan(0, $bindSnapshots[0]->sizeBytes);
    }

    public function testSocketAndOtherNonDirectoryMountsAreSkippedInsteadOfFailingTheWholeBackup(): void
    {
        // Regression: a container with docker.sock mounted (Portainer,
        // Traefik, this tool's own dashboard, ...) made the whole backup fail
        // because a socket can't be tar'ed as a directory.
        $this->startContainer(['/var/run/docker.sock:/var/run/docker.sock', "{$this->volumeName}:/data"], 'mkdir -p /data && echo keep-me > /data/file.txt');

        $result = $this->backup->backupContainer($this->containerName);

        $socket = array_values(array_filter($result->snapshots, fn ($s) => $s->destination === '/var/run/docker.sock'));
        self::assertCount(1, $socket);
        self::assertTrue($socket[0]->skipped);

        $volume = array_values(array_filter($result->snapshots, fn ($s) => $s->destination === '/data'));
        self::assertFalse($volume[0]->skipped, 'the real data volume must still be backed up');
        self::assertFileExists(self::BACKUP_PATH . '/' . $volume[0]->archivePath);
    }

    public function testCleanupRemovesOldBackups(): void
    {
        $this->startContainer(["{$this->volumeName}:/data"], 'mkdir -p /data && echo x > /data/f');
        $result = $this->backup->backupContainer($this->containerName);

        self::assertFileExists($result->configPath);

        // backdate the just-created row so retention treats it as old
        $this->db->pdo->exec("UPDATE backups SET started_at = '2000-01-01T00:00:00+00:00'");

        $deleted = $this->backup->cleanupOldBackups();

        self::assertSame(1, $deleted);
        self::assertFileDoesNotExist($result->configPath);
        self::assertDirectoryDoesNotExist($result->backupDir);
    }

    /**
     * @param string[] $binds
     */
    private function startContainer(array $binds, string $startupCommand = 'true'): void
    {
        $id = $this->docker->createContainer([
            'Image' => 'alpine:3',
            'Cmd' => ['sh', '-c', $startupCommand . ' && sleep 300'],
            'HostConfig' => ['Binds' => $binds],
        ], $this->containerName);
        $this->containerIdsToCleanup[] = $id;
        $this->docker->startContainer($id);
        usleep(500_000);
    }
}
