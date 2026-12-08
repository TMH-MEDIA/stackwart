<?php

declare(strict_types=1);

namespace App\Config;

use App\Diagnostics\DiagnosticUploadException;
use App\Diagnostics\DiagnosticUploader;
use Symfony\Component\Yaml\Yaml;

final class ConfigLoader
{
    /**
     * localhost would be the tool's own container; Ollama usually runs on the
     * Docker host, which the container reaches as host.docker.internal.
     */
    public const DEFAULT_OLLAMA_HOST = 'http://host.docker.internal:11434';

    /**
     * @throws ConfigException if the file is missing, unparsable, or fails validation
     */
    public static function loadFromFile(string $path): Config
    {
        if (!is_file($path)) {
            throw ConfigException::fromErrors(["config file not found: {$path}"]);
        }

        try {
            $raw = Yaml::parseFile($path);
        } catch (\Throwable $e) {
            throw ConfigException::fromErrors(["failed to parse YAML: {$e->getMessage()}"]);
        }

        if (!is_array($raw)) {
            throw ConfigException::fromErrors(['config file must contain a YAML mapping at the top level']);
        }

        $raw = self::substituteEnvVars($raw);

        return self::fromArray($raw);
    }

    /**
     * @param array<string, mixed> $raw
     */
    private static function fromArray(array $raw): Config
    {
        $errors = [];

        $global = self::section($raw, 'global', $errors);
        $checkIntervalSeconds = self::requireDuration($global, 'global.check_interval', '24h', $errors);
        $notifyChannels = self::readNotifyChannels($global, $errors);

        $defaultPolicy = ContainerPolicy::Restart;
        if (isset($global['default_update_policy'])) {
            $parsed = ContainerPolicy::tryFrom((string) $global['default_update_policy']);
            if ($parsed === null) {
                $allowed = implode(', ', array_map(fn (ContainerPolicy $p) => $p->value, ContainerPolicy::cases()));
                $errors[] = "global.default_update_policy must be one of: {$allowed}";
            } else {
                $defaultPolicy = $parsed;
            }
        }

        $backup = self::section($raw, 'backup', $errors);
        $backupEnabled = self::readBool($backup, 'backup.enabled', false, $errors);
        $backupPath = self::readOptionalString($backup, 'backup.path', $errors);
        if ($backupEnabled && $backupPath === null) {
            $errors[] = 'backup.path is required when backup.enabled is true';
        }
        // The container knows its own backup volume (docker-compose.example.yml passes UT_BACKUP_VOLUME):
        // that name wins, so a second instance - or a config.yaml copied from another one - cannot
        // point the backup helpers at somebody else's volume.
        $fromEnvironment = getenv('UT_BACKUP_VOLUME');
        $backupVolumeName = ($fromEnvironment !== false && $fromEnvironment !== '')
            ? $fromEnvironment
            : (self::readOptionalString($backup, 'backup.volume_name', $errors) ?? 'stackwart-backups');
        $backupRetentionDays = self::readInt($backup, 'backup.retention_days', 14, $errors);
        $backupDbHooks = self::readBoolMap($backup['db_hooks'] ?? [], 'backup.db_hooks', $errors);

        $containerPolicies = self::readContainerPolicies($raw['containers'] ?? [], $errors);

        $ollama = self::section($raw, 'ollama_models', $errors);
        $ollamaEnabled = self::readBool($ollama, 'ollama_models.enabled', false, $errors);
        $ollamaHost = self::readOptionalString($ollama, 'ollama_models.host', $errors) ?? self::DEFAULT_OLLAMA_HOST;
        $ollamaPullMissing = self::readBool($ollama, 'ollama_models.pull_missing', false, $errors);
        $ollamaAutoPull = self::readBool($ollama, 'ollama_models.auto_pull', false, $errors);
        $ollamaModels = self::readStringList($ollama['models'] ?? [], 'ollama_models.models', $errors);
        // an empty list is fine: the dashboard offers to take over the installed models
        $ollamaCheckIntervalSeconds = self::requireDuration(
            $ollama,
            'ollama_models.check_interval',
            (string) $checkIntervalSeconds . 's',
            $errors,
        );

        $diagnostics = self::section($raw, 'diagnostics', $errors);
        $diagnosticsUploadUrl = self::readOptionalString($diagnostics, 'diagnostics.upload_url', $errors) ?? '';
        if ($diagnosticsUploadUrl !== '') {
            try {
                $diagnosticsUploadUrl = DiagnosticUploader::validateUrl($diagnosticsUploadUrl);
            } catch (DiagnosticUploadException $e) {
                $errors[] = 'diagnostics.upload_url: ' . $e->getMessage();
            }
        }

        if ($errors !== []) {
            throw ConfigException::fromErrors($errors);
        }

        return new Config(
            defaultPolicy: $defaultPolicy,
            checkIntervalSeconds: $checkIntervalSeconds,
            notifyChannels: $notifyChannels,
            backupEnabled: $backupEnabled,
            backupPath: $backupPath,
            backupVolumeName: $backupVolumeName,
            backupRetentionDays: $backupRetentionDays,
            backupDbHooks: $backupDbHooks,
            containerPolicies: $containerPolicies,
            ollamaEnabled: $ollamaEnabled,
            ollamaHost: $ollamaHost,
            ollamaPullMissing: $ollamaPullMissing,
            ollamaModels: $ollamaModels,
            ollamaCheckIntervalSeconds: $ollamaCheckIntervalSeconds,
            ollamaAutoPull: $ollamaAutoPull,
            diagnosticsUploadUrl: $diagnosticsUploadUrl,
        );
    }

