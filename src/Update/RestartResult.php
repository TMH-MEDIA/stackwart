<?php

declare(strict_types=1);

namespace App\Update;

final class RestartResult
{
    public function __construct(
        public readonly string $containerName,
        public readonly string $containerId,
        public readonly bool $rolledBack,
        public readonly ?string $error = null,
        /** the backup taken before the swap - the way back if something later turns out wrong */
        public readonly ?int $backupId = null,
    ) {
    }
}
