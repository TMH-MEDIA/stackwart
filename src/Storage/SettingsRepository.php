<?php

declare(strict_types=1);

namespace App\Storage;

use App\Config\Config;
use App\Diagnostics\DiagnosticUploader;
use App\Config\ContainerPolicy;
use App\Version\VersionRules;

/**
 * Runtime-editable settings, backed by SQLite, falling back to config.yaml's
 * values as defaults when no override has been saved. Kept separate from
 * Config on purpose: config.yaml is meant to be mounted `:ro` (see the
 * brief's own config-architecture requirement), so anything the dashboard
 * lets an operator edit at runtime has to live somewhere actually writable.
 */
final class SettingsRepository
{
    /** Settings shown (and reset) together on the dashboard. */
    public const GROUPS = [
        'schedule' => ['check_interval_seconds', 'ollama_check_interval_seconds', 'auto_apply_restart'],
        'policies' => ['default_update_policy', 'container_policies'],
        'ollama' => ['ollama_enabled', 'ollama_host', 'ollama_models', 'ollama_pull_missing', 'ollama_auto_pull'],
        'backup' => ['backup_retention_days'],
        'notify' => ['notify_channels'],
        'activity' => ['activity_n8n_url', 'activity_n8n_key_env', 'activity_n8n_container'],
        'versions' => ['wait_days_patch', 'wait_days_minor', 'wait_days_major'],
        'diagnostics' => ['diagnostics_upload_url'],
    ];

    public function __construct(
        private readonly Database $db,
        private readonly Config $defaults,
    ) {
    }

    public function checkIntervalSeconds(): int
    {
        return (int) ($this->get('check_interval_seconds') ?? (string) $this->defaults->checkIntervalSeconds);
    }

    public function setCheckIntervalSeconds(int $seconds): void
    {
        $this->set('check_interval_seconds', (string) $seconds);
    }

    public function ollamaCheckIntervalSeconds(): int
    {
        return (int) ($this->get('ollama_check_interval_seconds') ?? (string) $this->defaults->ollamaCheckIntervalSeconds);
    }

    public function setOllamaCheckIntervalSeconds(int $seconds): void
    {
        $this->set('ollama_check_interval_seconds', (string) $seconds);
    }

    /**
     * Whether the scheduler applies a `restart`-policy update on its own
     * (Windows-Update-style "direkt updaten") or only notifies and leaves
     * the actual recreate to a manual dashboard click ("nachfragen").
     * Defaults to false (ask first) - the safer choice, especially when
     * another tool is already managing some of the same containers.
     */
    public function autoApplyRestart(): bool
    {
        return $this->get('auto_apply_restart') === '1';
    }

    public function setAutoApplyRestart(bool $value): void
    {
        $this->set('auto_apply_restart', $value ? '1' : '0');
    }

