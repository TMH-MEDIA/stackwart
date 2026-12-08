<?php

declare(strict_types=1);

namespace App\Version;

/**
 * What the registry knows about newer versions of an image than the one in use.
 */
final class VersionUpdate
{
    public const PATCH = 'patch';
    public const MINOR = 'minor';

    public function __construct(
        /** the version in use, as a tag ("2.37.11", "v0.11.4") */
        public readonly string $current,
        /** newest tag of the same major version that has waited long enough - what the tool may apply */
        public readonly ?string $newer,
        /** "patch" (bug fixes: 2.37.11 -> 2.37.14) or "minor" (new features: 2.37 -> 2.44) */
        public readonly ?string $kind,
        /** newest tag of a higher major version - only reported, never applied by this tool */
        public readonly ?string $newerMajor,
        /** the image without tag or digest ("n8nio/n8n"), to build the target "n8nio/n8n:2.44.6" from */
        public readonly string $repository,
        /** a newer version exists but has not waited long enough yet ... */
        public readonly ?string $waitingTag = null,
        /** ... and becomes available at this time (unix) */
        public readonly ?int $waitingUntil = null,
        /** when the newest major version was built (unix), null if unknown */
        public readonly ?int $majorPublished = null,
        /** when the major version has waited long enough (unix), null if unknown */
        public readonly ?int $majorEligibleAt = null,
    ) {
    }

    public function imageFor(string $tag): string
    {
        return $this->repository . ':' . $tag;
    }

    public function hasAnything(): bool
    {
        return $this->newer !== null || $this->newerMajor !== null || $this->waitingTag !== null;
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
            (string) $data['current'],
            $data['newer'] ?? null,
            $data['kind'] ?? null,
            $data['newerMajor'] ?? null,
            (string) $data['repository'],
            $data['waitingTag'] ?? null,
            isset($data['waitingUntil']) ? (int) $data['waitingUntil'] : null,
            isset($data['majorPublished']) ? (int) $data['majorPublished'] : null,
            isset($data['majorEligibleAt']) ? (int) $data['majorEligibleAt'] : null,
        );
    }
}
