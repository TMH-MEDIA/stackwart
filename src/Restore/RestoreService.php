<?php

declare(strict_types=1);

namespace App\Restore;

use App\Docker\DockerClient;
use App\Docker\HelperContainers;
use App\Docker\DockerClientException;
use App\Registry\ImageReference;
use App\Storage\Database;

final class RestoreService
{
    public function __construct(
        private readonly DockerClient $docker,
        private readonly Database $db,
        private readonly ContainerConfigTranslator $translator,
        private readonly string $backupPath,
        private readonly string $backupVolumeName,
        private readonly string $helperImage = 'alpine:3',
    ) {
    }

    /**
     * Recreates $containerName from a backup: stops/removes the current
     * container of that name if one exists, restores volume/bind-mount data
     * from the tar snapshots, recreates the container from the saved
     * `docker inspect` JSON (same image as backed up - a true rollback, not
     * an update), reattaches secondary networks, and starts it.
     */
    public function restoreContainer(string $containerName, ?int $backupId = null): RestoreResult
    {
        $record = $backupId !== null ? $this->loadBackupById($backupId) : $this->loadLatestBackup($containerName);

        $inspect = $this->readConfigJson($record['backup_dir']);
        $snapshots = json_decode($record['snapshots_json'] ?? '[]', true, flags: JSON_THROW_ON_ERROR) ?? [];

        $this->stopAndRemoveIfExists($containerName);
        $this->restoreMountsData($inspect['Mounts'] ?? [], $snapshots);

        $translated = $this->translator->translate($inspect, imageOverride: $this->exactImageIfTagMovedOn($inspect));
        $containerId = $this->docker->createContainer($translated->createPayload, $containerName);

        foreach ($translated->additionalNetworks as $networkName => $endpointConfig) {
            $this->docker->connectNetwork($networkName, $containerId, $endpointConfig);
        }

        $this->docker->startContainer($containerId);

        $verify = $this->docker->inspectContainer($containerId);
        if (!($verify['State']['Running'] ?? false)) {
            $logs = trim($this->docker->containerLogs($containerId));
            throw new RestoreException("container \"{$containerName}\" did not stay running after restore: {$logs}");
        }

        return new RestoreResult($containerName, $record['backup_dir'], $containerId);
    }

    /**
     * A backup records the image as a tag ("php:8.3-cli-alpine"), but a tag
     * moves: after an update pulled the next build under the same tag,
     * recreating "from the tag" would bring back the very image the update
     * just failed with - a rollback that rolls back to nothing. So if the
     * exact image the container ran is still on this host and the tag no
     * longer points at it, use the image ID instead.
     *
     * @param array<string, mixed> $inspect
     */
    private function exactImageIfTagMovedOn(array $inspect): ?string
    {
        $imageId = $inspect['Image'] ?? null;
        $tag = $inspect['Config']['Image'] ?? null;
        if (!is_string($imageId) || !is_string($tag) || ImageReference::isImageId($tag)) {
            return null;
        }

        try {
            $this->docker->inspectImage($imageId);
        } catch (DockerClientException) {
            return null; // pruned meanwhile: fall back to whatever the tag points at
        }

        try {
            $currentTagId = $this->docker->inspectImage($tag)['Id'] ?? null;
        } catch (DockerClientException) {
            return $imageId; // tag no longer exists locally at all
        }

        return $currentTagId === $imageId ? null : $imageId;
    }

    private function stopAndRemoveIfExists(string $containerName): void
    {
        try {
            $existing = $this->docker->inspectContainer($containerName);
        } catch (DockerClientException) {
            return; // nothing running under this name
        }

        $this->docker->stopContainer($existing['Id']);
        $this->docker->removeContainer($existing['Id']);
    }

    /**
     * @param array<int, array<string, mixed>> $mounts from the saved inspect JSON
     * @param array<int, array<string, mixed>> $snapshots from the backup's snapshots_json
     */
    private function restoreMountsData(array $mounts, array $snapshots): void
    {
        $mountsByDestination = [];
        foreach ($mounts as $mount) {
            $mountsByDestination[$mount['Destination']] = $mount;
        }

        foreach ($snapshots as $snapshot) {
            if (($snapshot['skipped'] ?? true) || $snapshot['archive_path'] === null) {
                continue;
            }

            $mount = $mountsByDestination[$snapshot['destination']] ?? null;
            if ($mount === null) {
                continue;
            }

            $this->restoreMountData($mount, $snapshot['archive_path']);
        }
    }

    /**
     * @param array<string, mixed> $mount
     */
    private function restoreMountData(array $mount, string $archiveRelativePath): void
    {
        $this->docker->ensureImage($this->helperImage);

        $destBind = $mount['Type'] === 'volume'
            ? "{$mount['Name']}:/target"
            : "{$mount['Source']}:/target";

        $archiveInBackupVolume = '/backup/' . $archiveRelativePath;

        // A named volume is reset to exactly the backed-up state first: a newer
        // version may already have migrated its data (new files, changed DB),
        // and extracting over that would leave a mixed state. Bind mounts are
        // extracted over what's there instead - they point at host directories
        // (often a project folder), where deleting first is too risky.
        $wipe = $mount['Type'] === 'volume' ? 'find /target -mindepth 1 -delete && ' : '';
        $cmd = ['sh', '-c', "{$wipe}tar xzf '{$archiveInBackupVolume}' -C /target"];

        $containerId = $this->docker->createContainer([
            'Image' => $this->helperImage,
            'Cmd' => $cmd,
            'Tty' => true,
            'Labels' => HelperContainers::labels(),
            'HostConfig' => ['Binds' => ["{$this->backupVolumeName}:/backup:ro", $destBind]],
        ]);

        try {
            $this->docker->startContainer($containerId);
            $exitCode = $this->docker->waitContainer($containerId, timeoutSeconds: 600);

            if ($exitCode !== 0) {
                $logs = trim($this->docker->containerLogs($containerId));
                throw new RestoreException("failed to restore data for \"{$mount['Destination']}\" (exit {$exitCode}): {$logs}");
            }
        } finally {
            $this->docker->removeContainer($containerId);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readConfigJson(string $backupDir): array
    {
        $configPath = $this->absolutePath($backupDir) . '/config.json';
        if (!is_file($configPath)) {
            throw new RestoreException("backup config not found: {$configPath}");
        }

        return json_decode(file_get_contents($configPath), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadLatestBackup(string $containerName): array
    {
        $stmt = $this->db->pdo->prepare(
            "SELECT * FROM backups WHERE container_name = :name AND status = 'success' ORDER BY started_at DESC LIMIT 1",
        );
        $stmt->execute(['name' => $containerName]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            throw new RestoreException("no successful backup found for \"{$containerName}\"");
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadBackupById(int $backupId): array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM backups WHERE id = :id');
        $stmt->execute(['id' => $backupId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            throw new RestoreException("no backup found with id {$backupId}");
        }

        return $row;
    }

    private function absolutePath(string $relative): string
    {
        return rtrim($this->backupPath, '/') . '/' . $relative;
    }
}
