<?php

declare(strict_types=1);

namespace App\Backup;

use App\Docker\DockerClient;
use App\Docker\HelperContainers;
use App\Storage\Database;

final class BackupService
{
    private const EXIT_NOT_A_DIRECTORY = 3;

    public function __construct(
        private readonly DockerClient $docker,
        private readonly Database $db,
        private readonly string $backupPath,
        private readonly string $backupVolumeName,
        private readonly int $retentionDays,
        private readonly string $helperImage = 'alpine:3',
    ) {
    }

    /**
     * Backs up a container's config (docker inspect) and every volume/bind
     * mount it has, before an update touches it.
     *
     * NOTE: DB-aware hooks (pg_dump/mysqldump for known database images,
     * see config `backup.db_hooks`) are intentionally not implemented yet -
     * deferred on 2026-09-14, needs `docker exec` support in DockerClient.
     * Until then, database containers only get the raw volume tar below,
     * which can be crash-consistent rather than transaction-consistent.
     */
    public function backupContainer(string $containerName): BackupResult
    {
        $this->docker->createVolume($this->backupVolumeName);

        $inspect = $this->docker->inspectContainer($containerName);

        $timestamp = $this->now()->format('Ymd_His');
        $relativeDir = $containerName . '/' . $timestamp;
        $absoluteDir = $this->absolutePath($relativeDir);

        if (!is_dir($absoluteDir) && !mkdir($absoluteDir, recursive: true) && !is_dir($absoluteDir)) {
            throw new BackupException("failed to create backup directory: {$absoluteDir}");
        }

        $backupId = $this->recordStart($containerName, $relativeDir);

        try {
            $configPath = $absoluteDir . '/config.json';
            file_put_contents($configPath, json_encode($inspect, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            $snapshots = [];
            foreach ($inspect['Mounts'] ?? [] as $mount) {
                $snapshots[] = $this->snapshotMount($mount, $relativeDir);
            }

            $this->recordFinish($backupId, 'success', $snapshots);

            return new BackupResult($containerName, $absoluteDir, $timestamp, $configPath, $snapshots, $backupId);
        } catch (\Throwable $e) {
            $this->recordFinish($backupId, 'failed', [], $e->getMessage());
            throw new BackupException("backup of \"{$containerName}\" failed: {$e->getMessage()}", previous: $e);
        }
    }

    /**
     * Deletes backups (directory + DB row) older than the configured retention.
     */
    public function cleanupOldBackups(): int
    {
        $cutoff = $this->now()->modify("-{$this->retentionDays} days")->format(DATE_ATOM);

        $stmt = $this->db->pdo->prepare("SELECT id, backup_dir FROM backups WHERE started_at < :cutoff AND status != 'running'");
        $stmt->execute(['cutoff' => $cutoff]);

        $deleted = 0;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $dir = $this->absolutePath($row['backup_dir']);
            if (is_dir($dir)) {
                $this->removeDirectoryRecursive($dir);
            }
            $this->db->pdo->prepare('DELETE FROM backups WHERE id = :id')->execute(['id' => $row['id']]);
            $deleted++;
        }

        return $deleted;
    }

    /**
     * @param array<string, mixed> $mount
     */
    private function snapshotMount(array $mount, string $relativeDir): VolumeSnapshot
    {
        $type = $mount['Type'];
        $source = $type === 'volume' ? ($mount['Name'] ?? $mount['Source']) : $mount['Source'];

        if (!in_array($type, ['volume', 'bind'], true)) {
            return new VolumeSnapshot($mount['Destination'], $type, $source, null, 0, skipped: true);
        }

        $archiveName = $this->archiveNameFor($mount['Destination']);
        $archiveRelativePath = $relativeDir . '/' . $archiveName;

        $this->docker->ensureImage($this->helperImage);

        $sourceBind = $type === 'volume'
            ? "{$mount['Name']}:/source:ro"
            : "{$mount['Source']}:/source:ro";

        // Only directories can be snapshotted. A bind mount of a single file
        // or a socket (docker.sock is the classic - Portainer, Traefik, this
        // tool's own dashboard) used to make the whole container backup fail;
        // it's skipped now, the mount itself is still recorded in config.json.
        $destDir = '/backup/' . $relativeDir;
        $cmd = ['sh', '-c', "mkdir -p '{$destDir}' && if [ -d /source ]; then tar czf '{$destDir}/{$archiveName}' -C /source . ; else echo 'not a directory'; exit " . self::EXIT_NOT_A_DIRECTORY . '; fi'];

        $containerId = $this->docker->createContainer([
            'Image' => $this->helperImage,
            'Cmd' => $cmd,
            'Tty' => true,
            'Labels' => HelperContainers::labels(),
            'HostConfig' => [
                'Binds' => [$sourceBind, "{$this->backupVolumeName}:/backup"],
            ],
        ]);

        try {
            $this->docker->startContainer($containerId);
            $exitCode = $this->docker->waitContainer($containerId, timeoutSeconds: 600);

            if ($exitCode === self::EXIT_NOT_A_DIRECTORY) {
                return new VolumeSnapshot($mount['Destination'], $type, $source, null, 0, skipped: true);
            }

            if ($exitCode !== 0) {
                $logs = trim($this->docker->containerLogs($containerId));
                throw new BackupException("volume snapshot for \"{$mount['Destination']}\" failed (exit {$exitCode}): {$logs}");
            }
        } finally {
            $this->docker->removeContainer($containerId);
        }

        $absoluteArchivePath = $this->absolutePath($archiveRelativePath);
        $sizeBytes = is_file($absoluteArchivePath) ? filesize($absoluteArchivePath) : 0;

        return new VolumeSnapshot($mount['Destination'], $type, $source, $archiveRelativePath, $sizeBytes, skipped: false);
    }

    private function archiveNameFor(string $mountDestination): string
    {
        return trim(str_replace('/', '_', $mountDestination), '_') . '.tar.gz';
    }

    private function absolutePath(string $relative): string
    {
        return rtrim($this->backupPath, '/') . '/' . $relative;
    }

    private function recordStart(string $containerName, string $backupDir): int
    {
        $stmt = $this->db->pdo->prepare(
            "INSERT INTO backups (container_name, started_at, status, backup_dir) VALUES (:name, :started, 'running', :dir)",
        );
        $stmt->execute([
            'name' => $containerName,
            'started' => $this->now()->format(DATE_ATOM),
            'dir' => $backupDir,
        ]);

        return (int) $this->db->pdo->lastInsertId();
    }

    /**
     * @param VolumeSnapshot[] $snapshots
     */
    private function recordFinish(int $id, string $status, array $snapshots, ?string $errorMessage = null): void
    {
        $stmt = $this->db->pdo->prepare(
            'UPDATE backups SET status = :status, finished_at = :finished, snapshots_json = :snapshots, error_message = :error WHERE id = :id',
        );
        $stmt->execute([
            'status' => $status,
            'finished' => $this->now()->format(DATE_ATOM),
            'snapshots' => json_encode(array_map(static fn (VolumeSnapshot $s) => $s->toArray(), $snapshots), JSON_THROW_ON_ERROR),
            'error' => $errorMessage,
            'id' => $id,
        ]);
    }

    private function removeDirectoryRecursive(string $dir): void
    {
        foreach (new \FilesystemIterator($dir) as $item) {
            $item->isDir() ? $this->removeDirectoryRecursive($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
