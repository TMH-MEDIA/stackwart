<?php

declare(strict_types=1);

namespace App\Status;

use App\Docker\DockerDesktopStatus;

final class RefreshResult
{
    /**
     * @param ContainerStatus[] $statuses
     */
    public function __construct(
        public readonly array $statuses,
        public readonly ?DockerDesktopStatus $dockerDesktop,
    ) {
    }

    public function updatesAvailable(): int
    {
        return count(array_filter($this->statuses, static fn (ContainerStatus $s) => $s->updateAvailable));
    }
}
