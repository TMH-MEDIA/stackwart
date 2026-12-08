<?php

declare(strict_types=1);

namespace App\Tests\Restore;

use App\Backup\BackupService;
use App\Docker\DockerClient;
use App\Restore\ContainerConfigTranslator;
use App\Restore\RestoreService;
use App\Storage\Database;
use PHPUnit\Framework\TestCase;

final class RestoreServiceTest extends TestCase
{
    private const BACKUP_PATH = '/backups';
    private const VOLUME_NAME = 'stackwart-backups-test';

    private DockerClient $docker;
    private BackupService $backup;
    private RestoreService $restore;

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
        $db = new Database(tempnam(sys_get_temp_dir(), 'updates-') . '.db');
        $this->backup = new BackupService($this->docker, $db, self::BACKUP_PATH, self::VOLUME_NAME, retentionDays: 14);
        $this->restore = new RestoreService($this->docker, $db, new ContainerConfigTranslator(), self::BACKUP_PATH, self::VOLUME_NAME);

        $suffix = bin2hex(random_bytes(4));
        $this->containerName = 'restore-test-' . $suffix;
        $this->volumeName = 'restore-test-vol-' . $suffix;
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

    public function testRestoreRecreatesContainerAndVolumeDataAfterTotalLoss(): void
    {
        $this->docker->ensureImage('alpine:3');

        $originalId = $this->docker->createContainer([
            'Image' => 'alpine:3',
            'Cmd' => ['sh', '-c', 'mkdir -p /data && echo hello-from-original > /data/marker.txt && sleep 300'],
            'Env' => ['FOO=bar123'],
            'Labels' => ['test' => 'restore'],
            'HostConfig' => ['Binds' => ["{$this->volumeName}:/data"]],
        ], $this->containerName);
        $this->containerIdsToCleanup[] = $originalId;
        $this->docker->startContainer($originalId);
        usleep(500_000); // let the entrypoint script write the marker file before we back it up

        $backupResult = $this->backup->backupContainer($this->containerName);
        self::assertNotEmpty($backupResult->snapshots);

        // simulate total loss: remove both the container and its volume
        $this->docker->removeContainer($originalId);
        $this->docker->removeVolume($this->volumeName);
        $this->containerIdsToCleanup = [];

        $restoreResult = $this->restore->restoreContainer($this->containerName);
        $this->containerIdsToCleanup[] = $restoreResult->containerId;

        $restored = $this->docker->inspectContainer($restoreResult->containerId);
        self::assertTrue($restored['State']['Running']);
        self::assertContains('FOO=bar123', $restored['Config']['Env']);
        self::assertSame('restore', $restored['Config']['Labels']['test']);

        self::assertSame('hello-from-original', $this->readFileFromVolume($this->volumeName, '/data/marker.txt'));
    }

    public function testRestoreResetsNamedVolumeToBackupStateInsteadOfMixingIn(): void
    {
        // A newer version may have migrated/added data by the time we roll
        // back; extracting over that would leave a mixed state, so a named
        // volume is wiped before the backup is unpacked.
        $this->docker->ensureImage('alpine:3');

        $originalId = $this->docker->createContainer([
            'Image' => 'alpine:3',
            'Cmd' => ['sh', '-c', 'mkdir -p /data && echo hello-from-original > /data/marker.txt && sleep 300'],
            'HostConfig' => ['Binds' => ["{$this->volumeName}:/data"]],
        ], $this->containerName);
        $this->containerIdsToCleanup[] = $originalId;
        $this->docker->startContainer($originalId);
        usleep(500_000);

        $this->backup->backupContainer($this->containerName);

        $this->runInVolume($this->volumeName, 'echo extra > /data/added-later.txt; echo changed > /data/marker.txt');

        $restoreResult = $this->restore->restoreContainer($this->containerName);
        $this->containerIdsToCleanup[] = $restoreResult->containerId;

        self::assertSame('hello-from-original', $this->readFileFromVolume($this->volumeName, '/data/marker.txt'));
        self::assertStringNotContainsString('added-later.txt', $this->runInVolume($this->volumeName, 'ls /data'));
    }

    private function runInVolume(string $volumeName, string $shellCommand): string
    {
        $helperId = $this->docker->createContainer([
            'Image' => 'alpine:3',
            'Cmd' => ['sh', '-c', $shellCommand],
            'Tty' => true,
            'HostConfig' => ['Binds' => ["{$volumeName}:/data"]],
        ]);

        try {
            $this->docker->startContainer($helperId);
            $this->docker->waitContainer($helperId, timeoutSeconds: 30);

            return trim($this->docker->containerLogs($helperId));
        } finally {
            $this->docker->removeContainer($helperId);
        }
    }

    private function readFileFromVolume(string $volumeName, string $path): string
    {
        $this->docker->ensureImage('alpine:3');
        $readerId = $this->docker->createContainer([
            'Image' => 'alpine:3',
            'Cmd' => ['cat', $path],
            'Tty' => true,
            'HostConfig' => ['Binds' => ["{$volumeName}:" . dirname($path)]],
        ]);

        try {
            $this->docker->startContainer($readerId);
            $this->docker->waitContainer($readerId, timeoutSeconds: 30);

            return trim($this->docker->containerLogs($readerId));
        } finally {
            $this->docker->removeContainer($readerId);
        }
    }
}
