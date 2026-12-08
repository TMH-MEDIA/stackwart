<?php

declare(strict_types=1);

namespace App\Restore;

final class RestoreResult
{
    public function __construct(
        public readonly string $containerName,
        public readonly string $backupDir,
        public readonly string $containerId,
    ) {
    }
}