    /**
     * @param array<string, mixed> $raw
     * @param string[] $errors
     * @return array<string, mixed>
     */
    private static function section(array $raw, string $key, array &$errors): array
    {
        $value = $raw[$key] ?? [];
        if (!is_array($value)) {
            $errors[] = "{$key} must be a mapping";
            return [];
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $section
     * @param string[] $errors
     */
    private static function requireDuration(array $section, string $key, string $default, array &$errors): int
    {
        $shortKey = substr($key, strrpos($key, '.') + 1);
        $value = $section[$shortKey] ?? $default;

        if (!is_string($value)) {
            $errors[] = "{$key} must be a duration string (e.g. \"24h\")";
            return 0;
        }

        try {
            return self::parseDuration($value);
        } catch (\InvalidArgumentException $e) {
            $errors[] = "{$key}: {$e->getMessage()}";
            return 0;
        }
    }

    public static function parseDuration(string $value): int
    {
        if (!preg_match('/^(\d+)(s|m|h|d|w)$/', trim($value), $matches)) {
            throw new \InvalidArgumentException("invalid duration \"{$value}\", expected a number followed by s/m/h/d/w (e.g. \"24h\")");
        }

        $amount = (int) $matches[1];
        $unitSeconds = match ($matches[2]) {
            's' => 1,
            'm' => 60,
            'h' => 3600,
            'd' => 86400,
            'w' => 604800,
        };

        return $amount * $unitSeconds;
    }

    /**
     * @param array<string, mixed> $global
     * @param string[] $errors
     * @return array<int, array<string, mixed>>
     */
    private static function readNotifyChannels(array $global, array &$errors): array
    {
        $notify = $global['notify'] ?? [];
        if (!is_array($notify)) {
            $errors[] = 'global.notify must be a list';
            return [];
        }

        $channels = [];
        foreach ($notify as $index => $channel) {
            if (!is_array($channel) || !isset($channel['type']) || !is_string($channel['type']) || $channel['type'] === '') {
                $errors[] = "global.notify[{$index}] must have a non-empty \"type\" field";
                continue;
            }
            $channels[] = $channel;
        }

        return $channels;
    }

    /**
     * @param array<string, mixed> $section
     * @param string[] $errors
     */
    private static function readBool(array $section, string $key, bool $default, array &$errors): bool
    {
        $shortKey = substr($key, strrpos($key, '.') + 1);
        $value = $section[$shortKey] ?? $default;

        if (!is_bool($value)) {
            $errors[] = "{$key} must be a boolean";
            return $default;
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $section
     * @param string[] $errors
     */
    private static function readInt(array $section, string $key, int $default, array &$errors): int
    {
        $shortKey = substr($key, strrpos($key, '.') + 1);
        $value = $section[$shortKey] ?? $default;

        if (!is_int($value) || $value < 0) {
            $errors[] = "{$key} must be a non-negative integer";
            return $default;
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $section
     * @param string[] $errors
     */
    private static function readOptionalString(array $section, string $key, array &$errors): ?string
    {
        $shortKey = substr($key, strrpos($key, '.') + 1);
        $value = $section[$shortKey] ?? null;

        if ($value !== null && (!is_string($value) || $value === '')) {
            $errors[] = "{$key} must be a non-empty string";
            return null;
        }

        return $value;
    }

    /**
     * @param string[] $errors
     * @return array<string, bool>
     */
    private static function readBoolMap(mixed $value, string $key, array &$errors): array
    {
        if (!is_array($value)) {
            $errors[] = "{$key} must be a mapping of name to boolean";
            return [];
        }

        $result = [];
        foreach ($value as $name => $enabled) {
            if (!is_bool($enabled)) {
                $errors[] = "{$key}.{$name} must be a boolean";
                continue;
            }
            $result[(string) $name] = $enabled;
        }

        return $result;
    }

    /**
     * @param string[] $errors
     * @return string[]
     */
    private static function readStringList(mixed $value, string $key, array &$errors): array
    {
        if (!is_array($value)) {
            $errors[] = "{$key} must be a list of strings";
            return [];
        }

        $result = [];
        foreach ($value as $item) {
            if (!is_string($item) || $item === '') {
                $errors[] = "{$key} entries must be non-empty strings";
                continue;
            }
            $result[] = $item;
        }

        return $result;
    }

    /**
     * @param string[] $errors
     * @return array<string, ContainerPolicy>
     */
    private static function readContainerPolicies(mixed $value, array &$errors): array
    {
        if (!is_array($value)) {
            $errors[] = 'containers must be a mapping of container name to override';
            return [];
        }

        $policies = [];
        foreach ($value as $name => $override) {
            if (!is_array($override) || !isset($override['update_policy'])) {
                $errors[] = "containers.{$name}.update_policy is required";
                continue;
            }

            $policy = ContainerPolicy::tryFrom((string) $override['update_policy']);
            if ($policy === null) {
                $allowed = implode(', ', array_map(fn (ContainerPolicy $p) => $p->value, ContainerPolicy::cases()));
                $errors[] = "containers.{$name}.update_policy must be one of: {$allowed}";
                continue;
            }

            $policies[(string) $name] = $policy;
        }

        return $policies;
    }

    private static function substituteEnvVars(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::substituteEnvVars(...), $value);
        }

        if (is_string($value)) {
            return preg_replace_callback(
                '/\$\{([A-Z0-9_]+)\}/',
                static function (array $matches): string {
                    $envValue = getenv($matches[1]);
                    if ($envValue === false) {
                        throw ConfigException::fromErrors(["environment variable \"{$matches[1]}\" referenced in config is not set"]);
                    }
                    return $envValue;
                },
                $value,
            );
        }

        return $value;
    }
}
