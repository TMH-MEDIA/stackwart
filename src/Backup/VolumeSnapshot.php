<?php

declare(strict_types=1);

namespace App\Backup;

final class VolumeSnapshot
{
    public function __construct(
        public readonly string $destination,
        public readonly string $type,
        public readonly string $source,
        public readonly ?string $archivePath,
        public readonly int $sizeBytes,
        public readonly bool $skipped,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'destination' => $this->destination,
            'type' => $this->type,
            'source' => $this->source,
            'archive_path' => $this->archivePath,
            'size_bytes' => $this->sizeBytes,
            'skipped' => $this->skipped,
        ];
    }
}
