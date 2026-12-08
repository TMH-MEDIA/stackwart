<?php

declare(strict_types=1);

namespace App\Backup;

final class BackupResult
{
    /**
     * @param VolumeSnapshot[] $snapshots
     */
    public function __construct(
        public readonly string $containerName,
        public readonly string $backupDir,
        public readonly string $timestamp,
        public readonly string $configPath,
        public readonly array $snapshots,
        public readonly int $backupId,
    ) {
    }
}
