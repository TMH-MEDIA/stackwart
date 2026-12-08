<?php

declare(strict_types=1);

namespace App\Config;

final class Config
{
    /**
     * @param array<int, array<string, mixed>> $notifyChannels
     * @param array<string, bool> $backupDbHooks
     * @param array<string, ContainerPolicy> $containerPolicies keyed by container name
     * @param string[] $ollamaModels
     */
    public function __construct(
        public readonly int $checkIntervalSeconds,
        public readonly array $notifyChannels,
        public readonly bool $backupEnabled,
        public readonly ?string $backupPath,
        public readonly string $backupVolumeName,
        public readonly int $backupRetentionDays,
        public readonly array $backupDbHooks,
        public readonly array $containerPolicies,
        public readonly bool $ollamaEnabled,
        public readonly string $ollamaHost,
        public readonly array $ollamaModels,
        public readonly int $ollamaCheckIntervalSeconds,
        public readonly bool $ollamaPullMissing = false,
        /** Policy for every container without its own entry under `containers:` (config: global.default_update_policy). */
        public readonly ContainerPolicy $defaultPolicy = ContainerPolicy::Restart,
        /** The scheduler downloads new model versions by itself (false: it only checks and reports). */
        public readonly bool $ollamaAutoPull = false,
        /** where "Direkt senden" on the diagnostic page posts the report to; empty = that button does not exist */
        public readonly string $diagnosticsUploadUrl = '',
    ) {
    }

    /**
     * A copy with some values replaced - how dashboard overrides (stored in
     * SQLite) are layered on top of what config.yaml says. null = keep.
     *
     * @param array<int, array<string, mixed>>|null $notifyChannels
     * @param array<string, ContainerPolicy>|null $containerPolicies
     * @param string[]|null $ollamaModels
     */
    public function withOverrides(
        ?int $checkIntervalSeconds = null,
        ?array $notifyChannels = null,
        ?int $backupRetentionDays = null,
        ?array $containerPolicies = null,
        ?ContainerPolicy $defaultPolicy = null,
        ?array $ollamaModels = null,
        ?int $ollamaCheckIntervalSeconds = null,
        ?bool $ollamaPullMissing = null,
        ?bool $ollamaEnabled = null,
        ?string $ollamaHost = null,
        ?bool $ollamaAutoPull = null,
        ?string $diagnosticsUploadUrl = null,
    ): self {
        return new self(
            checkIntervalSeconds: $checkIntervalSeconds ?? $this->checkIntervalSeconds,
            notifyChannels: $notifyChannels ?? $this->notifyChannels,
            backupEnabled: $this->backupEnabled,
            backupPath: $this->backupPath,
            backupVolumeName: $this->backupVolumeName,
            backupRetentionDays: $backupRetentionDays ?? $this->backupRetentionDays,
            backupDbHooks: $this->backupDbHooks,
            containerPolicies: $containerPolicies ?? $this->containerPolicies,
            ollamaEnabled: $ollamaEnabled ?? $this->ollamaEnabled,
            ollamaHost: $ollamaHost ?? $this->ollamaHost,
            ollamaModels: $ollamaModels ?? $this->ollamaModels,
            ollamaCheckIntervalSeconds: $ollamaCheckIntervalSeconds ?? $this->ollamaCheckIntervalSeconds,
            ollamaPullMissing: $ollamaPullMissing ?? $this->ollamaPullMissing,
            defaultPolicy: $defaultPolicy ?? $this->defaultPolicy,
            ollamaAutoPull: $ollamaAutoPull ?? $this->ollamaAutoPull,
            diagnosticsUploadUrl: $diagnosticsUploadUrl ?? $this->diagnosticsUploadUrl,
        );
    }

    public function policyFor(string $containerName): ContainerPolicy
    {
        return $this->containerPolicies[$containerName] ?? $this->defaultPolicy;
    }
}