    /**
     * @return array<int, array{type: string, url: string, token_env?: string, token?: string}>
     */
    public function notifyChannels(): array
    {
        $raw = $this->get('notify_channels');
        if ($raw === null) {
            return $this->defaults->notifyChannels;
        }

        return json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<int, array{type: string, url: string, token_env?: string}> $channels
     */
    public function setNotifyChannels(array $channels): void
    {
        $this->set('notify_channels', json_encode($channels, JSON_THROW_ON_ERROR));
    }

    public function defaultPolicy(): ContainerPolicy
    {
        $raw = $this->get('default_update_policy');

        return ($raw !== null ? ContainerPolicy::tryFrom($raw) : null) ?? $this->defaults->defaultPolicy;
    }

    public function setDefaultPolicy(ContainerPolicy $policy): void
    {
        $this->set('default_update_policy', $policy->value);
    }

    /**
     * Once saved from the dashboard this list REPLACES the `containers:`
     * section of config.yaml entirely (predictable: what the dashboard shows
     * is what applies).
     *
     * @return array<string, ContainerPolicy>
     */
    public function containerPolicies(): array
    {
        $raw = $this->get('container_policies');
        if ($raw === null) {
            return $this->defaults->containerPolicies;
        }

        $policies = [];
        foreach (json_decode($raw, true, flags: JSON_THROW_ON_ERROR) as $name => $value) {
            $policy = ContainerPolicy::tryFrom((string) $value);
            if ($policy !== null) {
                $policies[(string) $name] = $policy;
            }
        }

        return $policies;
    }

    /**
     * @param array<string, ContainerPolicy> $policies
     */
    public function setContainerPolicies(array $policies): void
    {
        $this->set('container_policies', json_encode(
            array_map(static fn (ContainerPolicy $p) => $p->value, $policies),
            JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT,
        ));
    }

    public function ollamaEnabled(): bool
    {
        $raw = $this->get('ollama_enabled');

        return $raw === null ? $this->defaults->ollamaEnabled : $raw === '1';
    }

    public function setOllamaEnabled(bool $value): void
    {
        $this->set('ollama_enabled', $value ? '1' : '0');
    }

    /** Address of Ollama's HTTP API as seen from this tool (no trailing slash). */
    public function ollamaHost(): string
    {
        return $this->get('ollama_host') ?? $this->defaults->ollamaHost;
    }

    public function setOllamaHost(string $host): void
    {
        $this->set('ollama_host', rtrim($host, '/'));
    }

    /**
     * @return string[]
     */
    public function ollamaModels(): array
    {
        $raw = $this->get('ollama_models');

        return $raw === null ? $this->defaults->ollamaModels : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param string[] $models
     */
    public function setOllamaModels(array $models): void
    {
        $this->set('ollama_models', json_encode(array_values($models), JSON_THROW_ON_ERROR));
    }

    public function ollamaPullMissing(): bool
    {
        $raw = $this->get('ollama_pull_missing');

        return $raw === null ? $this->defaults->ollamaPullMissing : $raw === '1';
    }

    public function setOllamaPullMissing(bool $value): void
    {
        $this->set('ollama_pull_missing', $value ? '1' : '0');
    }

    /**
     * Whether the scheduler downloads new model versions on its own. Off by
     * default: it then only checks and reports, and a person presses "Aktualisieren".
     */
    public function ollamaAutoPull(): bool
    {
        $raw = $this->get('ollama_auto_pull');

        return $raw === null ? $this->defaults->ollamaAutoPull : $raw === '1';
    }

    public function setOllamaAutoPull(bool $value): void
    {
        $this->set('ollama_auto_pull', $value ? '1' : '0');
    }

    /** Address "Direkt senden" posts the diagnostic report to (empty = none). A saved value beats config.yaml. */
    public function diagnosticsUploadUrl(): string
    {
        return $this->get('diagnostics_upload_url') ?? $this->defaults->diagnosticsUploadUrl;
    }

    public function setDiagnosticsUploadUrl(string $url): void
    {
        $this->set('diagnostics_upload_url', $url === '' ? '' : DiagnosticUploader::validateUrl($url));
    }

    public function backupRetentionDays(): int
    {
        return (int) ($this->get('backup_retention_days') ?? (string) $this->defaults->backupRetentionDays);
    }

    public function setBackupRetentionDays(int $days): void
    {
        $this->set('backup_retention_days', (string) $days);
    }

    /** The newest released version of Stackwart the last check found ("0.2.0"), or null. */
    public function latestToolRelease(): ?string
    {
        return $this->get('tool_latest_release');
    }

    public function setLatestToolRelease(string $version): void
    {
        $this->set('tool_latest_release', $version);
    }

    /**
     * The Docker Desktop version the user was last told about, so a pending
     * update is announced once and not on every daily check.
     */
    public function lastNotifiedDockerDesktopVersion(): ?string
    {
        return $this->get('docker_desktop_notified_version');
    }

    public function setLastNotifiedDockerDesktopVersion(string $version): void
    {
        $this->set('docker_desktop_notified_version', $version);
    }

    /**
     * What the user was last told about newer versions of this container's
     * image ("2.44.6|3.0.1"), so each finding is announced once.
     */
    public function lastNotifiedVersion(string $container): ?string
    {
        return $this->get('notified_version_' . $container);
    }

    public function setLastNotifiedVersion(string $container, string $finding): void
    {
        $this->set('notified_version_' . $container, $finding);
    }

    /**
     * How many days a new version must have been out before it is offered
     * (patch / minor / major).
     */
    public function versionRules(): VersionRules
    {
        return new VersionRules(
            (int) ($this->get('wait_days_patch') ?? (string) VersionRules::DEFAULT_PATCH_DAYS),
            (int) ($this->get('wait_days_minor') ?? (string) VersionRules::DEFAULT_MINOR_DAYS),
            (int) ($this->get('wait_days_major') ?? (string) VersionRules::DEFAULT_MAJOR_DAYS),
        );
    }

    public function setVersionRules(VersionRules $rules): void
    {
        $this->set('wait_days_patch', (string) $rules->patchDays);
        $this->set('wait_days_minor', (string) $rules->minorDays);
        $this->set('wait_days_major', (string) $rules->majorDays);
    }

    /** Dashboard login: a password_hash() value, never the password itself. */
    public function dashboardPasswordHash(): ?string
    {
        return $this->get('dashboard_password_hash');
    }

    public function setDashboardPasswordHash(string $hash): void
    {
        $this->set('dashboard_password_hash', $hash);
    }

    /**
     * Failed login attempts in a row and until when logging in is blocked.
     *
     * @return array{failures: int, lockedUntil: int}
     */
    public function loginThrottle(): array
    {
        return [
            'failures' => (int) ($this->get('login_failures') ?? '0'),
            'lockedUntil' => (int) ($this->get('login_locked_until') ?? '0'),
        ];
    }

    public function setLoginThrottle(int $failures, int $lockedUntil): void
    {
        $this->set('login_failures', (string) $failures);
        $this->set('login_locked_until', (string) $lockedUntil);
    }

    /**
     * How the plan finds out what n8n is running right now: the n8n address as
     * seen from this tool, the NAME of the environment variable holding the
     * API key (never the key itself), and which container is n8n.
     *
     * @return array{url: string, key_env: string, container: string}
     */
    public function activityN8n(): array
    {
        return [
            'url' => $this->get('activity_n8n_url') ?? '',
            'key_env' => $this->get('activity_n8n_key_env') ?? 'N8N_API_KEY',
            'container' => $this->get('activity_n8n_container') ?? 'n8n',
        ];
    }

    public function setActivityN8n(string $url, string $keyEnv, string $container): void
    {
        $this->set('activity_n8n_url', $url);
        $this->set('activity_n8n_key_env', $keyEnv);
        $this->set('activity_n8n_container', $container);
    }

    /**
     * Settings whose presence means somebody has already set the tool up by hand
     * (an installation from before the setup assistant): the assistant does not
     * start on its own for them.
     */
    public const SETUP_SIGNS = ['ollama_models', 'notify_channels', 'activity_n8n_url', 'default_update_policy'];

    /** Whether the user has saved a value for this key (as opposed to "config.yaml / default applies"). */
    public function isStored(string $key): bool
    {
        return $this->get($key) !== null;
    }

    /**
     * The ticks of the checklist before a major version (see Plan\MajorChecklist), per "service@version".
     *
     * @return string[] ids of the ticked items
     */
    public function majorChecklist(string $key): array
    {
        $all = json_decode((string) $this->get('major_checklists'), true);

        return is_array($all) && is_array($all[$key] ?? null) ? array_values(array_map('strval', $all[$key])) : [];
    }

    /**
     * @param string[] $ticked
     */
    public function setMajorChecklist(string $key, array $ticked): void
    {
        $all = json_decode((string) $this->get('major_checklists'), true);
        $all = is_array($all) ? $all : [];
        if ($ticked === []) {
            unset($all[$key]);
        } else {
            $all[$key] = array_values($ticked);
        }
        $this->set('major_checklists', json_encode($all, JSON_THROW_ON_ERROR));
    }

    /**
     * May the tool read the compose files of the user's setup and change the version line in them, through a
     * short-lived helper container? Off until the user clicked "Zugriff erlauben".
     */
    public function stackAccess(): bool
    {
        return $this->get('stack_access') === '1';
    }

    public function setStackAccess(bool $allowed): void
    {
        $this->set('stack_access', $allowed ? '1' : '0');
    }

    /**
     * The Docker Desktop installer download that was started from the dashboard (the browser does the
     * download, so only the click can be recorded): which version, when, null = none.
     *
     * @return array{version: string, at: int}|null
     */
    public function desktopDownload(): ?array
    {
        $raw = $this->get('desktop_download');
        $data = $raw === null ? null : json_decode($raw, true);

        return is_array($data) && isset($data['version'], $data['at']) ? ['version' => (string) $data['version'], 'at' => (int) $data['at']] : null;
    }

    public function setDesktopDownload(string $version, int $at): void
    {
        $this->set('desktop_download', json_encode(['version' => $version, 'at' => $at], JSON_THROW_ON_ERROR));
    }

    public function clearDesktopDownload(): void
    {
        $stmt = $this->db->pdo->prepare('DELETE FROM settings WHERE key = :key');
        $stmt->execute(['key' => 'desktop_download']);
    }

    /** "1" = the setup assistant was completed, "skipped" = dismissed, null = neither. */
    public function setupDone(): ?string
    {
        return $this->get('setup_done');
    }

    public function setSetupDone(string $how): void
    {
        $this->set('setup_done', $how);
    }

    /** The assistant was entered and something was saved in it - it should come back until it is finished or dismissed. */
    public function setupStarted(): bool
    {
        return $this->get('setup_started') === '1';
    }

    public function setSetupStarted(): void
    {
        $this->set('setup_started', '1');
    }

    /**
     * Whether any value of a settings group was changed from the dashboard
     * (i.e. differs from "whatever config.yaml says").
     */
    public function isOverridden(string $group): bool
    {
        foreach (self::GROUPS[$group] ?? throw new \InvalidArgumentException("unknown settings group \"{$group}\"") as $key) {
            if ($this->get($key) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Forgets the dashboard's values for a group, so config.yaml applies again.
     */
    public function reset(string $group): void
    {
        $keys = self::GROUPS[$group] ?? throw new \InvalidArgumentException("unknown settings group \"{$group}\"");
        $stmt = $this->db->pdo->prepare('DELETE FROM settings WHERE key = :key');
        foreach ($keys as $key) {
            $stmt->execute(['key' => $key]);
        }
    }

    /**
     * config.yaml with every dashboard override layered on top - what the
     * rest of the application should actually run with.
     */
    public function effectiveConfig(): Config
    {
        return $this->defaults->withOverrides(
            checkIntervalSeconds: $this->checkIntervalSeconds(),
            notifyChannels: $this->notifyChannels(),
            backupRetentionDays: $this->backupRetentionDays(),
            containerPolicies: $this->containerPolicies(),
            defaultPolicy: $this->defaultPolicy(),
            ollamaModels: $this->ollamaModels(),
            ollamaCheckIntervalSeconds: $this->ollamaCheckIntervalSeconds(),
            ollamaPullMissing: $this->ollamaPullMissing(),
            ollamaEnabled: $this->ollamaEnabled(),
            ollamaHost: $this->ollamaHost(),
            ollamaAutoPull: $this->ollamaAutoPull(),
            diagnosticsUploadUrl: $this->diagnosticsUploadUrl(),
        );
    }

    private function get(string $key): ?string
    {
        $stmt = $this->db->pdo->prepare('SELECT value FROM settings WHERE key = :key');
        $stmt->execute(['key' => $key]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row['value'];
    }

    private function set(string $key, string $value): void
    {
        $stmt = $this->db->pdo->prepare(
            'INSERT INTO settings (key, value) VALUES (:key, :value) '
            . 'ON CONFLICT(key) DO UPDATE SET value = excluded.value',
        );
        $stmt->execute(['key' => $key, 'value' => $value]);
    }
}
