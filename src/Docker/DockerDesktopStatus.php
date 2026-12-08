<?php

declare(strict_types=1);

namespace App\Docker;

final class DockerDesktopStatus
{
    public function __construct(
        /** False when the engine is a plain Docker Engine (e.g. on a Linux server), not Docker Desktop. */
        public readonly bool $isDesktop,
        public readonly string $engineVersion,
        public readonly ?string $installedVersion,
        public readonly ?string $latestVersion,
        public readonly ?string $latestReleased,
        public readonly bool $updateAvailable,
        public readonly string $releaseNotesUrl,
        /** Why nothing could be compared, or a remark for the UI. */
        public readonly ?string $note = null,
        /** Download of the newest installer, straight from Docker's own update feed. */
        public readonly ?string $installerUrl = null,
        public readonly ?int $installerBytes = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (bool) $data['isDesktop'],
            (string) $data['engineVersion'],
            $data['installedVersion'] ?? null,
            $data['latestVersion'] ?? null,
            $data['latestReleased'] ?? null,
            (bool) $data['updateAvailable'],
            (string) $data['releaseNotesUrl'],
            $data['note'] ?? null,
            $data['installerUrl'] ?? null,
            isset($data['installerBytes']) ? (int) $data['installerBytes'] : null,
        );
    }
}
