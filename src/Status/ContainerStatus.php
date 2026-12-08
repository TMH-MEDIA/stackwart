<?php

declare(strict_types=1);

namespace App\Status;

use App\Update\UpdateOutcome;
use App\Version\VersionUpdate;

/**
 * What the last check found out about one container - a plain, storable
 * snapshot, so the dashboard can show it instantly and say when it was taken.
 */
final class ContainerStatus
{
    public function __construct(
        public readonly string $name,
        public readonly string $state,
        public readonly string $image,
        public readonly ?string $composeProject,
        public readonly string $policy,
        /** Docker restart policy ("no" = the container does NOT come back by itself after Docker restarts). */
        public readonly string $restartPolicy,
        /** UpdateStatus value, null for containers that weren't checked (stopped / failed). */
        public readonly ?string $status = null,
        /** UpdateAction value of the automatic step that ran for this container. */
        public readonly ?string $action = null,
        public readonly bool $updateAvailable = false,
        public readonly ?string $detail = null,
        /** Why "Uebernehmen" is not offered although an update exists. */
        public readonly ?string $applyBlocker = null,
        public readonly ?string $error = null,
        public readonly ?string $remoteDigest = null,
        /** newer VERSIONS found in the registry (see VersionFinder); null = none / not versioned */
        public readonly ?VersionUpdate $version = null,
        /** the image an update would recreate the container with */
        public readonly ?string $targetImage = null,
        /** the version the running image says it is (its label) - shown for services on a fixed digest */
        public readonly ?string $runningVersion = null,
    ) {
    }

    /** "2.37.11 -> 2.44.6" for a version update, null if the update is only the same tag moving. */
    public function versionChange(): ?string
    {
        return $this->version?->newer !== null ? "{$this->version->current} \u{2192} {$this->version->newer}" : null;
    }

    public static function fromOutcome(UpdateOutcome $outcome, string $restartPolicy): self
    {
        $check = $outcome->check;

        return new self(
            name: $check->containerName,
            state: 'running',
            image: $check->image,
            composeProject: $check->composeProject,
            policy: $outcome->policy->value,
            restartPolicy: $restartPolicy,
            status: $check->status->value,
            action: $outcome->action->value,
            updateAvailable: $check->anyUpdate(),
            detail: $check->detail,
            applyBlocker: $check->anyUpdate() ? $check->manualApplyBlocker() : null,
            remoteDigest: $check->remoteDigest,
            version: $check->version,
            targetImage: $check->anyUpdate() ? $check->targetImage() : null,
            runningVersion: $check->runningVersion,
        );
    }

    public static function notRunning(string $name, string $state, string $image, ?string $composeProject, string $policy, string $restartPolicy): self
    {
        return new self($name, $state, $image, $composeProject, $policy, $restartPolicy);
    }

    public static function failed(string $name, string $image, ?string $composeProject, string $policy, string $restartPolicy, string $error): self
    {
        return new self($name, 'running', $image, $composeProject, $policy, $restartPolicy, error: $error);
    }

    public function isRunning(): bool
    {
        return $this->state === 'running';
    }

    /** An update exists and nothing speaks against applying it by hand. */
    public function canApply(): bool
    {
        return $this->updateAvailable && $this->applyBlocker === null && $this->error === null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = get_object_vars($this);
        $data['version'] = $this->version?->toArray();

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['name'],
            (string) $data['state'],
            (string) $data['image'],
            $data['composeProject'] ?? null,
            (string) $data['policy'],
            (string) ($data['restartPolicy'] ?? 'no'),
            $data['status'] ?? null,
            $data['action'] ?? null,
            (bool) ($data['updateAvailable'] ?? false),
            $data['detail'] ?? null,
            $data['applyBlocker'] ?? null,
            $data['error'] ?? null,
            $data['remoteDigest'] ?? null,
            isset($data['version']) && is_array($data['version']) ? VersionUpdate::fromArray($data['version']) : null,
            $data['targetImage'] ?? null,
            $data['runningVersion'] ?? null,
        );
    }
}
